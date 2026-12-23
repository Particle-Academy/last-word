<?php

declare(strict_types=1);

namespace LastWord\Writer;

use DOMDocument;
use DOMElement;
use DOMText;
use LastWord\Archive\PartXml;
use LastWord\Archive\SourceArchive;
use LastWord\Exceptions\TemplateException;
use LastWord\Helpers\Xml;

/**
 * A template's SECTION: its running header and footer parts (with their own
 * relationships and media) and its page size and margins -- the letterhead
 * (last-word#5).
 *
 * Taken from the template's body-level `w:sectPr` and nothing else. The body
 * itself is never read for content: a letterhead often arrives as a plain
 * `.docx` with a sample letter in it, and none of that may reach the output.
 * Only the parts the section's header/footer references name -- and the media
 * THOSE parts reference -- are carried.
 *
 * ## Copied exactly, renamed on the way
 *
 * Header and footer XML and their media are copied byte for byte. What is
 * renamed is everything a collision could happen in:
 *
 *   - parts become `word/header{n}.xml` / `word/footer{n}.xml`, numbered per
 *     kind in reference order. A kind is either wholly the document's own band
 *     or wholly the template's, so the writer's `header1.xml` is never
 *     written beside a template `header1.xml`. The one exception,
 *     templateFirstPageOnly, carries a single part per kind and numbers it
 *     {@see FIRST_PAGE_ONLY_NUMBER} (`header4.xml`), past the document's own
 *     slot-numbered parts 1-3;
 *   - media become `word/media/template{n}.{ext}`, a prefix the writer's own
 *     `image{n}` can never take;
 *   - the document-level relationship ids are `rIdTplHeader{n}` /
 *     `rIdTplFooter{n}`, a family the writer's `rId{n}` / `rIdHeader1` cannot
 *     reach.
 *
 * A part's OWN relationship ids are kept as they are: they are scoped to that
 * part's `.rels`, so they cannot collide with anything, and keeping them is what
 * lets the part's XML stay untouched. Only that `.rels` is regenerated, because
 * its targets point at the renamed media.
 *
 * ## Hostile input
 *
 * This is a customer upload, so it is read as hostile, and anything it cannot
 * carry safely is REFUSED with {@see TemplateException} rather than dropped:
 * dropping a relationship would leave its part pointing at an id that no longer
 * exists, which Word reports as an unreadable document, and rewriting the
 * customer's part to hide that would break the byte-for-byte promise. Refused:
 *
 *   - any XML part with a DOCTYPE, or that does not parse;
 *   - a header/footer part over {@see PART_LIMIT}, media over
 *     {@see MEDIA_LIMIT} each or {@see MEDIA_TOTAL_LIMIT} together;
 *   - an EXTERNAL relationship of any type but a hyperlink to http, https or
 *     mailto -- in particular an externally LINKED image, which Word would
 *     fetch every time the document opens (a tracking beacon, or a request
 *     from whatever server converts the document). Nothing here ever fetches;
 *   - an internal relationship that is not an image (OLE objects, alt-chunks,
 *     sub-documents, charts ...);
 *   - an image whose extension is not on {@see MEDIA} or whose bytes do not
 *     start the way that format starts -- so SVG (scriptable, can reference
 *     URLs) is not carried, and neither is an SVG renamed `.png`;
 *   - a field that pulls content in from elsewhere (INCLUDEPICTURE,
 *     INCLUDETEXT, LINK, DDE, DDEAUTO, IMPORT);
 *   - a URL-bearing VML attribute (`src`, `href`) -- a link that bypasses the
 *     relationship part altogether;
 *   - a relationship id the part uses that its `.rels` does not declare.
 *
 * @internal
 */
final class TemplateSection
{
    /** Largest header/footer XML part carried. A letterhead's is a few KiB. */
    public const PART_LIMIT = 2097152;

    /** Largest single media file carried. */
    public const MEDIA_LIMIT = 16777216;

