<?php

declare(strict_types=1);

namespace LastWord;

use InvalidArgumentException;
use LastWord\Exceptions\ImageRefused;
use LastWord\Exceptions\SchemaException;
use LastWord\Exchange\Content;
use LastWord\Exchange\Exporter;
use LastWord\Exchange\ExportPolicy;
use LastWord\Exchange\FromPortable;
use LastWord\Exchange\InputRefused;
use LastWord\Exchange\OptionsInvalid;
use LastWord\Exchange\Portable;
use LastWord\Exchange\ToPortable;
use LastWord\Layout\PageLayout;
use LastWord\Exceptions\TemplateException;
use LastWord\Exceptions\TrackedChangesRefused;
use LastWord\Markdown\FromMarkdown;
use LastWord\Markdown\ToMarkdown;
use LastWord\Ops\DocDiff;
use LastWord\Ops\DocOpSchema;
use LastWord\Ops\DocReducer;
use LastWord\Exceptions\UnsupportedFormatException;
use LastWord\Reader\DocReader;
use LastWord\Reader\DocxReader;
use LastWord\Reader\Format;
use LastWord\Reader\OdtReader;
use LastWord\Reader\RtfReader;
use LastWord\Schema\Repairer;
use LastWord\Schema\Nesting;
use LastWord\Schema\RunWalk;
use LastWord\Schema\Schema;
use LastWord\Schema\Styles;
use LastWord\Schema\Validator;
use LastWord\Writer\DocxTemplate;
use LastWord\Writer\DocxWriter;
use LastWord\Writer\NamedImages;

/**
 * Agent — the structured-tool surface for LastWord.
 *
 * Designed for LLM tool-use: validate-then-write semantics, structured
 * error format, JSON Schema export for tool definitions. Every method is
 * static for the simplest possible call shape from agent infrastructure.
 *
 * Mirrors {@see \HolySheet\Agent} and {@see \DarkSlide\Agent} so the three
 * libraries feel like sibling tools — "write me an xlsx", "write me a
 * pptx" and "write me a docx" take the same code shape on the caller side.
 * The JSON document model is shared verbatim with the Node mirror,
 * @particle-academy/last-word.
 */
final class Agent
{
    /**
     * This package's own version, kept in ONE place and pinned to the changelog
     * by `VersionIsSingleSourcedTest`.
     *
     * A number living in two files with nothing comparing them drifts; that is
     * the same failure the envelope's `kit.json` rule exists to stop.
     */
    public const VERSION = '0.26.2';

    /**
     * Validate a document without writing anything. Returns a structured
     * error list — empty when the document is valid. Pass the JSON Schema
     * from {@see jsonSchema()} to your LLM tool registration to give the
     * agent field-level hints up front.
     *
     * Options: `images` and `imageLimits`, as {@see toBytes()} takes them, so an
     * `image:<name>` src is checked against the images the host registered. A
     * name that is not registered -- or any name, with none registered -- is an
     * error with `code: "image_unknown"`.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     * @return list<array{path: string, message: string, code?: string}>
     *
     * @throws ImageRefused for an image the host registered that is refused
     */
    public static function validate(array $doc, array $options = []): array
    {
        return self::validator(NamedImages::fromOptions($options))->validate($doc);
    }

    private static function validator(?NamedImages $images): Validator
    {
        return new Validator($images?->names() ?? []);
    }

    /**
     * Validate + apply heuristic repairs. Returns:
     *
     *   - `ok: true, schema: array, errors: []`     — document was valid as-is
     *   - `ok: true, schema: array, errors: [...]`  — document had recoverable issues; the returned schema is the repaired version, errors lists what changed (including any dropped unknown blocks)
     *   - `ok: false, schema: array, errors: [...]` — document couldn't be repaired safely
     *
     * Repair heuristics: bare strings coerced to runs/paragraphs, `"text"`
     * shorthand coerced to runs, heading levels clamped to 1-6, unknown
     * block types dropped (with the drop retained as an error), missing
     * `blocks` defaulted to [].
     *
     * Designed for agentic feedback loops: hand the agent back the errors
     * if !ok so it can correct its next emission.
     *
     * Inline `{"type": "portable", "content": ...}` blocks are expanded here,
     * deterministically, through {@see fromPortable()}: `schema` holds
     * ordinary blocks, `errors` gains one note per expansion, and the result
     * gains a `report` (the conversions' reports, every `where` a JSON Pointer
     * into the document you passed). Portable content that does not validate
     * is left in place and makes the result `ok: false`.
     *
     * Options: `images` and `imageLimits` (see {@see validate()}). Named images
     * stay named in `schema`: repair never drops one, so an unknown name leaves
     * the result `ok: false` with an `image_unknown` error to correct.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     * @return array{ok: bool, schema: array<string, mixed>, errors: list<array{path: string, message: string, code?: string}>, report?: array<string, mixed>}
     *
     * @throws ImageRefused for an image the host registered that is refused
     */
    public static function validateAndRepair(array $doc, array $options = []): array
    {
        $validator = self::validator(NamedImages::fromOptions($options));
        $x = Portable::expand($doc);
        $report = $x['expanded'] ? ['report' => $x['report']] : [];
        $doc = $x['doc'];

        $errors = $validator->validate($doc);
        if (empty($errors)) {
            return ['ok' => true, 'schema' => $doc, 'errors' => $x['notes']] + $report;
        }

        ['doc' => $repaired, 'notes' => $notes] = (new Repairer())->repair($doc);
        $remaining = $validator->validate($repaired);

        return [
            'ok' => empty($remaining),
            'schema' => $repaired,
            'errors' => array_merge($x['notes'], $notes, $remaining),
        ] + $report;
    }