    /** Largest total of media carried. */
    public const MEDIA_TOTAL_LIMIT = 33554432;

    /** Media extensions carried, and the content type each is declared with. */
    public const MEDIA = [
        'png' => 'image/png',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'gif' => 'image/gif',
        'bmp' => 'image/bmp',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'emf' => 'image/x-emf',
        'wmf' => 'image/x-wmf',
    ];

    public const KINDS = ['header', 'footer'];

    public const REFERENCE_TYPES = ['default', 'first', 'even'];

    /**
     * The number a part carried by templateFirstPageOnly takes (`word/header4.xml`,
     * `rIdTplHeader4`). There the template's part sits beside the document's own
     * bands of the same kind, and those are numbered by slot -- 1 default,
     * 2 first, 3 even -- so the template's comes after all three.
     */
    public const FIRST_PAGE_ONLY_NUMBER = 4;

    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const REL_PREFIX = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    /** Fields that pull content from outside the document when updated. */
    private const FETCHING_FIELDS = '/\b(?:INCLUDEPICTURE|INCLUDETEXT|LINK|DDE|DDEAUTO|IMPORT)\b/i';

    /** Twips: Word's largest page edge is 22in. */
    private const MAX_TWIPS = 31680;

    /**
     * @param  array<string, list<array{type: string, rId: string}>>  $references  kind => references
     * @param  array<string, array<string, array{xml: string, rels: ?string, rId: string}>>  $parts  kind => output path => part
     * @param  array<string, array<string, string>>  $media  kind => output path => bytes
     * @param  array<string, int|bool|null>|null  $page
     */
    private function __construct(
        private readonly array $references,
        private readonly array $parts,
        private readonly array $media,
        private readonly ?array $page,
        private readonly bool $titlePg,
        private readonly bool $evenAndOdd,
        private readonly int $maxDrawingId = 0,
        private readonly bool $firstPageOnly = false,
    ) {}

    /**
     * @param  list<string>  $kinds  which of `header` / `footer` to take
     *
     * @throws TemplateException
     */
    public static function from(SourceArchive $zip, array $kinds, bool $page, bool $firstPageOnly = false): self
    {
        $documentXml = $zip->read('word/document.xml');
        if ($documentXml === null) {
            throw new TemplateException('The template has no word/document.xml, so it has no section to take.');
        }
        $document = self::dom($documentXml, 'word/document.xml');
        $sectPr = self::bodySectPr($document);

        $geometry = $page && $sectPr !== null ? self::geometry($sectPr) : null;
        $titlePg = $sectPr !== null && self::isOn(self::child($sectPr, 'titlePg'));

        $references = $parts = $media = [];
        $mediaNames = []; // source path => output path, shared by both kinds
        $mediaTotal = 0;
        $maxDrawingId = 0;
        if ($sectPr !== null && $kinds !== []) {
            $docRels = self::rels($zip, 'word/_rels/document.xml.rels');
            foreach ($kinds as $kind) {
                $sources = []; // source part => output path
                $nodes = $firstPageOnly ? self::firstPageReference($sectPr, $kind, $titlePg) : $sectPr->childNodes;
                foreach ($nodes as $node) {
                    if (! $node instanceof DOMElement || $node->namespaceURI !== self::NS_W || $node->localName !== $kind . 'Reference') {
                        continue;
                    }
                    // templateFirstPageOnly: the one part chosen is carried as
                    // the FIRST-page part, numbered past the document's own.
                    $type = $firstPageOnly ? 'first' : ($node->getAttributeNS(self::NS_W, 'type') ?: 'default');
                    if (! in_array($type, self::REFERENCE_TYPES, true)) {
                        throw new TemplateException("The template's {$kind} reference has an unknown type.");
                    }
                    $rel = $docRels[self::relId($node)] ?? null;
                    if ($rel === null || $rel['external'] || $rel['type'] !== $kind) {
                        throw new TemplateException("The template's {$kind} reference does not name an internal {$kind} part.");
                    }
                    $source = self::resolve('word/', $rel['target']);
                    if (! isset($sources[$source])) {
                        $n = $firstPageOnly ? self::FIRST_PAGE_ONLY_NUMBER : count($sources) + 1;
                        $out = "word/{$kind}{$n}.xml";
                        $sources[$source] = $out;
                        $parts[$kind][$out] = self::part($zip, $source, $kind, $media[$kind], $mediaNames, $mediaTotal, $maxDrawingId)
                            + ['rId' => 'rIdTpl' . ucfirst($kind) . $n];
                    }
                    // One reference per type: Word keeps the first it meets.
                    foreach ($references[$kind] ?? [] as $existing) {
                        if ($existing['type'] === $type) {
                            continue 2;
                        }
                    }
                    $references[$kind][] = ['type' => $type, 'rId' => $parts[$kind][$sources[$source]]['rId']];
                }
            }
        }

        return new self(
            $references,
            $parts,
            $media,
            $geometry,
            // Carried as first-page parts, they need the switch whatever the
            // template set; and no even part is carried, so no even switch.
            $firstPageOnly ? $references !== [] : $titlePg,
            $firstPageOnly ? false : self::readEvenAndOdd($zip),
            $maxDrawingId,
            $firstPageOnly,
        );
    }

    /**
     * templateFirstPageOnly (0.16.0): the one reference of a kind that becomes
     * the document's first-page part -- the template's own FIRST-page part when
     * it has one in force (`w:titlePg` on), which is what the template shows on
     * page one, and its default part otherwise. Its even part is never carried.
     * Word keeps the first reference of a type it meets, and so does this.
     *
     * @return list<DOMElement>
     *
     * @throws TemplateException
     */
    private static function firstPageReference(DOMElement $sectPr, string $kind, bool $titlePg): array
    {
        $byType = [];
        foreach ($sectPr->childNodes as $node) {
            if (! $node instanceof DOMElement || $node->namespaceURI !== self::NS_W || $node->localName !== $kind . 'Reference') {
                continue;
            }
            $type = $node->getAttributeNS(self::NS_W, 'type') ?: 'default';
            if (! in_array($type, self::REFERENCE_TYPES, true)) {
                throw new TemplateException("The template's {$kind} reference has an unknown type.");
            }
            $byType[$type] ??= $node;
        }
        $chosen = $titlePg && isset($byType['first']) ? $byType['first'] : ($byType['default'] ?? null);

        return $chosen === null ? [] : [$chosen];
    }

    /**
     * The largest `wp:docPr` id any carried part uses. The writer numbers its
     * own drawings above it: Word treats a repeated drawing id as damage.
     */
    public function maxDrawingId(): int
    {
        return $this->maxDrawingId;
    }

    /** Whether the template's section references any part of this kind (and it was asked for). */
    public function has(string $kind): bool
    {
        return ($this->references[$kind] ?? []) !== [];
    }

    /** @return list<array{type: string, rId: string}> */
    public function references(string $kind): array
    {
        return $this->references[$kind] ?? [];
    }

    /** @return array<string, array{xml: string, rels: ?string, rId: string}> output path => part */
    public function parts(string $kind): array
    {
        return $this->parts[$kind] ?? [];
    }

    /** @return array<string, string> output path => bytes */
    public function media(string $kind): array
    {
        return $this->media[$kind] ?? [];
    }

    /**
     * The template's page size and margins in twips, null when `page` was not
     * asked for or the section declares none. Any field may be null: it was
     * absent or out of range, and the writer's own value stands for it.
     *
     * @return array{w: ?int, h: ?int, landscape: bool, top: ?int, right: ?int, bottom: ?int, left: ?int, header: ?int, footer: ?int, gutter: ?int}|null
     */
    public function page(): ?array
    {
        return $this->page;
    }