    /**
     * The document the writer is given: validated, its portable blocks
     * expanded, and validated again (an expansion is ordinary blocks, which
     * still face every writer check).
     *
     * Named images (the `images` option) are resolved last, into the data URLs
     * the writer takes, and the result validated once more: a band's image
     * bytes count towards its limits whether they came as a name or not.
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     *
     * @throws SchemaException
     * @throws ImageRefused
     */
    private static function writable(array $doc, array $options = []): array
    {
        $images = NamedImages::fromOptions($options);
        $validator = self::validator($images);
        self::assertValid($doc, $validator);
        $x = Portable::expand($doc);
        $doc = $x['doc'];
        if ($images !== null) {
            $doc = $images->resolve($doc);
        }
        if ($x['expanded'] || $images !== null) {
            self::assertValid($doc, $validator);
        }

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $doc
     *
     * @throws SchemaException
     */
    private static function assertValid(array $doc, Validator $validator): void
    {
        $errors = $validator->validate($doc);
        if (!empty($errors)) {
            throw new SchemaException(
                'Document failed schema validation. Call Agent::validateAndRepair() for a recoverable form.',
                $errors,
            );
        }
    }

    /**
     * Return the DOCX bytes for a document. Throws SchemaException on
     * validation errors — call {@see validateAndRepair()} first for a
     * recoverable form.
     *
     * Deterministic: the same document always yields the same bytes.
     *
     * Options:
     *   - `tempDir` (string): override the temp dir ZipArchive assembles the
     *     archive in (for hosts where the system temp isn't writable).
     *   - `template` (string): a `.dotx`/`.docx` -- raw bytes or a filesystem
     *     path -- whose `word/styles.xml` and `word/theme/theme1.xml` the
     *     document is rendered onto, so it comes out in a house look rather than
     *     the built-in one (last-word#3).
     *
     *     Binds BY STYLE NAME: headings, paragraphs, quotes and lists already use
     *     Word's own style ids, so a template defining `Normal`, `Title`,
     *     `Heading1..n`, `Quote`, `ListParagraph` and `Hyperlink` binds with no
     *     mapping to configure. Definitions the template lacks are supplied from
     *     the built-in set, because a `w:pStyle` naming an undefined style renders
     *     unstyled in Word rather than erroring.
     *
     *     NOT taken by default: the template's section (page size, margins,
     *     headers, footers) -- see `templateParts`. Never taken: its body,
     *     `word/numbering.xml` (this document's lists reference numbering ids
     *     defined here) and `word/settings.xml` (beyond the one even/odd header
     *     flag a carried even-page header needs).
     *
     *     An unusable template THROWS {@see TemplateException} rather than falling
     *     back -- a document that silently comes out in the wrong style is the
     *     failure this option exists to end. A host can validate a
     *     customer-supplied template at upload by calling this and catching it.
     *   - `templateParts` (list): which parts of `template` to take, from
     *     `styles` (with the theme), `headers`, `footers` and `page`. Default
     *     `['styles']`, which is the behaviour before it existed. The letterhead
     *     is `['styles', 'headers', 'footers', 'page']` (last-word#5): the
     *     template's header and footer parts and their images, byte for byte,
     *     on every page, and its page size and margins.
     *
     *     The document's own settings win: a `page.header` / `page.footer`
     *     replaces the template's of that kind (all of its default / first /
     *     even variants), and `page.size`, `page.orientation` and each of
     *     `page.margins` override that one value. Ignored when `template` is
     *     absent or empty; an unknown part name throws.
     *   - `templateFirstPageOnly` (bool, default false; 0.16.0): the letterhead
     *     on the FIRST page only. The template's header and footer taken by
     *     `templateParts` become Word's first-page header and footer (`w:titlePg`
     *     on) -- the template's own first-page part when it has one in force,
     *     else its default part; never its even part. Later pages get the
     *     document's own `page.header` / `page.footer`, and nothing when it sets
     *     none. A document `page.firstHeader` / `page.firstFooter` still wins
     *     over the template's for that kind. False or absent is exactly the
     *     behaviour before it existed, byte for byte. Anything but a boolean
     *     throws {@see TemplateException}; ignored when `template` is absent.
     *   - `images` (object; CC-fancy-0039): images the HOST registers by name,
     *     `{logo: <PNG/JPEG bytes or data URL>, seal: {data, widthPx?, heightPx?,
     *     alt?}}`, which the document places as `{"type": "image", "src":
     *     "image:logo"}` -- in the body, a footnote, or a header or footer that
     *     holds `blocks`, so a letterhead carries the logo. Resolved at write
     *     time to exactly what the same image as a data URL writes. A block's own
     *     `widthPx` / `heightPx` / `alt` win over the registered ones (either
     *     size set on the block drops both registered sizes). An unregistered
     *     name throws {@see SchemaException} with `code: "image_unknown"`; a
     *     refused image throws {@see ImageRefused}. Pass the same option to
     *     {@see guide()} and {@see jsonSchema()} so the model knows the names.
     *   - `imageLimits` (object): `maxBytes` (default 5 MiB), `maxWidthPx` and
     *     `maxHeightPx` (4096 each) and `maxImages` (32), positive integers,
     *     checked as each image is registered.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{tempDir?: ?string, template?: ?string, templateParts?: list<string>, templateFirstPageOnly?: bool, maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int, images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     *
     * @throws SchemaException
     * @throws TemplateException
     * @throws ImageRefused
     */
    public static function toBytes(array $doc, array $options = []): string
    {
        $doc = self::writable($doc, $options);

        return (new DocxWriter($options['tempDir'] ?? null, self::templateFrom($options)))->toBytes($doc);
    }

    /**
     * Write a document to disk as a DOCX file (synchronous). Throws
     * SchemaException on validation errors. Same options as {@see toBytes()}.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{tempDir?: ?string, template?: ?string, templateParts?: list<string>, templateFirstPageOnly?: bool, maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int, images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     * @return array{path: string, bytes: int, blocks: int}
     *
     * @throws SchemaException
     * @throws TemplateException
     */
    public static function write(array $doc, string $path, array $options = []): array
    {
        $doc = self::writable($doc, $options);

        return (new DocxWriter($options['tempDir'] ?? null, self::templateFrom($options)))->write($doc, $path);
    }

    /**
     * The `template` option as an opened template, or null when absent.
     *
     * An empty string counts as absent, so a host passing through a blank form
     * field gets the built-in look rather than an exception.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws TemplateException
     */
    private static function templateFrom(array $options): ?DocxTemplate
    {
        $template = $options['template'] ?? null;

        \LastWord\Helpers\InputSource::mode($options);
        if ($template === null) return null;
        if ($template === '') {
            if (array_key_exists('source', $options)) throw new TemplateException('The template source is empty.');
            return null;
        }

        if (! is_string($template)) {
            throw new TemplateException(
                'The template option must be a .dotx/.docx as raw bytes or a filesystem path.',
            );
        }

        $firstPageOnly = array_key_exists('templateFirstPageOnly', $options) ? $options['templateFirstPageOnly'] : false;
        if (! is_bool($firstPageOnly)) {
            throw new TemplateException('templateFirstPageOnly must be true or false.');
        }

        return DocxTemplate::open($template, $options['templateParts'] ?? DocxTemplate::DEFAULT_PARTS, $firstPageOnly, self::xmlLimits($options) + array_intersect_key($options, ['source' => true]));
    }

    /**
     * The options that limit the XML of a package, those that are given.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, int>
     */
    private static function xmlLimits(array $options): array
    {
        $limits = array_filter(array_intersect_key($options, ['maxAttributes' => true, 'maxNamespaceLookups' => true, 'maxStructureElements' => true, 'maxStyles' => true, 'maxTotalAttributes' => true, 'maxModelElements' => true]), static fn (mixed $value): bool => $value !== null);
        foreach ($limits as $name => $value) {
            if (! is_int($value) || $value < 1) {
                throw new InvalidArgumentException("The option {$name} must be a whole number, 1 or more.");
            }
        }

        return $limits;
    }

    /** The archive settings already supported by the package readers. */
    private static function readLimits(array $options): array
    {
        $limits = array_filter(array_intersect_key($options, ['maxArchiveBytes' => true, 'maxEntries' => true, 'maxPartBytes' => true, 'maxExpandedBytes' => true, 'maxCompressionRatio' => true]), static fn (mixed $value): bool => $value !== null);
        foreach ($limits as $name => $value) {
            if (! is_int($value) || $value < 1) {
                throw new InvalidArgumentException("The option {$name} must be a whole number, 1 or more.");
            }
        }

        return $limits + self::xmlLimits($options);
    }

    /**
     * Parse a document back into the Doc model. Takes the raw bytes or, as a
     * convenience, a filesystem path, and decides the format from the CONTENT:
     * .docx, legacy .doc (Word 97-2003), .odt and .rtf all return the same shape.
     * Best-effort on Word-authored files: headings, runs with formatting,
     * hyperlinks, nested lists, tables, images and page breaks come through;
     * unknown constructs degrade to plain paragraphs. What each non-docx reader
     * recovers is listed on DocReader, OdtReader and RtfReader.
     *
     * Tracked changes in a .docx are ACCEPTED as it reads: an insertion's text is
     * kept, a deletion's dropped, a formatting change keeps the new formatting.
     * The result then carries `trackedChanges`, `{present: true, insertions,
     * deletions, moves, formatChanges}`, absent when the file holds none. Writing
     * such a result back erases the pending revisions. `refuseTrackedChanges:
     * true` makes the read throw {@see TrackedChangesRefused} instead.
     * `preserveTrackedChanges: true` keeps them in the model instead: each run and
     * paragraph carries its `revision` (see {@see \LastWord\Schema\Revisions}),
     * which the writer writes back as tracked changes. The other formats'
     * readers do not detect revisions.
     *
     * A header, footer, footnote or chart a .docx shows more than once is a copy in
     * the model each time. The copies after the first may add `maxRepeatedBytes`
     * together (20,000,000 by default), counted as JSON without image data; past it
     * they are left out and counted in `unrepresented`. Derived chart text shares
     * that budget. ODT additionally counts copied rows/cells and explicit spaces;
     * legacy DOC counts repeated source bytes and additional record shells. Those
     * two formats refuse the file with ArchiveRefused/maxRepeatedBytes past it.
     *
     * A .docx or .odt with more than `maxAttributes` attributes (256 by default) on one XML
     * element is refused, and so is one with more than `maxNamespaceLookups` namespace lookups
     * (250,000,000): the namespace declarations in scope, added up over its elements and
     * attributes. A parser takes long over both.
     *
     * @param  array{refuseTrackedChanges?: bool, preserveTrackedChanges?: bool, maxRepeatedBytes?: int, maxArchiveBytes?: int, maxEntries?: int, maxPartBytes?: int, maxExpandedBytes?: int, maxCompressionRatio?: int, maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int}  $options
     *
     * @throws UnsupportedFormatException for bytes that are not one of those
     *   formats, naming what they are when that is knowable (`xls`, `pptx`, …)
     * @throws TrackedChangesRefused for a .docx holding revisions, with
     *   `refuseTrackedChanges`
     * @throws InvalidArgumentException when an option has the wrong type, `maxRepeatedBytes`,
     *   `maxAttributes` or `maxNamespaceLookups` is below 1, or both tracked-change options are true
     * @throws \LastWord\Exceptions\ArchiveRefused for a package past a limit; `limit` says which, for
     *   every configured archive or XML budget
     * @throws \RuntimeException for a file in a supported format that is damaged
     *
     * @return array<string, mixed>
     */
    public static function read(string $bytesOrPath, array $options = []): array
    {
        $refuse = $options['refuseTrackedChanges'] ?? false;
        if (! is_bool($refuse)) {
            throw new InvalidArgumentException('The read option refuseTrackedChanges must be a boolean.');
        }
        $preserve = $options['preserveTrackedChanges'] ?? false;
        if (! is_bool($preserve)) {
            throw new InvalidArgumentException('The read option preserveTrackedChanges must be a boolean.');
        }
        $repeated = $options['maxRepeatedBytes'] ?? DocxReader::MAX_REPEATED_BYTES;
        if (! is_int($repeated) || $repeated < 1) {
            throw new InvalidArgumentException('The read option maxRepeatedBytes must be a whole number of bytes, 1 or more.');
        }
        $limits = self::readLimits($options);
        if ($refuse && $preserve) {
            throw new InvalidArgumentException('The read options refuseTrackedChanges and preserveTrackedChanges cannot both be true: one refuses revisions, the other keeps them.');
        }
        $bytes = self::bytesFrom($bytesOrPath, $options, $limits['maxArchiveBytes'] ?? null);

        return self::withinNesting(self::withoutDanglingLinks(match ($format = Format::detect($bytes)) {
            Format::DOCX => (new DocxReader(refuseTrackedChanges: $refuse, preserveTrackedChanges: $preserve, maxRepeatedBytes: $repeated, archiveLimits: $limits))->read($bytes),
            Format::ODT => (new OdtReader($limits, $repeated))->read($bytes),
            Format::RTF => (new RtfReader())->read($bytes),
            // A compound file: DocReader reads a Word document and names anything
            // else (.xls, .ppt, .msg) itself, because only the container knows.
            Format::DOC => (new DocReader($repeated))->read($bytes),
            Format::UNKNOWN => throw new UnsupportedFormatException(
                Format::UNKNOWN,
                'Agent::read() could not recognise these bytes as a document. '
                .'It reads .docx, .doc (Word 97-2003), .odt and .rtf.',
            ),
            default => throw new UnsupportedFormatException(
                $format,
                "This is a .{$format} file, not a word-processing document. "
                .'Agent::read() reads .docx, .doc (Word 97-2003), .odt and .rtf.',
            ),
        }));
    }

    /**
     * A read document whose blocks nest no deeper than can be written: past that
     * ({@see Nesting}) a quote or table is replaced by what it holds, and counted.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private static function withinNesting(array $doc): array
    {
        $cut = [];
        $doc = Nesting::fit($doc, $cut);
        if ($cut !== []) {
            $doc['unrepresented'][] = ['where' => '/blocks', 'kind' => 'nested-block', 'count' => count($cut)];
        }

        return $doc;
    }

    /**
     * A read document without internal links to bookmarks it does not have.
     *
     * A link that names a bookmark in another case is spelt as the bookmark is.
     *
     * Word files link to Word's hidden bookmarks (`_Toc`, `_Ref`), to ones whose
     * names the model cannot hold, or to nothing at all; and the .odt, .rtf and
     * .doc readers read no bookmarks. Such a link keeps its text and loses its
     * `link`, counted in `unrepresented` as kind `link` (at `/blocks` for the
     * body and footnotes, `/page` for a header or footer), so what is read
     * always validates and writes.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private static function withoutDanglingLinks(array $doc): array
    {
        $names = [];
        RunWalk::each($doc, static function (array $run, string $path, string $where) use (&$names): void {
            if ($where === 'body' && Schema::isBookmarkName($run['bookmark'] ?? null)) {
                $names[strtolower($run['bookmark'])] ??= $run['bookmark'];
            }
        });
        $dropped = [];
        $doc = RunWalk::map($doc, static function (array $run, string $path, string $where) use ($names, &$dropped): array {
            $link = $run['link'] ?? null;
            if (is_string($link) && str_starts_with($link, '#')) {
                // Word resolves an anchor ignoring case; the model's link is
                // spelt as its bookmark is, so it round-trips as it reads.
                $name = $names[strtolower(substr($link, 1))] ?? null;
                if ($name !== null) {
                    $run['link'] = '#' . $name;
                } else {
                    unset($run['link']);
                    // Said only against the style a link is written in.
                    if (($run['underline'] ?? null) === false) {
                        unset($run['underline']);
                    }
                    if (($run['color'] ?? null) === '#000000') {
                        unset($run['color']);
                    }
                    $at = $where === 'band' ? '/page' : '/blocks';
                    $dropped[$at] = ($dropped[$at] ?? 0) + 1;
                }
            }

            return $run;
        });
        foreach ($dropped as $where => $count) {
            $doc['unrepresented'][] = ['where' => $where, 'kind' => 'link', 'count' => $count];
        }

        return $doc;
    }

    /**
     * Bytes, whether we were handed bytes or a path.
     *
     * A path used to be read and passed straight to the docx reader without
     * looking at what it contained, so a legacy .doc on disk failed INSIDE the
     * zip reader and the error named a broken archive rather than the real
     * problem. Sniffing happens after this, on CONTENT, never on the extension
     * — an extension is a claim by whoever named the file.
     */
    private static function bytesFrom(string $bytesOrPath, array $options = [], ?int $maxBytes = null): string
    {
        return \LastWord\Helpers\InputSource::isPath($bytesOrPath, $options)
            ? \LastWord\Reader\FileInput::read($bytesOrPath, $maxBytes)
            : $bytesOrPath;
    }

    /**
     * Alias of {@see read()} for symmetry with {@see toBytes()}; same options.
     *
     * @param  array{refuseTrackedChanges?: bool, preserveTrackedChanges?: bool, maxRepeatedBytes?: int, maxArchiveBytes?: int, maxEntries?: int, maxPartBytes?: int, maxExpandedBytes?: int, maxCompressionRatio?: int, maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int}  $options
     * @return array<string, mixed>
     */
    public static function fromBytes(string $bytes, array $options = []): array
    {
        return self::read($bytes, $options);
    }

    /**
     * Turn a Word `.dotx` / LibreOffice `.ott` template into its `.docx` /
     * `.odt` twin, or back. `$to` is `document`, `template`, or null to flip.
     *
     * Only the declaration moves: the main part's content type in
     * `[Content_Types].xml`, or the ODF `mimetype` entry together with the
     * manifest's root media-type (ODF 1.3 requires them to agree). Every other
     * member is copied as its original zip record, byte for byte; no reader or
     * writer is in the path, so nothing is reflowed or lost.
     *
     * Macro-enabled packages (.dotm, .docm) are refused, never converted.
     *
     * @param  array{maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int}  $options  as for {@see read()}
     *
     * @throws \LastWord\Exceptions\OfficeTemplateRefused
     * @throws \LastWord\Exceptions\ArchiveRefused
     * @throws UnsupportedFormatException for anything that is not a Word or ODF text package
     */
    public static function convertTemplate(string $bytesOrPath, ?string $to = null, array $options = []): string
    {
        $bytes = self::bytesFrom($bytesOrPath, $options);
        $format = Format::detect($bytes);
        if ($format !== Format::DOCX && $format !== Format::ODT) {
            throw new UnsupportedFormatException(
                $format,
                'Agent::convertTemplate() converts Word (.dotx/.docx) and OpenDocument text (.ott/.odt) packages'
                .($format === Format::UNKNOWN ? '; these bytes are neither.' : "; this is a .{$format} file."),
            );
        }

        return \LastWord\Archive\OfficeTemplate::convert($bytes, $to, self::xmlLimits($options));
    }

    /**
     * Every size and space a document is written with, by kind of text: its own
     * `styles` over the defaults, and without a document the defaults. In points;
     * `lineHeight` is a multiple. The answer has the shape of `styles`, so an app
     * can show it, change a value and set it on the document; set unchanged, it
     * changes nothing. The size of body text is the document's `defaultSize`.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, array<string, int|float>>
     */
    public static function styles(array $doc = []): array
    {
        return Styles::effective($doc);
    }

    /**
     * Plain-text summary of a document — title, block counts by type, word
     * count. Useful as an agent tool that "describes" a document without
     * dumping the full JSON back to the model.
     *
     * @param  array<string, mixed>  $doc
     */
    public static function describe(array $doc): string
    {
        $title = (string) ($doc['title'] ?? 'Untitled');
        $blocks = is_array($doc['blocks'] ?? null) ? $doc['blocks'] : [];

        // What a reader of the document sees: with every tracked change accepted. The
        // blocks and the words are counted on the same view (#11); the pending
        // changes have their own line below.
        $view = \LastWord\Schema\Revisions::present($doc) ? self::accepted($doc) : $doc;
        $words = self::countWords($view);
        $shown = is_array($view['blocks'] ?? null) ? $view['blocks'] : [];

        $counts = [];
        foreach ($shown as $block) {
            $type = is_array($block) ? (string) ($block['type'] ?? 'unknown') : 'unknown';
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        $lines = ["Document: {$title}"];
        // A document whose page setup changes partway, as fine-print's describe() says it.
        $stretches = Schema::stretches(['blocks' => $blocks] + $doc);
        if (count($stretches) > 1) {
            $shapes = array_map(static fn (array $s): string => ($s['doc']['page']['orientation'] ?? null) === 'landscape' ? 'landscape' : 'portrait', $stretches);
            $lines[] = 'Stretches: ' . count($stretches) . ' (' . implode(', ', $shapes) . ')';
        }
        // Columns by stretch, so an agent editing a newsletter knows where the
        // column breaks mean something; absent when the document has none.
        $columnCounts = array_map(static fn (array $s): int => Schema::columnCount($s['doc']['page']['columns'] ?? null), $stretches);
        $continuous = count(array_filter($blocks, static fn (mixed $b): bool => is_array($b) && ($b['type'] ?? null) === 'pageBreak' && is_array($b['page'] ?? null) && ($b['page']['start'] ?? null) === 'continuous'));
        if (max($columnCounts) > 1 || isset($counts['columnBreak']) || $continuous > 0) {
            $lines[] = 'Columns: ' . implode(', ', $columnCounts) . ' (by stretch); column breaks: ' . ($counts['columnBreak'] ?? 0) . '; continuous breaks: ' . $continuous;
        }
        $styles = Styles::describe($doc);
        if ($styles !== null) {
            $lines[] = $styles;
        }
        $lines[] = 'Blocks: ' . count($shown);
        if (!empty($counts)) {
            $parts = [];
            foreach ($counts as $type => $n) {
                $parts[] = "{$n} {$type}";
            }
            $lines[] = 'Block types: ' . implode(', ', $parts);
        }
        $lines[] = "Words: {$words}";

        // Bookmarks, internal links and body fields: not counted as blocks, and
        // what an agent editing the document must not break.
        $bookmarks = [];
        $links = 0;
        $fields = 0;
        foreach (RunWalk::all(['blocks' => $blocks] + $doc) as ['run' => $run, 'where' => $where]) {
            if ($where === 'body' && is_string($run['bookmark'] ?? null)) {
                $bookmarks[] = $run['bookmark'];
            }
            if (is_string($run['link'] ?? null) && str_starts_with($run['link'], '#')) {
                $links++;
            }
            if (is_string($run['field'] ?? null)) {
                $fields++;
            }
        }
        if ($bookmarks !== [] || $links > 0 || $fields > 0) {
            $names = implode(', ', array_slice($bookmarks, 0, 10)) . (count($bookmarks) > 10 ? ', ...' : '');
            $lines[] = 'Bookmarks: ' . count($bookmarks) . ($bookmarks !== [] ? " ({$names})" : '') . "; internal links: {$links}; fields: {$fields}";
        }

        // A header or footer that holds blocks (last-word#6) -- a letterhead's
        // logo and address -- so an agent knows it is there without the JSON.
        foreach (Schema::PAGE_BANDS as $kind) {
            $band = is_array($doc['page'] ?? null) ? ($doc['page'][$kind] ?? null) : null;
            if (!is_array($band) || !is_array($band['blocks'] ?? null)) {
                continue;
            }
            $kinds = [];
            foreach ($band['blocks'] as $block) {
                $type = is_array($block) ? (string) ($block['type'] ?? 'unknown') : 'unknown';
                $kinds[$type] = ($kinds[$type] ?? 0) + 1;
            }
            $parts = [];
            foreach ($kinds as $type => $n) {
                $parts[] = "{$n} {$type}";
            }
            $lines[] = "Page {$kind}: " . count($band['blocks']) . ' blocks' . ($parts !== [] ? ' (' . implode(', ', $parts) . ')' : '');
        }

        $shapes = \LastWord\Schema\Shapes::describe($blocks);
        if ($shapes !== null) {
            $lines[] = $shapes;
        }

        $comments = \LastWord\Schema\Comments::describe($doc);
        if ($comments !== null) {
            $lines[] = $comments;
        }

        $revisions = \LastWord\Schema\Revisions::describe($doc);
        if ($revisions !== null) {
            $lines[] = $revisions;
        }

        // What read() found in a header or footer and could not represent
        // (last-word#5), so an agent knows a letterhead logo is there before it
        // writes the document back without one.
        // Section settings get their own line: writing onto the original as a
        // template carries only its last section, so that would not be true of them.
        $notes = [];
        $sectionNotes = 0;
        foreach (is_array($doc['unrepresented'] ?? null) ? $doc['unrepresented'] : [] as $note) {
            if (is_array($note) && is_string($note['where'] ?? null) && is_string($note['kind'] ?? null) && is_int($note['count'] ?? null)) {
                if ($note['kind'] === 'layout-not-preserved') {
                    $sectionNotes += $note['count'];

                    continue;
                }
                $notes[] = $note['where'] . ': ' . $note['count'] . ' ' . $note['kind'];
            }
        }
        if ($notes !== []) {
            $lines[] = 'Not represented (kept only by writing onto the original as a template): ' . implode(', ', $notes);
        }
        if ($sectionNotes > 0) {
            $lines[] = 'Layout not preserved: ' . $sectionNotes . ' section setting' . ($sectionNotes === 1 ? '' : 's') . ' dropped (odd or even starts, what a continuous break changes besides columns, columns or column breaks the model cannot hold, page-number restarts, unknown paper)';
        }

        return implode("\n", $lines);
    }

    /**
     * Doc model → GFM markdown — the Editor bridge. Headings, emphasis,
     * inline code, links, nested lists, tables, fenced code, blockquotes,
     * images and hr all map; underline / colors / alignment are dropped
     * (markdown has no slot for them).
     *
     * @param  array<string, mixed>  $doc
     */
    public static function toMarkdown(array $doc): string
    {
        return (new ToMarkdown())->convert($doc);
    }

    /**
     * GFM markdown → Doc model — the Editor bridge's inverse. Hand-rolled
     * parser, no external markdown dependency.
     *
     * @return array<string, mixed>
     */
    public static function fromMarkdown(string $markdown): array
    {
        return (new FromMarkdown())->convert($markdown);
    }

    /**
     * JSON Schema export for LLM tool-use registration. Pass this to your
     * MCP server / agent SDK so the model gets typed field hints.
     *
     * Options: `images` and `imageLimits`, as {@see toBytes()} takes them. With
     * images registered, the image block's `src` names them (its pattern takes
     * exactly those names besides a data URL); without, the schema is exactly
     * what it was before the option existed.
     *
     * @param  array{images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     * @return array<string, mixed>
     *
     * @throws ImageRefused for an image the host registered that is refused
     */
    public static function jsonSchema(array $options = []): array
    {
        $images = NamedImages::fromOptions($options);

        return $images === null ? Schema::jsonSchema() : $images->patchSchema(Schema::jsonSchema());
    }

    /** Package version. */
    /**
     * The version of THIS PACKAGE.
     *
     * It used to return `Schema::VERSION`, which is the version of the document
     * MODEL — a genuinely separate number that moves when the shape of a `Doc`
     * changes, not when the package ships. Returning it here meant `version()`
     * reported `0.2.0` from a 0.4.x release, and the two numbers had no reason
     * to ever converge.
     *
     * `Schema::VERSION` is still there and still means what it always did; ask
     * for it by name when you want the model version.
     */
    public static function version(): string
    {
        return self::VERSION;
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    /**
     * The document with every tracked change accepted.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private static function accepted(array $doc): array
    {
        if (is_array($doc['blocks'] ?? null)) {
            $accepted = \LastWord\Schema\Revisions::acceptBlocks($doc['blocks'])[0];
            $doc['blocks'] = array_values(array_filter($accepted, static fn (mixed $b): bool => $b !== null));
        }

        return $doc;
    }

    private static function countWords(array $doc): int
    {
        $text = [];
        if (is_string($doc['title'] ?? null)) {
            $text[] = $doc['title'];
        }
        self::collectText($doc['blocks'] ?? [], $text);

        $joined = trim(implode(' ', $text));
        if ($joined === '') {
            return 0;
        }

        return count(preg_split('/\s+/u', $joined) ?: []);
    }

    /**
     * @param  mixed  $blocks
     * @param  list<string>  $text
     */
    private static function collectText(mixed $blocks, array &$text): void
    {
        if (!is_array($blocks)) {
            return;
        }
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            self::collectRuns($block['runs'] ?? null, $text);
            if (is_string($block['text'] ?? null)) {
                $text[] = $block['text'];
            }
            self::collectText($block['blocks'] ?? null, $text);
            self::collectItems($block['items'] ?? null, $text);
            if (is_array($block['rows'] ?? null)) {
                foreach ($block['rows'] as $row) {
                    if (is_array($row) && is_array($row['cells'] ?? null)) {
                        foreach ($row['cells'] as $cell) {
                            if (is_array($cell)) {
                                self::collectText($cell['blocks'] ?? null, $text);
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  mixed  $items
     * @param  list<string>  $text
     */
    private static function collectItems(mixed $items, array &$text): void
    {
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if (is_array($item)) {
                self::collectRuns($item['runs'] ?? null, $text);
                self::collectItems($item['children'] ?? null, $text);
            }
        }
    }

    /**
     * The ops that turn document `$a` into document `$b`.
     *
     * - `reduce($a, diff($a, $b))` equals `$b` (key order aside).
     * - Documents that write the same file diff to `[]`, so
     *   `diff($d, read(toBytes($d))) === []`: a save without a change records
     *   nothing.
     * - Rewording one paragraph is one `blocks.replace`, including a paragraph
     *   inside a table cell, a quote or a list; moving one is one `blocks.move`.
     *
     * Store `diff($new, $old)` to keep a version as the ops that restore it.
     * Both documents must be valid: the "same file" check writes them.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<array<string, mixed>>
     */
    public static function diff(array $a, array $b): array
    {
        return DocDiff::diff($a, $b);
    }

    /**
     * Apply one op, or a list of them, to a document; returns a new document. An
     * op whose path or index does not resolve is skipped.
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>|list<array<string, mixed>>  $opOrOps
     * @return array<string, mixed>
     */
    public static function reduce(array $doc, array $opOrOps): array
    {
        $ops = $opOrOps === [] || array_is_list($opOrOps) ? $opOrOps : [$opOrOps];

        return DocReducer::applyAll($doc, $ops);
    }

    /**
     * {@see reduce()}, plus each op it skipped and why: `{document, skipped}`,
     * where each entry of `skipped` is `{index, op, code, reason}`: the op's
     * position in the list (0 for a single op), its name (null when it is not
     * a string), a stable code and a message. `document` is exactly what
     * reduce() returns: the report comes from the same decision that skips the
     * op. Codes, from {@see DocReducer::SKIP_CODES}: `unknown-op`,
     * `invalid-doc`, `invalid-key`, `invalid-path`, `wrong-list-kind`,
     * `path-unresolved`, `not-a-list`, `missing-value`, `invalid-index`,
     * `index-out-of-range`.
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>|list<array<string, mixed>>  $opOrOps
     * @return array{document: array<string, mixed>, skipped: list<array{index: int, op: ?string, code: string, reason: string}>}
     */
    public static function reduceWithReport(array $doc, array $opOrOps): array
    {
        $ops = $opOrOps === [] || array_is_list($opOrOps) ? $opOrOps : [$opOrOps];

        return DocReducer::applyAllWithReport($doc, $ops);
    }

    /**
     * JSON Schema for one document op.
     *
     * @return array<string, mixed>
     */
    public static function opSchema(): array
    {
        return DocOpSchema::jsonSchema();
    }

    /**
     * Whether two documents write the same file: runs the reader merges, a
     * header row's bold and an empty paragraph the writer drops do not make them
     * different.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function equivalent(array $a, array $b): bool
    {
        return DocDiff::equivalent($a, $b);
    }

    /**
     * @param  mixed  $runs
     * @param  list<string>  $text
     */
    private static function collectRuns(mixed $runs, array &$text): void
    {
        if (!is_array($runs)) {
            return;
        }
        foreach ($runs as $run) {
            if (is_array($run) && is_string($run['text'] ?? null)) {
                $text[] = $run['text'];
            }
        }
    }

    // ------------------------------------------------------------------
    // Exchange: portable content (`fancyContent: 1`) in and out, and exports.
    // Normative text: fancy-conformance suites/exchange/SPEC.md.

    /**
     * Portable content to last-word blocks, to edit before placing them (or
     * put `{"type": "portable", "content": ...}` straight into `blocks` and let
     * validateAndRepair() / toBytes() do this). Tables keep their header rows,
     * spans and widths; numeric columns are right-aligned; typed values become
     * their display text. Formulas are never carried, only their values.
     *
     * Returns `{ok: true, blocks, report}`, the report locating every loss in
     * the content (`typed-as-text`, `formula-as-value`), or `{ok: false,
     * refused: {reason, path}}` for content that does not validate: closed
     * objects, http/https/mailto links only, PNG/JPEG bytes matching their
     * mime, and the exchange limits (`options.limits` overrides them).
     *
     * @param  array<string, mixed>|\stdClass  $content
     * @param  array{limits?: array<string, int>}  $options
     * @return array<string, mixed>
     */
    public static function fromPortable(array|\stdClass $content, array $options = []): array
    {
        return FromPortable::convert($content, $options);
    }

    /**
     * Check portable content without converting it: `{ok: true}` or
     * `{ok: false, code, path}`. Bad options throw {@see OptionsInvalid}.
     *
     * @return array{ok: bool, code?: string, path?: string}
     */
    public static function validateContent(mixed $content, mixed $options = null): array
    {
        return Content::validate($content, $options);
    }

    /**
     * A Doc to portable content: the pure half of {@see extract()}, for a host
     * that already holds the model. Selector: null (every block), `{table: n}`,
     * `{underHeading: "Results", nth: 0}`, `{blocks: [a, b]}`, 0-based and
     * inclusive.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{includeHidden?: bool, headerRows?: int, limits?: array<string, int>}  $options
     * @return array<string, mixed>  `{ok: true, content}` or `{ok: false, refused: {reason}}`
     *
     * @throws OptionsInvalid
     */
    public static function toPortable(array $doc, mixed $selector = null, array $options = []): array
    {
        return ToPortable::fromDoc($doc, $selector, $options);
    }

    /**
     * A cheap index of a document an agent reads instead of the whole thing:
     * `{ok: true, blocks, headings: [{index, level, text, selector}], tables:
     * [{table, index, rows, columns, headerRows, heading, selector}], guard}`.
     * Each entry's `selector` is what {@see extract()} takes to grab it (a
     * heading's grabs its section). Heading text is guarded (invisible, bidi
     * and tag characters stripped and counted). Unreadable input is `{ok:
     * false, refused: {reason}}`, never an exception.
     *
     * @param  string|array<string, mixed>  $input  bytes, a path, or a Doc
     * @return array<string, mixed>
     */
    public static function catalog(string|array $input, array $options = []): array
    {
        try {
            $loaded = Exporter::load($input, $options);
        } catch (InputRefused $e) {
            return ['ok' => false, 'refused' => ['reason' => $e->reason]];
        }

        return ['ok' => true] + Exporter::catalog($loaded['doc']);
    }

    /**
     * Grab part of a document as portable content (`fancyContent: 1`), for
     * holy-sheet, dark-slide, fine-print or another last-word to place.
     *
     * Selector: null (every block), `{table: n}`, `{underHeading: "Results",
     * nth: 0}` (the first table after that heading, before the next heading of
     * the same or higher level; exact match, ASCII case-insensitive), or
     * `{blocks: [a, b]}`; 0-based, inclusive. Reads .docx, .doc, .odt and
     * .rtf (bytes or a path), or a Doc you already hold.
     *
     * Guarded: invisible, bidi-control and Unicode tag characters are
     * stripped and counted; links outside http, https and mailto are removed
     * (their text kept). The report locates every loss by JSON Pointer into
     * the Doc and never carries document text. Not gated: it is a read.
     *
     * @param  string|array<string, mixed>  $input
     * @param  array{includeHidden?: bool, headerRows?: int, limits?: array<string, int>}  $options
     * @return array<string, mixed>  `{ok: true, content, report}` or `{ok: false, refused: {reason}}`
     *
     * @throws OptionsInvalid for an unknown or malformed option
     */
    public static function extract(string|array $input, mixed $selector = null, array $options = []): array
    {
        return Exporter::extract($input, $selector, $options);
    }

    /**
     * {@see toMarkdown()} plus what the conversion could not carry, in the
     * exchange report shape: `{markdown, report: {dropped, approximated,
     * guard}}`. Underline, colour, size, font, alignment and spacing, cell
     * styling, spans, nested blocks, extra header rows and line breaks are each
     * reported by kind and located by JSON Pointer; never by their text. The
     * markdown is exactly what toMarkdown() returns.
     *
     * @param  array<string, mixed>  $doc
     * @return array{markdown: string, report: array<string, mixed>}
     */
    public static function toMarkdownWithReport(array $doc): array
    {
        return (new ToMarkdown())->convertWithReport($doc);
    }

    /**
     * Export a document as `markdown`, `text`, `html` or `docx` (`pdf` once
     * the fine-print bridge ships; until then it is `export_unavailable`).
     *
     * OFF by default: the HOST enables targets with an {@see ExportPolicy}; a
     * null policy allows nothing, and nothing in `$options` (the agent's
     * `selector`, `headerRows`, `display`) can enable anything. An unknown
     * option throws.
     *
     *   - markdown: the GFM bridge over the selection, guarded, links limited
     *     to http, https and mailto, with the bridge's report
     *   - text: plain UTF-8; tables as TAB-separated rows
     *   - html: a standalone page; every string escaped, no scripts or event
     *     handlers, links only http, https and mailto, images as data URIs
     *   - docx: the document (from .doc, .odt, .rtf or .docx) rewritten
     *
     * Success: `{ok: true, target, mime, text|bytes, report}`. Refusal: `{ok:
     * false, refused: {reason, target, message, missing?, cause?}}`, checked in
     * the order exchange/policy pins: `export_unsupported`, `export_disabled`,
     * `export_unavailable`, `export_refused` (the input or the selector was
     * refused; `cause` is that code), then a limit code from the policy's
     * `limits`.
     *
     * @param  string|array<string, mixed>  $input  bytes, a path, or a Doc
     * @param  array{selector?: mixed, headerRows?: int, display?: bool}  $options
     * @return array<string, mixed>
     *
     * @throws OptionsInvalid
     */
    public static function export(string|array $input, string $target, array $options = [], ?ExportPolicy $policy = null): array
    {
        return Exporter::export($input, $target, $options, $policy);
    }

    /**
     * The export tool for an agent: its `target` enum lists ONLY the targets
     * this policy enables, so a disabled one is never shown. With a null
     * policy the enum is empty.
     *
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public static function exportToolDefinition(?ExportPolicy $policy = null): array
    {
        return Exporter::toolDefinition($policy);
    }

    /**
     * How many pages a document lays out to, and where each page starts:
     * the pagination `@particle-academy/last-word-ui` (0.3.0+) draws, computed
     * here without a browser.
     *
     * `{pages, pageStarts, pageList, page, font, approximate}`. `pageStarts`
     * holds, per page, the index of the top-level block that page starts with
     * (null for an empty page); `pageList[i]` adds the blocks on the page,
     * whether the first one continues from the page before, its footnote
     * numbers, and the body height `used` / `capacity` in points with `fill`
     * (0..1). `approximate` lists what could only be estimated (a font other
     * than Calibri, code, a character Carlito lacks, a date field); empty means
     * every line was measured as the viewer measures it.
     *
     * Same options as {@see toBytes()}: with a `template`, the document is laid
     * out as it reads back after writing, which is what the viewer is given --
     * so a letterhead taken with `templateFirstPageOnly` costs page 1 its real
     * height. PHP-first: the Node and Python packages do not have it yet.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{tempDir?: ?string, template?: ?string, templateParts?: list<string>, templateFirstPageOnly?: bool, maxAttributes?: int, maxNamespaceLookups?: int, maxStructureElements?: int, maxStyles?: int, maxTotalAttributes?: int, maxModelElements?: int, images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     * @return array{pages: int, pageStarts: list<int|null>, pageList: list<array<string, mixed>>, page: array{size: string, width: float, height: float}, font: string, approximate: list<string>}
     *
     * @throws SchemaException
     * @throws TemplateException
     */
    public static function layout(array $doc, array $options = []): array
    {
        $doc = (($options['template'] ?? null) !== null && ($options['template'] ?? null) !== '')
            ? self::read(self::toBytes($doc, $options), self::xmlLimits($options))
            : self::writable($doc, $options);

        return PageLayout::of($doc);
    }

    /**
     * The agent guide: what makes this kind of file professional, and the schema
     * idioms that produce it, distilled from rubric-judged builds. Give it to a
     * model with the schema; it works with any agent loop. The same bytes ship in
     * the Node and Python packages (each pins the hash).
     *
     * Options: `images` and `imageLimits`, as {@see toBytes()} takes them. With
     * images registered, a section listing their names, types, sizes and alt
     * text is appended, so the model places them rather than inventing images;
     * without, the guide is the shared bytes alone.
     *
     * @param  array{images?: array<string, mixed>, imageLimits?: array<string, int>}  $options
     *
     * @throws ImageRefused for an image the host registered that is refused
     */
    public static function guide(array $options = []): string
    {
        $images = NamedImages::fromOptions($options);
        $path = dirname(__DIR__).'/agent-guide/professional-documents.md';
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new \RuntimeException('[last-word] agent-guide/professional-documents.md is missing from this install.');
        }

        return $images === null ? $text : $text.$images->guideSection();
    }
}