    /**
     * Opened for templateFirstPageOnly: each kind's one carried part is the
     * FIRST page's ({@see firstPageReference()}), and nothing else is carried.
     */
    public function firstPageOnly(): bool
    {
        return $this->firstPageOnly;
    }

    /** `w:titlePg`: the section has a distinct first-page header/footer. */
    public function titlePg(): bool
    {
        return $this->titlePg;
    }

    /** `w:evenAndOddHeaders` in the template's settings. */
    public function evenAndOdd(): bool
    {
        return $this->evenAndOdd;
    }

    // ─── Parts ───────────────────────────────────────────────────────────

    /**
     * One header/footer part, checked, with its regenerated `.rels` and its
     * media queued under their output names.
     *
     * @param  array<string, string>|null  $media  output path => bytes, for this kind
     * @param  array<string, string>  $mediaNames  source path => output path
     * @return array{xml: string, rels: ?string}
     *
     * @throws TemplateException
     */
    private static function part(SourceArchive $zip, string $source, string $kind, ?array &$media, array &$mediaNames, int &$mediaTotal, int &$maxDrawingId): array
    {
        $xml = $zip->read($source);
        if ($xml === null) {
            throw new TemplateException("The template's {$kind} part is missing from the package.");
        }
        if (strlen($xml) > self::PART_LIMIT) {
            throw new TemplateException("The template's {$kind} part is larger than " . self::PART_LIMIT . ' bytes.');
        }
        $dom = self::dom($xml, $kind, carried: true);
        $root = $dom->documentElement;
        if ($root === null || $root->namespaceURI !== self::NS_W || $root->localName !== ($kind === 'header' ? 'hdr' : 'ftr')) {
            throw new TemplateException("The template's {$kind} part is not a WordprocessingML {$kind}.");
        }
        self::refuseFetchingContent($dom, $kind);
        foreach ($dom->getElementsByTagName('*') as $el) {
            if ($el->localName === 'docPr' && preg_match('/^\d{1,9}$/', $el->getAttribute('id')) === 1) {
                $maxDrawingId = max($maxDrawingId, (int) $el->getAttribute('id'));
            }
        }

        $relsPath = self::relsPathOf($source);
        $rels = $zip->read($relsPath) === null ? [] : self::rels($zip, $relsPath);
        foreach (self::usedRelIds($dom) as $id) {
            if (! isset($rels[$id])) {
                throw new TemplateException("The template's {$kind} part uses a relationship its package does not declare.");
            }
        }

        $slash = strrpos($source, '/');
        $base = $slash === false ? '' : substr($source, 0, $slash + 1); // a part may sit at the package root
        $out = '';
        foreach ($rels as $id => $rel) {
            $id = (string) $id; // PHP makes the array key "1" an int
            if ($rel['external']) {
                if ($rel['type'] !== 'hyperlink' || preg_match('/^(?:https?:\/\/|mailto:)/i', $rel['target']) !== 1) {
                    throw new TemplateException("The template's {$kind} links to something outside the document that is not a web or mail link; a linked image would be fetched every time the document opens.");
                }
                $out .= '<Relationship Id="' . self::attr($id) . '" Type="' . self::REL_PREFIX . 'hyperlink" Target="' . self::attr($rel['target']) . '" TargetMode="External"/>';

                continue;
            }
            if ($rel['type'] !== 'image') {
                throw new TemplateException("The template's {$kind} embeds something other than an image, which is not carried.");
            }
            $from = self::resolve($base, $rel['target']);
            if (! isset($mediaNames[$from])) {
                $ext = strtolower((string) pathinfo($from, PATHINFO_EXTENSION));
                $bytes = $zip->read($from);
                if ($bytes === null) {
                    throw new TemplateException("An image in the template's {$kind} is missing from the package.");
                }
                if (! isset(self::MEDIA[$ext]) || ! self::looksLike($ext, $bytes)) {
                    throw new TemplateException("An image in the template's {$kind} is not a PNG, JPEG, GIF, BMP, TIFF, EMF or WMF.");
                }
                $mediaTotal += strlen($bytes);
                if (strlen($bytes) > self::MEDIA_LIMIT || $mediaTotal > self::MEDIA_TOTAL_LIMIT) {
                    throw new TemplateException("The images in the template's header and footer exceed the size limit.");
                }
                $mediaNames[$from] = 'word/media/template' . (count($mediaNames) + 1) . '.' . $ext;
            }
            $media ??= [];
            $media[$mediaNames[$from]] = (string) $zip->read($from);
            $out .= '<Relationship Id="' . self::attr($id) . '" Type="' . self::REL_PREFIX . 'image" Target="' . self::attr(substr($mediaNames[$from], strlen('word/'))) . '"/>';
        }

        return [
            'xml' => $xml,
            'rels' => $out === '' ? null
                : '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $out . '</Relationships>',
        ];
    }

    /** @throws TemplateException */
    private static function refuseFetchingContent(DOMDocument $dom, string $kind): void
    {
        $refuse = static function () use ($kind): never {
            throw new TemplateException("The template's {$kind} has a field that pulls content in from outside the document.");
        };
        // An instruction is matched again only from where the last match stopped
        // (less the longest field name), so `separate` marks cost what they add.
        $fetches = static function (array &$field): bool {
            $from = max(0, $field[1] - 16);
            $field[1] = strlen($field[0]);

            return $from < $field[1] && preg_match(self::FETCHING_FIELDS, $field[0], $m, 0, $from) === 1;
        };
        $stack = []; // open fields, each [instruction, how much of it was matched]
        foreach (self::fieldNodes($dom) as $el) {
            if ($el instanceof DOMText) {
                if ($stack !== []) {
                    $stack[count($stack) - 1][0] .= $el->data;
                }

                continue;
            }
            foreach ($el->attributes ?? [] as $attribute) {
                if (in_array(strtolower((string) $attribute->localName), ['src', 'href'], true)
                    && preg_match('/^(?:[a-z][a-z0-9+.\-]*:|\/\/|\\\\)/i', trim($attribute->value)) === 1) {
                    throw new TemplateException("The template's {$kind} carries a direct link to an outside resource.");
                }
            }
            if ($el->namespaceURI !== self::NS_W) {
                continue;
            }
            if ($el->localName === 'fldSimple') {
                if (preg_match(self::FETCHING_FIELDS, $el->getAttributeNS(self::NS_W, 'instr')) === 1) {
                    $refuse();
                }
            } elseif ($el->localName === 'fldChar') {
                $type = $el->getAttributeNS(self::NS_W, 'fldCharType');
                if ($type === 'begin') {
                    $stack[] = ['', 0];
                } elseif (($type === 'end' || $type === 'separate') && $stack !== []) {
                    if ($fetches($stack[count($stack) - 1])) {
                        $refuse();
                    }
                    if ($type === 'end') {
                        array_pop($stack);
                    }
                }
            }
        }
        foreach ($stack as $field) {
            if ($fetches($field)) {
                $refuse();
            }
        }
    }

    /**
     * Every element, and every piece of text inside a `w:instrText`, in document
     * order and each once: text elements nested in each other are not read again
     * at every level, and a field mark hidden in one is still seen.
     *
     * @return \Generator<int, DOMElement|DOMText>
     */
    private static function fieldNodes(\DOMNode $root): \Generator
    {
        $open = [[$root, false]]; // [node, whether it is inside an instruction], the next one last
        while ($open !== []) {
            [$node, $inside] = array_pop($open);
            if ($node instanceof DOMText) {
                if ($inside) {
                    yield $node;
                }
            } elseif ($node instanceof DOMElement) {
                yield $node;
                $inside = $inside || ($node->localName === 'instrText' && $node->namespaceURI === self::NS_W);
            }
            for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
                $open[] = [$child, $inside];
            }
        }
    }

    /**
     * Every relationship id the part uses: any attribute in a relationships
     * namespace (`r:id`, `r:embed`, `r:link`, `r:pict` ...).
     *
     * @return list<string>
     */
    private static function usedRelIds(DOMDocument $dom): array
    {
        $ids = [];
        foreach ($dom->getElementsByTagName('*') as $el) {
            foreach ($el->attributes ?? [] as $attribute) {
                if (is_string($attribute->namespaceURI) && str_ends_with($attribute->namespaceURI, '/relationships') && $attribute->value !== '') {
                    $ids[$attribute->value] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /** Magic bytes for each carried media format. */
    public static function looksLike(string $ext, string $bytes): bool
    {
        return match ($ext) {
            'png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'jpeg', 'jpg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'),
            'bmp' => str_starts_with($bytes, 'BM'),
            'tif', 'tiff' => str_starts_with($bytes, "II*\x00") || str_starts_with($bytes, "MM\x00*"),
            'emf' => str_starts_with($bytes, "\x01\x00\x00\x00") && substr($bytes, 40, 4) === ' EMF',
            'wmf' => str_starts_with($bytes, "\xD7\xCD\xC6\x9A")
                || ((str_starts_with($bytes, "\x01\x00") || str_starts_with($bytes, "\x02\x00")) && substr($bytes, 2, 2) === "\x09\x00"),
            default => false,
        };
    }

    // ─── Section ─────────────────────────────────────────────────────────

    /** The body's own (last) `w:sectPr` -- the section the document ends with. */
    private static function bodySectPr(DOMDocument $document): ?DOMElement
    {
        $root = $document->documentElement;
        $body = $root !== null ? self::child($root, 'body') : null;
        if ($body === null) {
            return null;
        }
        $last = null;
        foreach ($body->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $last = $node;
            }
        }

        return $last !== null && $last->namespaceURI === self::NS_W && $last->localName === 'sectPr' ? $last : null;
    }

    /** @return array{w: ?int, h: ?int, landscape: bool, top: ?int, right: ?int, bottom: ?int, left: ?int, header: ?int, footer: ?int, gutter: ?int} */
    private static function geometry(DOMElement $sectPr): array
    {
        $pgSz = self::child($sectPr, 'pgSz');
        $pgMar = self::child($sectPr, 'pgMar');
        $twips = static function (?DOMElement $el, string $name, int $min): ?int {
            if ($el === null) {
                return null;
            }
            $value = $el->getAttributeNS(self::NS_W, $name);
            if (preg_match('/^-?\d{1,6}$/', $value) !== 1) {
                return null;
            }
            $value = (int) $value;

            return $value >= $min && $value <= self::MAX_TWIPS ? $value : null;
        };

        return [
            'w' => $twips($pgSz, 'w', 1),
            'h' => $twips($pgSz, 'h', 1),
            'landscape' => $pgSz !== null && $pgSz->getAttributeNS(self::NS_W, 'orient') === 'landscape',
            // Word allows a negative top/bottom: "exactly this, even if text overlaps".
            'top' => $twips($pgMar, 'top', -self::MAX_TWIPS),
            'right' => $twips($pgMar, 'right', 0),
            'bottom' => $twips($pgMar, 'bottom', -self::MAX_TWIPS),
            'left' => $twips($pgMar, 'left', 0),
            'header' => $twips($pgMar, 'header', 0),
            'footer' => $twips($pgMar, 'footer', 0),
            'gutter' => $twips($pgMar, 'gutter', 0),
        ];
    }

    /** @throws TemplateException */
    private static function readEvenAndOdd(SourceArchive $zip): bool
    {
        $xml = $zip->read('word/settings.xml');
        if ($xml === null) {
            return false;
        }
        $root = self::dom($xml, 'settings')->documentElement;

        return $root !== null && self::isOn(self::child($root, 'evenAndOddHeaders'));
    }

    // ─── Relationships ───────────────────────────────────────────────────

    /**
     * A `.rels` part as id => {type (last path segment), target, external}.
     *
     * @return array<string, array{type: string, target: string, external: bool}>
     *
     * @throws TemplateException
     */
    private static function rels(SourceArchive $zip, string $path): array
    {
        $xml = $zip->read($path);
        if ($xml === null) {
            return [];
        }
        if (strlen($xml) > self::PART_LIMIT) {
            throw new TemplateException('A relationship part in the template is too large.');
        }
        $out = [];
        foreach (self::dom($xml, 'relationships')->getElementsByTagName('*') as $el) {
            if ($el->localName !== 'Relationship') {
                continue;
            }
            $id = $el->getAttribute('Id');
            $type = $el->getAttribute('Type');
            if ($id === '' || isset($out[$id])) {
                throw new TemplateException('A relationship part in the template has a missing or repeated id.');
            }
            $out[$id] = [
                'type' => substr($type, (int) strrpos($type, '/') + 1),
                'target' => $el->getAttribute('Target'),
                'external' => strcasecmp($el->getAttribute('TargetMode'), 'External') === 0,
            ];
        }

        return $out;
    }

    private static function relId(DOMElement $el): string
    {
        foreach ($el->attributes ?? [] as $attribute) {
            if ($attribute->localName === 'id' && is_string($attribute->namespaceURI) && str_ends_with($attribute->namespaceURI, '/relationships')) {
                return $attribute->value;
            }
        }

        return '';
    }

    /** `word/header1.xml` => `word/_rels/header1.xml.rels`. */
    private static function relsPathOf(string $part): string
    {
        $slash = strrpos($part, '/');
        $dir = $slash === false ? '' : substr($part, 0, $slash + 1);
        $name = $slash === false ? $part : substr($part, $slash + 1);

        return $dir . '_rels/' . $name . '.rels';
    }

    /**
     * A relationship target as a package path. Absolute targets start at the
     * root; `..` may climb, but never out of the package.
     *
     * @throws TemplateException
     */
    private static function resolve(string $base, string $target): string
    {
        $target = rawurldecode($target);
        if ($target === '' || str_contains($target, "\0") || str_contains($target, '\\') || preg_match('/^[a-z][a-z0-9+.\-]*:/i', $target) === 1) {
            throw new TemplateException('A relationship in the template has a target that is not a part of the package.');
        }
        $path = str_starts_with($target, '/') ? substr($target, 1) : $base . $target;
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($out === []) {
                    throw new TemplateException('A relationship in the template points outside the package.');
                }
                array_pop($out);

                continue;
            }
            $out[] = $segment;
        }

        return implode('/', $out);
    }

    // ─── XML ─────────────────────────────────────────────────────────────

    /** @throws TemplateException */
    private static function dom(string $xml, string $what, bool $carried = false): DOMDocument
    {
        if (PartXml::declaresDoctype($xml)) {
            throw new TemplateException("The template's {$what} part declares a DOCTYPE, which is refused.");
        }
        $dom = PartXml::dom($xml);
        // A part copied into the output has to be right, not only readable: libxml
        // reads past an undeclared prefix, and Word then cannot open the file.
        if ($dom === null || $dom->documentElement === null || ($carried && ! PartXml::isStrictlyWellFormed($xml))) {
            throw new TemplateException("The template's {$what} part is not well-formed XML.");
        }

        return $dom;
    }

    private static function child(DOMElement $parent, string $local): ?DOMElement
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->namespaceURI === self::NS_W && $node->localName === $local) {
                return $node;
            }
        }

        return null;
    }

    /** An on/off property: present and not `false` / `0` / `off`. */
    private static function isOn(?DOMElement $el): bool
    {
        if ($el === null) {
            return false;
        }
        $val = strtolower($el->getAttributeNS(self::NS_W, 'val'));

        return ! in_array($val, ['false', '0', 'off'], true);
    }

    private static function attr(string $value): string
    {
        return Xml::attr($value);
    }
}
