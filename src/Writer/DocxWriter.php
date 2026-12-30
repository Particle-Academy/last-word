<?php

declare(strict_types=1);

namespace LastWord\Writer;

use LastWord\Helpers\Chart;
use LastWord\Helpers\ImageSize;
use LastWord\Helpers\Xml;
use LastWord\Schema\RunWalk;
use LastWord\Schema\Revisions;
use LastWord\Schema\Schema;
use LastWord\Schema\Shapes;
use LastWord\Schema\Styles;
use RuntimeException;
use ZipArchive;

/**
 * DOCX (Office Open XML / WordprocessingML) writer. Takes a Doc model and
 * produces a `.docx` file Word / Pages / Google Docs / LibreOffice Writer
 * can open.
 *
 * The DOCX format is a zip archive of XML parts following ECMA-376. This
 * writer ships the minimal viable set, in a FIXED entry order:
 *
 *   [Content_Types].xml
 *   _rels/.rels
 *   docProps/core.xml      (dc:title — only when the doc has a title)
 *   word/document.xml
 *   word/styles.xml        (Normal, Title, Heading1-6, Quote, CodeBlock,
 *                           ListParagraph + InlineCode / Hyperlink char styles)
 *   word/numbering.xml     (bullet + decimal abstract numbering, 6 indent
 *                           levels; one fresh instance per ordered list so
 *                           numbering restarts)
 *   word/_rels/document.xml.rels  (styles, numbering, hyperlinks, images, charts)
 *   word/media/imageN.png|jpeg    (decoded data-URL images)
 *   word/charts/chartN.xml        (one per chart block, then its
 *   word/charts/_rels/chartN.xml.rels   relationships and the workbook
 *   word/embeddings/Microsoft_Excel_WorksheetN.xlsx   "Edit Data" opens)
 *
 * Determinism: no timestamps anywhere in the XML, fixed entry order, and
 * every zip entry's mtime pinned via ZipArchive::setMtimeIndex() — calling
 * toBytes() twice on the same doc yields identical bytes.
 *
 * Cross-language parity: the metadata slots match the Node mirror
 * (@particle-academy/last-word) byte-for-byte — the title lives in
 * docProps/core.xml (dc:title) and code/quote blocks are wrapped in w:sdt
 * content controls tagged `lastword:code[:{lang}]` / `lastword:quote`, so a
 * file written by either engine reads identically in the other. (Before
 * 0.2.0 this writer used a Title-styled paragraph and an invisible
 * `LastWordCode_{lang}` bookmark; the reader still accepts both.)
 *
 * Block → OOXML mapping:
 *   heading    — w:p with pStyle Heading{n}
 *   paragraph  — w:p (+ w:jc for align)
 *   list       — w:p per item with numPr (ilvl per nesting depth)
 *   table      — w:tbl with grid; header rows get w:tblHeader + shading +
 *                forced-bold runs
 *   code       — w:sdt tagged `lastword:code[:{lang}]` wrapping one
 *                CodeBlock-styled w:p per line
 *   quote      — w:sdt tagged `lastword:quote` wrapping Quote-styled
 *                paragraphs
 *   image      — w:drawing inline; extents from widthPx/heightPx or sniffed
 *                from the bytes (PNG IHDR / JPEG SOF), capped at 6.5in width
 *   chart      — w:drawing inline holding a DrawingML chart (c:chart), written
 *                from the block's ECharts `option` (see Helpers\Chart and
 *                ChartPart); sized from widthPx/heightPx or `width` (% of the
 *                text column), the full column by default
 *   pageBreak  — w:br w:type="page"; with `page`, a new section (below)
 *   hr         — empty paragraph with a bottom border
 *
 * Mixed pages: each stretch (Schema::stretches()) is a Word section. A section's
 * w:sectPr goes in a dedicated empty paragraph after its last block, and the body's
 * own w:sectPr is the last stretch's. No w:type is written for a new page: absent is
 * nextPage, so the section break is the page break and no w:br goes with it. A break
 * whose page says `start: "continuous"` writes w:type continuous, so the next stretch
 * (its columns) starts on the same page. A stretch's `columns` is its w:cols, and a
 * columnBreak block a w:br w:type="column". A one-line band has
 * tab stops at the text width and a table band a grid against it, so each width
 * gets its own part. The first stretch keeps the parts a document of one stretch
 * has, by slot; later ones number from {@see LATER_PART_NUMBER}.
 */
final class DocxWriter
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_WP = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const NS_PIC = 'http://schemas.openxmlformats.org/drawingml/2006/picture';

    private const NS_C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

    /** EMU per pixel at 96dpi. */
    private const EMU_PER_PX = 9525;

    /** EMU per twip (1/1440in): the text column is measured in twips, a drawing in EMU. */
    private const EMU_PER_TWIP = 635;

    /** Max image width: 6.5in (letter width minus 1in margins) in EMU. */
    private const MAX_IMAGE_WIDTH_EMU = 5943600;

    /**
     * Fixed mtime (1980-01-02 UTC) stamped on every zip entry so archive
     * bytes are deterministic. The XML content itself carries no timestamps.
     */
    private const FIXED_MTIME = 315619200;

    /** Shaded fill for header cells + code blocks (hex, no #). */
    private const HEADER_FILL = 'E7E7E7';

    /**
     * SDT tag prefixes used to round-trip block metadata that OOXML has no
     * slot for. Shared verbatim with the Node mirror (`SDT_TAG_CODE` /
     * `SDT_TAG_QUOTE` in @particle-academy/last-word).
     */
    public const SDT_TAG_CODE = 'lastword:code';

    public const SDT_TAG_QUOTE = 'lastword:quote';

    /** Wraps a `{blocks}` header or footer's content (last-word#6). */
    public const SDT_TAG_BAND = 'lastword:band';

    /** Relationships beyond styles(rId1) + numbering(rId2), keyed by rId. */
    private array $rels = [];

    /** @var array<array-key, string> The relationship id of each link target in the part being written. */
    private array $linkIds = [];

    /** @var array<array-key, string> The same, for the footnotes part. */
    private array $footnoteLinkIds = [];

    /** Media files queued for the archive, keyed by archive path: each distinct image once. */
    private array $mediaFiles = [];

    /** @var array<string, string|null> a data URL already decoded => its media path; null when unusable */
    private array $imageFiles = [];

    /** @var array<string, string> extension and hash of an image's bytes => its media path */
    private array $mediaPaths = [];

    private int $relCounter = 2;

    private int $imageCounter = 0;

    /**
     * Chart parts queued for the archive, in order: chart number => its chart
     * XML, relationships and workbook parts. The workbook is zipped at packaging
     * time, where the scratch directory exists.
     *
     * @var array<int, array{xml: string, rels: string, workbook: array<string, string>}>
     */
    private array $charts = [];

    /**
     * A chart's drawing id is offset from the images' so the two can never
     * collide: images number theirs 1, 2, 3 ... as they always have, and Word
     * treats a repeated wp:docPr id as a damaged document.
     */
    private const CHART_DOCPR_BASE = 10000;

    /** Shapes and text boxes number theirs above the charts' (at most {@see Shapes::MAX_SHAPES}). */
    private const SHAPE_DOCPR_BASE = 20000;

    /** Shapes written so far: each one's name, and its stacking order when it floats. */
    private int $shapeCounter = 0;

    /** Inside a text box's content: a heading there is not a table of contents entry. */
    private bool $inTextBox = false;

    /** Added to every wp:docPr id: the largest a template's letterhead parts use (last-word#5). */
    private int $drawingIdOffset = 0;

    /** Number of ordered-list numbering instances allocated (numIds 2..N+1). */
    private int $orderedListCount = 0;

    /**
     * Twips of horizontal space between the page margins, set from the doc's
     * `page` block before any block renders. Table grids are laid out against
     * it.
     */
    private int $contentWidth = 9360;

    /**
     * The document's own running headers and footers, as finished parts: part
     * name => part XML, the name `{kind}{n}` numbered by SLOT -- 1 the default
     * (`page.header`), 2 the first page (`page.firstHeader`), 3 even pages
     * (`page.evenHeader`) -- and written as `word/{name}.xml` with relationship
     * id `rId{Kind}{n}`. Empty when none were asked for, and then nothing about
     * the package changes.
     *
     * @var array<string, string>
     */
    private array $bands = [];

    /**
     * A `{blocks}` band's OWN relationships (last-word#6), part name => rId =>
     * rel, written as `word/_rels/{name}.xml.rels`. Scoped to that part, so its
     * ids (rId1, rId2 ...) cannot collide with the document's or a template
     * part's.
     *
     * @var array<string, array<string, array{type: string, target: string}>>
     */
    private array $bandRels = [];

    /** The cached result an AUTHOR field gets: `meta.author`, or "". */
    private string $fieldAuthor = '';

    /** The cached result a SECTION field gets: the number of the stretch the part is written for. */
    private string $fieldSection = '1';

    /** The cached result a TITLE field gets: the document `title`, or "". */
    private string $fieldTitle = '';

    /** The slot a band part is numbered by: `{kind}1` default, `{kind}2` first, `{kind}3` even. */
    private const SLOT_NUMBERS = ['default' => 1, 'first' => 2, 'even' => 3];

    /**
     * The number the first part of a later stretch takes: past the first stretch's
     * slots, and past {@see TemplateSection::FIRST_PAGE_ONLY_NUMBER}. A template's
     * parts number 1 up, and at most 3 (default, first, even).
     */
    private const LATER_PART_NUMBER = 5;

    /** Where a band was set and the text width it was drawn at => its part: one part per width, not per stretch. */
    private array $bandPartAt = [];

    /** @var array<string, bool> Whether the band set at an origin has a `{section}` token. */
    private array $showsSectionAt = [];

    /** The empty part a kind's later stretches share, kind => part name. */
    private array $blankPart = [];

    /** The next part number for a later stretch, kind => number. */
    private array $nextPart = [];

    /** A section break's dedicated paragraph takes as little of the page it ends as Word allows. */
    private const SECTION_PARAGRAPH = '<w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/><w:rPr><w:sz w:val="2"/></w:rPr>';

    /**
     * True while a `{blocks}` band renders: `{page}` / `{pages}` in run text are
     * live fields there, and chart / pageBreak blocks render as nothing.
     */
    private bool $inBand = false;

    /**
     * The document's footnotes, id => `w:footnote` content (without the
     * wrapper), numbered 1, 2, 3 in document order as their runs render. The
     * separator (-1) and continuation separator (0) Word requires are written
     * around them. Empty without a footnote, and then nothing about the package
     * changes.
     *
     * @var array<int, string>
     */
    private array $footnotes = [];

    /**
     * word/footnotes.xml's OWN relationships (its links and images), written as
     * `word/_rels/footnotes.xml.rels`. Scoped to that part, as a band's are.
     *
     * @var array<string, array{type: string, target: string}>
     */
    private array $footnoteRels = [];

    private int $footnoteRelCounter = 0;

    /** The document's review comments: their range markers and parts. Empty without any. */
    private ?CommentsPart $commentsPart = null;

    /** True while a footnote's blocks render: a footnote run inside one renders as nothing. */
    private bool $inFootnote = false;

    /** The last `w:id` given to a tracked change or a move range: they number from 1, in the order written. */
    private int $revisionId = 0;

    /**
     * Each move's runs, per direction (`from|name`, `to|name`): how many the body
     * holds, how many are written, and the id of its range, so the range opens
     * before the first and closes after the last.
     *
     * @var array<string, array{total: int, seen: int, id: int}>
     */
    private array $moveRanges = [];

    /** Whether this document needs word/settings.xml (a page colour, even/odd headers, or footnotes). */
    private bool $hasSettings = false;

    /** Whether this document has a page colour (`w:displayBackgroundShape` in settings). */
    private bool $hasBackground = false;

    /** The last `w:bookmarkStart` id used: ids are unique across the body, a toc's included. */
    private int $bookmarkId = 0;

    /**
     * The body's bookmarks, lower-cased name => name: an internal link is
     * matched ignoring case, as Word does, and written in its bookmark's spelling.
     *
     * @var array<string, string>
     */
    private array $bookmarkNames = [];

    /**
     * The deepest heading level any `toc` block lists, 0 without one. Headings at
     * or above it get a hidden `_Toc` bookmark for the toc's entries to link to.
     */
    private int $tocLevels = 0;

    /**
     * The body's headings a toc may list, in document order, as they render.
     *
     * @var list<array{level: int, text: string, name: string}>
     */
    private array $tocHeadings = [];

    /**
     * Each `toc` block's levels, by the number of the placeholder it rendered as.
     * A toc lists headings that come after it, so it is written once the whole
     * body has rendered.
     *
     * @var list<int>
     */
    private array $tocBlocks = [];

    /**
     * The kinds ('header' | 'footer') whose parts come from the template's
     * section (last-word#5) rather than the document's own band. Empty without
     * a section template, and then nothing about the package changes.
     *
     * @var list<string>
     */
    private array $templateKinds = [];

    /** `w:evenAndOddHeaders` carried from the template, because an even-page part it carries needs it. */
    private bool $evenAndOdd = false;

    /** Word's largest page-border `w:space`, in points (ECMA-376 17.6.10). */
    private const PAGE_BORDER_MAX_SPACE = 31;

    /** How far a list's number or bullet hangs out from its text, in twips. */
    public const LIST_HANGING = 360;

    /** The furthest Word indents, in twips. */
    public const MAX_INDENT = 31680;

    /** The style each entry of `styles` stands for. */
    private const STYLE_IDS = [
        'title' => 'Title', 'heading1' => 'Heading1', 'heading2' => 'Heading2', 'heading3' => 'Heading3', 'heading4' => 'Heading4',
        'heading5' => 'Heading5', 'heading6' => 'Heading6', 'paragraph' => 'Normal', 'list' => 'ListParagraph', 'quote' => 'Quote',
        'codeBlock' => 'CodeBlock', 'inlineCode' => 'InlineCode', 'footnote' => 'FootnoteText',
    ];

    /** Every size and space this document is written with ({@see Styles::effective()}). @var array<string, array<string, int|float>> */
    private array $styles = [];

    /** What of those its `styles` say. @var array<string, array<string, int|float>> */
    private array $given = [];

    /** The document's default size, in half-points. */
    private int $defaultHalfPoints = 22;

    /** A band's default type: small and muted, so it frames the page rather than competing with it. */
    private const BAND_SIZE_PT = 9;

    private const BAND_COLOR = '6B7280';

    /** Page sizes in twips (1/1440in), portrait. */
    private const PAGE_SIZES = [
        'letter' => [12240, 15840],
        'legal' => [12240, 20160],
        'a4' => [11906, 16838],
    ];

    /**
     * Cell margins every table gets unless it says otherwise, in POINTS —
     * 3 / 5.4 / 3 / 5.4, which is 60 / 108 / 60 / 108 twips. 108 is the value
     * Word itself uses for default side margins, which is why it reads as an
     * odd number rather than a round one.
     */
    private const DEFAULT_CELL_MARGINS_PT = ['top' => 3, 'left' => 5.4, 'bottom' => 3, 'right' => 5.4];

    /** The border every table edge gets unless it says otherwise. */
    private const DEFAULT_BORDER = ['style' => 'single', 'sz' => 4, 'color' => 'auto'];

    /**
     * @param  string|null  $tempDir  Override the temp dir used while ZipArchive
     *                                assembles the archive. Defaults to
     *                                {@see sys_get_temp_dir()}; callers running in
     *                                sandboxes where that path isn't writable can
     *                                pass their own.
     */
    public function __construct(
        private ?string $tempDir = null,
        /**
         * A house template whose styles + theme this document is rendered onto
         * (last-word#3). Null is the built-in look, byte-for-byte as before.
         */
        private ?DocxTemplate $template = null,
    ) {
    }

    /**
     * Write a document to disk.
     *
     * @param  array<string, mixed>  $doc
     * @return array{path: string, bytes: int, blocks: int}
     */
    public function write(array $doc, string $path): array
    {
        $bytes = $this->toBytes($doc);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create directory: {$dir}");
        }
        $ok = file_put_contents($path, $bytes);
        if ($ok === false) {
            throw new RuntimeException("Could not write file: {$path}");
        }

        return [
            'path' => $path,
            'bytes' => strlen($bytes),
            'blocks' => count($doc['blocks'] ?? []),
        ];
    }

    /**
     * Build the DOCX archive and return its bytes.
     *
     * @param  array<string, mixed>  $doc
     */
    public function toBytes(array $doc): string
    {
        $this->rels = [];
        $this->linkIds = [];
        $this->footnoteLinkIds = [];
        $this->mediaFiles = [];
        $this->imageFiles = [];
        $this->mediaPaths = [];
        // rId1 = styles, rId2 = numbering, and rId3 = the template's theme when
        // there is one -- so image and hyperlink rels start at rId4 in that case.
        // Reserving it here rather than appending later is what keeps a theme
        // from colliding with the first image in a templated document.
        $this->relCounter = $this->template !== null && $this->template->hasTheme() ? 3 : 2;
        $this->imageCounter = 0;
        $this->shapeCounter = 0;
        $this->inTextBox = false;
        // Drawing ids are unique across the package, the template's letterhead
        // parts included, so ours start above the largest it uses. Zero without
        // a section template: the ids are what they always were.
        $this->drawingIdOffset = $this->template?->section()?->maxDrawingId() ?? 0;
        $this->charts = [];
        $this->orderedListCount = 0;
        $this->footnotes = [];
        $this->footnoteRels = [];
        $this->footnoteRelCounter = 0;
        $this->inFootnote = false;
        $this->bookmarkId = 0;
        $this->bookmarkNames = [];
        foreach (RunWalk::all($doc) as ['run' => $run, 'where' => $where]) {
            if ($where === 'body' && Schema::isBookmarkName($run['bookmark'] ?? null)) {
                $this->bookmarkNames[strtolower($run['bookmark'])] ??= $run['bookmark'];
            }
        }
        $this->tocHeadings = [];
        $this->tocBlocks = [];
        $this->tocLevels = 0;
        foreach (is_array($doc['blocks'] ?? null) ? $doc['blocks'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'toc') {
                $this->tocLevels = max($this->tocLevels, self::tocLevelsOf($block));
            }
        }
        $this->startRevisions($doc);
        $this->useStyles($doc);

        $hasTitle = array_key_exists('title', $doc);
        // meta.author (0.16.0) is dc:creator, beside the title in the core
        // part; a document with neither writes no core part, as before.
        $author = is_array($doc['meta'] ?? null) && is_string($doc['meta']['author'] ?? null) && $doc['meta']['author'] !== ''
            ? $doc['meta']['author']
            : null;
        $hasCore = $hasTitle || $author !== null;
        $this->fieldAuthor = $author ?? '';
        $this->fieldTitle = is_string($doc['title'] ?? null) ? $doc['title'] : '';
        $this->commentsPart = new CommentsPart($doc);

        // Build document.xml first — it registers hyperlink/image rels and
        // media files, and counts the ordered-list numbering instances the
        // numbering part must declare.
        $documentXml = $this->buildDocumentXml($doc);

        // ZipArchive needs a real path; assemble in a dedicated per-call
        // subdirectory (same pattern as dark-slide) so its internal scratch
        // file has a clean place to live.
        $base = rtrim($this->tempDir ?? sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $tmpDir = $base . DIRECTORY_SEPARATOR . 'last-word-' . bin2hex(random_bytes(8));
        if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException("Could not allocate temp dir for DOCX archive at: {$tmpDir}. Override the temp directory by passing it to the DocxWriter constructor.");
        }
        $tmp = $tmpDir . DIRECTORY_SEPARATOR . 'document.docx';

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Could not open zip archive for writing.');
            }

            // Fixed entry order — part of the determinism contract.
            $zip->addFromString('[Content_Types].xml', $this->buildContentTypes($hasCore));
            $zip->addFromString('_rels/.rels', $this->buildTopRels($hasCore));
            if ($hasCore) {
                $zip->addFromString('docProps/core.xml', $this->buildCoreXml($hasTitle ? (string) $doc['title'] : null, $author));
            }
            $zip->addFromString('word/document.xml', $documentXml);
            $zip->addFromString('word/styles.xml', $this->buildStyles($doc));
            $zip->addFromString('word/numbering.xml', $this->buildNumbering());
            if ($this->hasSettings) {
                $zip->addFromString('word/settings.xml', $this->buildSettings());
            }
            if ($this->template !== null && $this->template->hasTheme()) {
                // The theme travels WITH the styles. A style that names a theme
                // colour or font ("accent1", "majorHAnsi") resolves against
                // whatever theme is in the package, so styles without their theme
                // give the template's structure in the default's colours.
                $zip->addFromString('word/theme/theme1.xml', (string) $this->template->theme());
            }
            foreach ($this->bands as $name => $xml) {
                $zip->addFromString('word/' . $name . '.xml', $xml);
                if (($this->bandRels[$name] ?? []) !== []) {
                    $zip->addFromString('word/_rels/' . $name . '.xml.rels', $this->relsXml($this->bandRels[$name]));
                }
            }
            // The template's letterhead parts, byte for byte, each followed by
            // its own regenerated relationships (last-word#5).
            foreach ($this->templateParts() as $name => $part) {
                $zip->addFromString($name, $part['xml']);
                if ($part['rels'] !== null) {
                    $zip->addFromString('word/_rels/' . substr($name, strlen('word/')) . '.rels', $part['rels']);
                }
            }
            if ($this->footnotes !== []) {
                $zip->addFromString('word/footnotes.xml', $this->buildFootnotes());
                if ($this->footnoteRels !== []) {
                    $zip->addFromString('word/_rels/footnotes.xml.rels', $this->relsXml($this->footnoteRels));
                }
            }
            if ($this->commentsPart->has()) {
                $zip->addFromString('word/comments.xml', $this->commentsPart->commentsXml());
                if ($this->commentsPart->hasExtended()) {
                    $zip->addFromString('word/commentsExtended.xml', $this->commentsPart->extendedXml());
                }
            }
            $zip->addFromString('word/_rels/document.xml.rels', $this->buildDocumentRels());
            foreach ($this->mediaFiles as $archivePath => $bytes) {
                $zip->addFromString($archivePath, $bytes);
            }
            foreach ($this->templateMedia() as $archivePath => $bytes) {
                $zip->addFromString($archivePath, $bytes);
            }
            foreach ($this->charts as $n => $chart) {
                $zip->addFromString("word/charts/chart{$n}.xml", $chart['xml']);
                $zip->addFromString("word/charts/_rels/chart{$n}.xml.rels", $chart['rels']);
                $zip->addFromString(
                    "word/embeddings/Microsoft_Excel_Worksheet{$n}.xlsx",
                    $this->zipParts($chart['workbook'], $tmpDir . DIRECTORY_SEPARATOR . "workbook{$n}.xlsx"),
                );
            }

            // Pin every entry's mtime so the archive bytes are reproducible.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $zip->setMtimeIndex($i, self::FIXED_MTIME);
            }

            $zip->close();

            $contents = file_get_contents($tmp);
            if ($contents === false) {
                throw new RuntimeException('Could not read back the assembled DOCX archive.');
            }

            return $contents;
        } finally {
            @unlink($tmp);
            // A workbook left behind only when packaging failed part-way.
            foreach (array_keys($this->charts) as $n) {
                $workbook = $tmpDir . DIRECTORY_SEPARATOR . "workbook{$n}.xlsx";
                if (is_file($workbook)) {
                    @unlink($workbook);
                }
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * A nested package -- a chart's embedded workbook -- as bytes, with the same
     * fixed entry order and pinned mtimes as the document itself, so a document
     * with a chart is as reproducible as one without.
     *
     * @param  array<string, string>  $parts
     */
    private function zipParts(array $parts, string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not open the chart workbook archive for writing.');
        }
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $zip->setMtimeIndex($i, self::FIXED_MTIME);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);
        if ($bytes === false) {
            throw new RuntimeException('Could not read back the chart workbook archive.');
        }

        return $bytes;
    }

    // ─── Running header / footer ─────────────────────────────────────────

    /**
     * A band spec, normalised; null when it asks for nothing.
     *
     * @return array{left: string, center: string, right: string, size: float, color: string}|null
     */
    private static function band(mixed $spec): ?array
    {
        if (!is_array($spec)) {
            return null;
        }
        $slot = static fn (string $k): string => is_string($spec[$k] ?? null) ? $spec[$k] : '';
        $band = ['left' => $slot('left'), 'center' => $slot('center'), 'right' => $slot('right')];
        if ($band['left'] === '' && $band['center'] === '' && $band['right'] === '') {
            return null;
        }
        $band['size'] = is_numeric($spec['size'] ?? null) && (float) $spec['size'] > 0 ? (float) $spec['size'] : (float) self::BAND_SIZE_PT;
        $band['color'] = self::hex($spec['color'] ?? null) ?? self::BAND_COLOR;

        return $band;
    }

    /**
     * One paragraph: left, TAB, centre, TAB, right, against a centre tab stop at
     * half the content width and a right one at its edge -- so the three slots
     * sit where a reader expects whatever the margins are.
     *
     * @param  array{left: string, center: string, right: string, size: float, color: string}  $band
     */
    private function bandXml(string $kind, array $band): string
    {
        $rPr = '<w:rPr><w:color w:val="' . $band['color'] . '"/><w:sz w:val="' . self::halfPoints($band['size']) . '"/></w:rPr>';
        $tag = $kind === 'header' ? 'w:hdr' : 'w:ftr';

        return Xml::declaration()
            . '<' . $tag . ' xmlns:w="' . self::NS_W . '" xmlns:r="' . self::NS_R . '">'
            . '<w:p><w:pPr><w:tabs>'
            . '<w:tab w:val="center" w:pos="' . intdiv($this->contentWidth, 2) . '"/>'
            . '<w:tab w:val="right" w:pos="' . $this->contentWidth . '"/>'
            . '</w:tabs><w:spacing w:before="0" w:after="0"/></w:pPr>'
            . $this->bandRuns($band['left'], $rPr)
            . '<w:r>' . $rPr . '<w:tab/></w:r>'
            . $this->bandRuns($band['center'], $rPr)
            . '<w:r>' . $rPr . '<w:tab/></w:r>'
            . $this->bandRuns($band['right'], $rPr)
            . '</w:p>'
            . '</' . $tag . '>';
    }

    /**
     * A `{blocks}` header or footer (last-word#6), through the body's own block
     * renderer, as a complete part.
     *
     * Rendered with the part's OWN relationships swapped in, so an image or a
     * link registers in `word/_rels/{kind}1.xml.rels` and its rId is scoped to
     * this part. Media share the document's counter and so its `image{n}` names,
     * and drawing ids share {@see $drawingIdOffset}: nothing in the package can
     * repeat a media name or a `wp:docPr` id, whether it came from the body, the
     * other band, or a template's letterhead (`template{n}`, below the offset).
     *
     * @param  list<mixed>  $blocks
     */
    private function blocksBandXml(string $name, string $kind, array $blocks): string
    {
        [$rels, $counter, $linkIds] = [$this->rels, $this->relCounter, $this->linkIds];
        $this->rels = [];
        $this->linkIds = [];
        $this->relCounter = 0;
        $this->inBand = true;
        try {
            $content = $this->renderBlocks($blocks);
        } finally {
            $this->bandRels[$name] = $this->rels;
            $this->inBand = false;
            [$this->rels, $this->relCounter, $this->linkIds] = [$rels, $counter, $linkIds];
        }
        // A block container must end in a paragraph, as a table cell must.
        if (!str_ends_with($content, '</w:p>') && !str_ends_with($content, '<w:p/>')) {
            $content .= '<w:p/>';
        }
        $tag = $kind === 'header' ? 'w:hdr' : 'w:ftr';

        // Wrapped in a content control tagged `lastword:band` -- the slot code
        // and quote blocks already use, and the wrapper Word itself puts round
        // its page-number footers -- so a blocks band reads back as blocks even
        // when it is one plain paragraph, which would otherwise read as the
        // one-line band.
        return Xml::declaration()
            . '<' . $tag
            . ' xmlns:w="' . self::NS_W . '"'
            . ' xmlns:r="' . self::NS_R . '"'
            . ' xmlns:wp="' . self::NS_WP . '"'
            . ' xmlns:a="' . self::NS_A . '"'
            . ' xmlns:pic="' . self::NS_PIC . '">'
            . '<w:sdt><w:sdtPr><w:tag w:val="' . self::SDT_TAG_BAND . '"/></w:sdtPr><w:sdtContent>'
            . $content
            . '</w:sdtContent></w:sdt>'
            . '</' . $tag . '>';
    }

    /**
     * Text with its field tokens ({@see Schema::FIELD_TOKEN}) as live fields:
     * `{page}` PAGE, `{pages}` NUMPAGES, `{date:yyyy-MM-dd}` DATE with its
     * picture, and the rest. Anything else is literal text.
     *
     * COMPLEX fields (begin / instrText / separate / result / end), every piece a
     * run carrying the band's formatting. A `w:fldSimple` rendered its number in
     * the paragraph's default size and colour in LibreOffice -- a black 11pt "2"
     * in a grey 9pt footer -- because only the cached result run was styled.
     */
    private function bandRuns(string $text, string $rPr): string
    {
        $out = '';
        foreach (Schema::splitFieldTokens($text) as $piece) {
            $out .= is_array($piece)
                ? $this->fieldRuns($piece, '<w:r>' . $rPr)
                : '<w:r>' . $rPr . '<w:t xml:space="preserve">' . Xml::text($piece) . '</w:t></w:r>';
        }

        return $out;
    }

    /**
     * One field token as a complex field, every piece opened with `$open`
     * (`<w:r>` and the run's properties): begin, the instruction between single
     * spaces (` DATE \@ "yyyy-MM-dd" `), separate, the cached result, end.
     *
     * The cached result is what a viewer, and LibreOffice for the fields it does
     * not compute, show before the fields update, so it is the value when the
     * writer knows it and nothing when it does not -- never a guess, and never
     * the clock, which would make the same document write different bytes:
     * the section's number for SECTION, `1` for PAGE, NUMPAGES and SECTIONPAGES
     * (Word lays them out);
     * the author and the title for AUTHOR and TITLE (`meta.author`, `title`;
     * empty without one); and no result run at all for DATE, TIME and FILENAME.
     *
     * A body field run passes its own text as `$cached`, and that is written instead.
     *
     * @param  array{name: string, instruction: string}  $field
     */
    private function fieldRuns(array $field, string $open, ?string $cached = null): string
    {
        $result = $cached ?? match ($field['name']) {
            'page', 'pages', 'sectionpages' => '1',
            'section' => $this->fieldSection,
            'author' => $this->fieldAuthor,
            'title' => $this->fieldTitle,
            default => '',
        };
        $preserve = $result !== trim($result) ? ' xml:space="preserve"' : '';

        return $open . '<w:fldChar w:fldCharType="begin"/></w:r>'
            . $open . '<w:instrText xml:space="preserve"> ' . Xml::text($field['instruction']) . ' </w:instrText></w:r>'
            . $open . '<w:fldChar w:fldCharType="separate"/></w:r>'
            . ($result !== '' ? $open . '<w:t' . $preserve . '>' . Xml::text($result) . '</w:t></w:r>' : '')
            . $open . '<w:fldChar w:fldCharType="end"/></w:r>';
    }

    /**
     * One of the document's own band slots as a finished part, or null when it
     * asks for nothing: the `{blocks}` form, or the one-line form.
     */
    private function slotXml(string $name, string $kind, mixed $spec): ?string
    {
        if (is_array($spec) && array_key_exists('blocks', $spec)) {
            // last-word#6: the blocks form. An empty list asks for nothing,
            // exactly as an empty band does.
            $blocks = is_array($spec['blocks']) ? array_values($spec['blocks']) : [];

            return $blocks !== [] ? $this->blocksBandXml($name, $kind, $blocks) : null;
        }
        $band = self::band($spec);

        return $band !== null ? $this->bandXml($kind, $band) : null;
    }

    /**
     * An empty header or footer part: a first or even page with no band, when
     * the document's own band would otherwise show there.
     */
    private static function blankBandXml(string $kind): string
    {
        $tag = $kind === 'header' ? 'w:hdr' : 'w:ftr';

        return Xml::declaration() . '<' . $tag . ' xmlns:w="' . self::NS_W . '"><w:p/></' . $tag . '>';
    }

    // ─── Template section (letterhead) ───────────────────────────────────

    /**
     * The carried template header/footer parts, output path => part, in a
     * fixed order (headers, then footers, each in reference order).
     *
     * @return array<string, array{xml: string, rels: ?string, rId: string}>
     */
    private function templateParts(): array
    {
        $section = $this->template?->section();
        $out = [];
        foreach ($this->templateKinds as $kind) {
            $out += $section?->parts($kind) ?? [];
        }

        return $out;
    }

    /**
     * Media the carried parts reference, output path => bytes, sorted by path
     * so the entry order is fixed. Media of a kind the document replaced with
     * its own band is NOT included.
     *
     * @return array<string, string>
     */
    private function templateMedia(): array
    {
        $section = $this->template?->section();
        $out = [];
        foreach ($this->templateKinds as $kind) {
            $out += $section?->media($kind) ?? [];
        }
        ksort($out, SORT_NATURAL);

        return $out;
    }

    // ─── Parts ───────────────────────────────────────────────────────────

    private function buildContentTypes(bool $hasCore): string
    {
        $xml = Xml::declaration();
        $xml .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $xml .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $xml .= '<Default Extension="xml" ContentType="application/xml"/>';
        $xml .= '<Default Extension="png" ContentType="image/png"/>';
        $xml .= '<Default Extension="jpeg" ContentType="image/jpeg"/>';
        if ($this->charts !== []) {
            $xml .= '<Default Extension="xlsx" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"/>';
        }
        // A Default per extension the template's media brings that the
        // writer's own png / jpeg do not cover -- an image with no declared
        // type is a package Word reports as unreadable content.
        $extensions = [];
        foreach (array_keys($this->templateMedia()) as $path) {
            $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
            if ($ext !== 'png' && $ext !== 'jpeg') {
                $extensions[$ext] = TemplateSection::MEDIA[$ext];
            }
        }
        ksort($extensions);
        foreach ($extensions as $ext => $type) {
            $xml .= '<Default Extension="' . $ext . '" ContentType="' . $type . '"/>';
        }
        $xml .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>';
        $xml .= '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>';
        $xml .= '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>';
        if ($this->hasSettings) {
            $xml .= '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>';
        }
        if ($this->template !== null && $this->template->hasTheme()) {
            // A part present but undeclared makes the package invalid, and Word
            // reports it as "unreadable content" without naming the part.
            $xml .= '<Override PartName="/word/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>';
        }
        foreach (array_keys($this->bands) as $name) {
            $kind = str_starts_with($name, 'header') ? 'header' : 'footer';
            $xml .= '<Override PartName="/word/' . $name . '.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.' . $kind . '+xml"/>';
        }
        foreach (array_keys($this->templateParts()) as $name) {
            $kind = str_starts_with($name, 'word/header') ? 'header' : 'footer';
            $xml .= '<Override PartName="/' . $name . '" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.' . $kind . '+xml"/>';
        }
        if ($this->footnotes !== []) {
            $xml .= '<Override PartName="/word/footnotes.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footnotes+xml"/>';
        }
        if ($this->commentsPart?->has()) {
            $xml .= '<Override PartName="/word/comments.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.comments+xml"/>';
            if ($this->commentsPart->hasExtended()) {
                $xml .= '<Override PartName="/word/commentsExtended.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.commentsExtended+xml"/>';
            }
        }
        foreach (array_keys($this->charts) as $n) {
            $xml .= '<Override PartName="/word/charts/chart' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>';
        }
        if ($hasCore) {
            $xml .= '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>';
        }
        $xml .= '</Types>';

        return $xml;
    }

    private function buildTopRels(bool $hasCore): string
    {
        $xml = Xml::declaration();
        $xml .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $xml .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>';
        if ($hasCore) {
            $xml .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>';
        }
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * docProps/core.xml carrying dc:title — the cross-language title slot —
     * and, from 0.16.0, dc:creator for `meta.author`, title first. Each only
     * when there is one, so a title-only document's part is byte-for-byte what
     * it always was. Byte-for-byte identical to the Node mirror's coreXml()
     * output so the canonical fixtures match across engines. Deterministic: no
     * dcterms created/modified timestamps.
     */
    private function buildCoreXml(?string $title, ?string $author): string
    {
        return Xml::declaration()
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
            . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . ($title !== null ? '<dc:title>' . Xml::text($title) . '</dc:title>' : '')
            . ($author !== null ? '<dc:creator>' . Xml::text($author) . '</dc:creator>' : '')
            . '</cp:coreProperties>';
    }

    private function buildDocumentRels(): string
    {
        $xml = Xml::declaration();
        $xml .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $xml .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $xml .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>';
        if ($this->template !== null && $this->template->hasTheme()) {
            $xml .= '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="theme/theme1.xml"/>';
        }
        if ($this->hasSettings) {
            $xml .= '<Relationship Id="rIdSettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>';
        }
        if ($this->footnotes !== []) {
            $xml .= '<Relationship Id="rIdFootnotes" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="footnotes.xml"/>';
        }
        if ($this->commentsPart?->has()) {
            $xml .= '<Relationship Id="rIdComments" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/comments" Target="comments.xml"/>';
            if ($this->commentsPart->hasExtended()) {
                $xml .= '<Relationship Id="rIdCommentsExtended" Type="http://schemas.microsoft.com/office/2011/relationships/commentsExtended" Target="commentsExtended.xml"/>';
            }
        }
        foreach (array_keys($this->bands) as $name) {
            $kind = str_starts_with($name, 'header') ? 'header' : 'footer';
            $xml .= '<Relationship Id="rId' . ucfirst($name) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/' . $kind . '" Target="' . $name . '.xml"/>';
        }
        foreach ($this->templateParts() as $name => $part) {
            $kind = str_starts_with($name, 'word/header') ? 'header' : 'footer';
            $xml .= '<Relationship Id="' . $part['rId'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/' . $kind . '" Target="' . substr($name, strlen('word/')) . '"/>';
        }
        $xml .= self::relationships($this->rels);
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * A part's own relationships file -- a `{blocks}` band's (last-word#6).
     *
     * @param  array<string, array{type: string, target: string}>  $rels
     */
    private function relsXml(array $rels): string
    {
        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . self::relationships($rels)
            . '</Relationships>';
    }

    /**
     * Hyperlink, chart and image relationships, in the order they were made.
     *
     * @param  array<string, array{type: string, target: string}>  $rels
     */
    private static function relationships(array $rels): string
    {
        $xml = '';
        foreach ($rels as $rId => $rel) {
            if ($rel['type'] === 'hyperlink') {
                $xml .= '<Relationship Id="' . $rId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="' . Xml::attr($rel['target']) . '" TargetMode="External"/>';
            } elseif ($rel['type'] === 'chart') {
                $xml .= '<Relationship Id="' . $rId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="' . Xml::attr($rel['target']) . '"/>';
            } else {
                $xml .= '<Relationship Id="' . $rId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . Xml::attr($rel['target']) . '"/>';
            }
        }

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    private function buildDocumentXml(array $doc): string
    {
        $section = $this->template?->section();
        $stretches = Schema::stretches($doc);

        // Table grids are laid out against the section's content width, so it
        // has to be known before any block renders. Carrying 9360 as a literal
        // — which all three engines did — silently gives a document with
        // narrowed margins a table that no longer matches its own page.
        //
        // The title lives in docProps/core.xml (dc:title) — the cross-language
        // slot shared with the Node mirror — not in a body paragraph.
        $geometry = [];
        $columns = [];
        $bodies = [];
        foreach ($stretches as $k => $stretch) {
            $geometry[$k] = self::pageGeometry($stretch['doc']['page'] ?? null, $section?->page());
            $columns[$k] = self::columnsXml($stretch['doc']['page']['columns'] ?? null, $geometry[$k]['w'] - $geometry[$k]['left'] - $geometry[$k]['right']);
            // In columns, a block is laid out against the narrowest column it may land in.
            $this->contentWidth = $columns[$k][1];
            $bodies[$k] = $this->renderBlocks(array_values($stretch['blocks']));
        }
        if ($this->tocBlocks !== []) {
            foreach ($bodies as $k => $xml) {
                $bodies[$k] = preg_replace_callback(
                    '/<lastword:toc n="(\d+)"\/>/',
                    fn (array $m): string => $this->tocXml($this->tocBlocks[(int) $m[1]]),
                    $xml,
                );
            }
        }

        // Header/footer references come FIRST in w:sectPr; the schema orders them
        // before w:pgSz, and Word drops a reference it finds after it.
        $this->bands = [];
        $this->bandRels = [];
        $this->templateKinds = [];
        $this->bandPartAt = [];
        $this->showsSectionAt = [];
        $this->blankPart = [];
        $this->nextPart = ['header' => self::LATER_PART_NUMBER, 'footer' => self::LATER_PART_NUMBER];
        $firstPageOnly = $section !== null && $section->firstPageOnly();

        // Every stretch's own parts before any w:sectPr is written: a later
        // stretch's even band turns even-and-odd on for the whole document.
        $own = [];
        $kinds = [];
        foreach ($stretches as $k => $stretch) {
            $this->contentWidth = $geometry[$k]['w'] - $geometry[$k]['left'] - $geometry[$k]['right'];
            $this->fieldSection = (string) ($k + 1);
            [$own[$k], $kinds[$k]] = $this->stretchBands($stretch, $k, $section, $firstPageOnly);
            if ($k === 0) {
                $this->templateKinds = $kinds[0];
            }
        }

        // `w:titlePg` / `w:evenAndOddHeaders`: on when the document has a first
        // (even) band of its own, or a carried template part needs it. A section
        // has its own w:titlePg; even-and-odd is the document's.
        $titlePg = [];
        $this->evenAndOdd = false;
        foreach ($stretches as $k => $stretch) {
            $carried = [];
            foreach ($kinds[$k] as $kind) {
                foreach ($section?->references($kind) ?? [] as $reference) {
                    $carried[$reference['type']] = true;
                }
            }
            $ownTypes = [];
            foreach ($own[$k] as $slots) {
                $ownTypes += $slots;
            }
            $titlePg[$k] = ($k === 0 && $section !== null && $section->titlePg() && isset($carried['first'])) || isset($ownTypes['first']);
            $this->evenAndOdd = $this->evenAndOdd || ($section !== null && $section->evenAndOdd() && isset($carried['even'])) || isset($ownTypes['even']);
        }

        $seen = [];
        $body = '';
        $last = count($stretches) - 1;
        foreach ($stretches as $k => $stretch) {
            $references = $this->sectionReferences($k, $own[$k], $kinds[$k], $titlePg[$k], $seen, $section, $firstPageOnly);
            $page = $geometry[$k];
            $orient = $page['orientation'] === 'landscape' ? ' w:orient="landscape"' : '';
            $sectPr = '<w:sectPr>'
                . $references
                // CT_SectPr: w:type follows the references (and footnotePr/endnotePr).
                . (($stretch['doc']['page']['start'] ?? null) === 'continuous' && $k > 0 ? '<w:type w:val="continuous"/>' : '')
                . '<w:pgSz w:w="' . $page['w'] . '" w:h="' . $page['h'] . '"' . $orient . '/>'
                . '<w:pgMar w:top="' . $page['top'] . '" w:right="' . $page['right'] . '"'
                . ' w:bottom="' . $page['bottom'] . '" w:left="' . $page['left'] . '"'
                . ' w:header="' . $page['header'] . '" w:footer="' . $page['footer'] . '" w:gutter="' . $page['gutter'] . '"/>'
                // CT_SectPr is a sequence: pgBorders follows pgMar (and paperSrc),
                // and titlePg comes after both.
                . self::pageBordersXml($stretch['doc'], $page)
                // ... then lnNumType, pgNumType, and w:cols, all before titlePg.
                . $columns[$k][0]
                . ($titlePg[$k] ? '<w:titlePg/>' : '')
                . '</w:sectPr>';
            if ($k < $last) {
                $body .= $bodies[$k] . '<w:p><w:pPr>' . self::SECTION_PARAGRAPH . $sectPr . '</w:pPr></w:p>';
            } else {
                // A last section with nothing in it still needs a paragraph to be a page.
                $body .= ($k > 0 && $bodies[$k] === '' ? '<w:p/>' : $bodies[$k]) . $sectPr;
            }
        }

        $pageSpec = is_array($doc['page'] ?? null) ? $doc['page'] : [];

        // The page colour is the document's first child, before the body. Word
        // and LibreOffice show it only when settings carry
        // w:displayBackgroundShape, so a settings part is written with it.
        $background = self::hex($pageSpec['background'] ?? null);
        $this->hasBackground = $background !== null;
        // Footnotes are registered as the body renders, above, so they are known here.
        $this->hasSettings = $this->hasBackground || $this->evenAndOdd || $this->footnotes !== [] || $this->tocBlocks !== [];

        return Xml::declaration()
            . '<w:document'
            . ' xmlns:w="' . self::NS_W . '"'
            . ' xmlns:r="' . self::NS_R . '"'
            . ' xmlns:wp="' . self::NS_WP . '"'
            . ' xmlns:a="' . self::NS_A . '"'
            . ' xmlns:pic="' . self::NS_PIC . '">'
            . ($background !== null ? '<w:background w:color="' . $background . '"/>' : '')
            . '<w:body>' . $body . '</w:body>'
            . '</w:document>';
    }

    /**
     * One stretch's own header and footer parts, kind => reference type => rId,
     * and the kinds it takes from the template's section.
     *
     * Rendered in that order, header before footer, so the media numbering of a
     * document with only `header` / `footer` is what it always was. An empty first
     * or even band blanks that page when the document's own default band would
     * otherwise show there, and is nothing otherwise.
     *
     * Precedence (last-word#5): a kind the document gives a band of its own is the
     * document's, ALL of it -- the template's default, first and even parts of that
     * kind are dropped. A kind it leaves unset comes from the template's section,
     * when that was asked for and has one. Under templateFirstPageOnly the
     * template's part is only ever the first page's, so it gives way to a
     * `firstHeader` of the document's own and to nothing else.
     *
     * A later stretch keeps the template's kind only while nothing has named that
     * band. Naming it, even empty, leaves the template behind for good, and that is
     * what keeps a kind's numbers wholly the template's or wholly the document's.
     *
     * @param  array{doc: array<string, mixed>, blocks: array<int, mixed>, break: ?int, origins: array<string, string>}  $stretch
     * @return array{0: array<string, array<string, string>>, 1: list<string>}
     */
    private function stretchBands(array $stretch, int $k, ?TemplateSection $section, bool $firstPageOnly): array
    {
        $pageSpec = is_array($stretch['doc']['page'] ?? null) ? $stretch['doc']['page'] : [];
        $own = [];
        $kinds = [];
        foreach (['header', 'footer'] as $kind) {
            foreach (self::SLOT_NUMBERS as $type => $n) {
                $key = $type === 'default' ? $kind : $type . ucfirst($kind);
                $name = $this->bandPart($k, $kind, $n, $type, $pageSpec[$key] ?? null, $stretch['origins'][$key] ?? $key, isset($own[$kind]['default']));
                if ($name !== null) {
                    $own[$kind][$type] = 'rId' . ucfirst($name);
                }
            }
            if ($section === null || !$section->has($kind)) {
                continue;
            }
            if ($k === 0) {
                if ($firstPageOnly ? !isset($own[$kind]['first']) : !isset($own[$kind])) {
                    $kinds[] = $kind;
                }
            } elseif (!$firstPageOnly && in_array($kind, $this->templateKinds, true) && !isset($own[$kind]) && !isset($pageSpec[$kind])) {
                $kinds[] = $kind;
            }
        }

        return [$own, $kinds];
    }

    /**
     * The part a stretch's band slot is written to, or null when it asks for
     * nothing. The first stretch's are numbered by slot, as a document of one
     * stretch has always had them. A later stretch shares a part only with a
     * stretch whose band was set in the same place and whose text is the same
     * width, because the part holds tab stops or a table grid at that width. A band
     * with a `{section}` token shares with nothing: its cached result is its number,
     * and LibreOffice shows that rather than computing the field.
     */
    private function bandPart(int $k, string $kind, int $n, string $type, mixed $spec, string $origin, bool $hasDefault): ?string
    {
        $at = $origin . '|' . $this->contentWidth . (($this->showsSectionAt[$origin] ??= self::showsSection($spec)) ? '|' . $k : '');
        if ($k > 0 && isset($this->bandPartAt[$at])) {
            return $this->bandPartAt[$at];
        }
        $name = $kind . ($k === 0 ? $n : $this->nextPart[$kind]);
        $xml = $this->slotXml($name, $kind, $spec);
        if ($xml === null) {
            if ($type === 'default' || !is_array($spec) || !$hasDefault) {
                return null;
            }
            if ($k > 0) {
                return $this->blankPart($kind);
            }
            $xml = self::blankBandXml($kind);
        }
        if ($k > 0) {
            $this->nextPart[$kind]++;
        }
        $this->bands[$name] = $xml;

        return $this->bandPartAt[$at] = $name;
    }

    /** Whether a band has a `{section}` token. A picture's own data is not text, and may be megabytes. */
    private static function showsSection(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, '{section}');
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if ($key !== 'src' && self::showsSection($item)) {
                return true;
            }
        }

        return false;
    }

    /** The part a later stretch points at when it shows no band of this kind. */
    private function blankPart(string $kind): string
    {
        if (!isset($this->blankPart[$kind])) {
            $name = $kind . $this->nextPart[$kind]++;
            $this->bands[$name] = self::blankBandXml($kind);
            $this->blankPart[$kind] = $name;
        }

        return $this->blankPart[$kind];
    }

    /**
     * One w:sectPr's header and footer references.
     *
     * With a switch on, a kind with no part for those pages shows its default
     * there: the document's own band is on every page unless it says otherwise. A
     * template's own kind keeps its own references, in its own order, byte for byte
     * -- and is filled only when the switch is not the template's (then the template
     * never meant page one to be blank).
     *
     * In a later section Word inherits any reference it leaves out from the section
     * before, so a band that stretch does not show has to be blanked out loud.
     *
     * @param  array<string, array<string, string>>  $own
     * @param  list<string>  $kinds
     * @param  array<string, array<string, true>>  $seen  references of the sections before
     */
    private function sectionReferences(int $k, array $own, array $kinds, bool $titlePg, array &$seen, ?TemplateSection $section, bool $firstPageOnly): string
    {
        $active = ['default' => true, 'first' => $titlePg, 'even' => $this->evenAndOdd];
        $blank = function (string $kind, array $has) use ($k, $active, &$seen): array {
            $out = [];
            foreach ($active as $type => $on) {
                if ($k > 0 && $on && !isset($has[$type]) && isset($seen[$kind][$type])) {
                    $out[$type] = 'rId' . ucfirst($this->blankPart($kind));
                }
            }

            return $out;
        };

        $references = '';
        foreach (['header', 'footer'] as $kind) {
            if (in_array($kind, $kinds, true) && !$firstPageOnly) {
                $types = [];
                foreach ($section?->references($kind) ?? [] as $reference) {
                    if ($k > 0 && $reference['type'] === 'first') {
                        continue; // never inherited, a template's included
                    }
                    $references .= '<w:' . $kind . 'Reference w:type="' . $reference['type'] . '" r:id="' . $reference['rId'] . '"/>';
                    $types[$reference['type']] = $reference['rId'];
                }
                foreach (['first' => [$titlePg, $k === 0 && $section?->titlePg()], 'even' => [$this->evenAndOdd, $section?->evenAndOdd()]] as $type => [$on, $theirs]) {
                    if ($on && !$theirs && !isset($types[$type]) && isset($types['default'])) {
                        $references .= '<w:' . $kind . 'Reference w:type="' . $type . '" r:id="' . $types['default'] . '"/>';
                        $types[$type] = $types['default'];
                    }
                }
                foreach ($blank($kind, $types) as $type => $rId) {
                    $references .= '<w:' . $kind . 'Reference w:type="' . $type . '" r:id="' . $rId . '"/>';
                    $types[$type] = $rId;
                }
                $seen[$kind] = array_fill_keys(array_keys($types), true) + ($seen[$kind] ?? []);

                continue;
            }
            $slots = $own[$kind] ?? [];
            if (in_array($kind, $kinds, true)) {
                foreach ($section?->references($kind) ?? [] as $reference) {
                    $slots[$reference['type']] ??= $reference['rId'];
                }
            }
            if ($titlePg && !isset($slots['first']) && isset($slots['default'])) {
                $slots['first'] = $slots['default'];
            }
            if ($this->evenAndOdd && !isset($slots['even']) && isset($slots['default'])) {
                $slots['even'] = $slots['default'];
            }
            $slots += $blank($kind, $slots);
            foreach (array_keys(self::SLOT_NUMBERS) as $type) {
                if (isset($slots[$type])) {
                    $references .= '<w:' . $kind . 'Reference w:type="' . $type . '" r:id="' . $slots[$type] . '"/>';
                }
            }
            $seen[$kind] = array_fill_keys(array_keys($slots), true) + ($seen[$kind] ?? []);
        }

        return $references;
    }

    /**
     * `page.border` as `w:pgBorders`, with fine-print's meaning: a frame
     * `inset` points from the page edge to its outside, `width` points across
     * (a double is two rules of a third each with a third between, which is
     * exactly Word's double at w:sz = width / 3).
     *
     * Word measures a page border either from the page edge or from the text,
     * and either way `w:space` is 0 to 31 points. An inset up to 31 is
     * measured from the page; a deeper one from the text, as the margin less
     * the inset and width, per edge. A frame Word cannot place exactly (a rule
     * over 12pt, or a gap to the text over 31pt) is drawn at Word's nearest.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{w: int, h: int, top: int, right: int, bottom: int, left: int, orientation: string}  $page
     */
    private static function pageBordersXml(array $doc, array $page): string
    {
        $frame = Schema::pageFrame($doc);
        if ($frame === null) {
            return '';
        }
        $rule = $frame['style'] === 'double' ? $frame['width'] / 3 : $frame['width'];
        $sz = max(2, min(96, (int) round($rule * 8)));
        $color = strtoupper(substr($frame['color'], 1));
        $fromPage = $frame['inset'] <= self::PAGE_BORDER_MAX_SPACE;

        $edges = '';
        foreach (['top', 'left', 'bottom', 'right'] as $edge) {
            $space = $fromPage
                ? $frame['inset']
                : $page[$edge] / 20 - $frame['inset'] - $frame['width'];
            $space = max(0, min(self::PAGE_BORDER_MAX_SPACE, (int) round($space)));
            $edges .= '<w:' . $edge . ' w:val="' . $frame['style'] . '" w:sz="' . $sz . '" w:space="' . $space . '" w:color="' . $color . '"/>';
        }

        return '<w:pgBorders w:offsetFrom="' . ($fromPage ? 'page' : 'text') . '">' . $edges . '</w:pgBorders>';
    }

    /** The settings part, written only when something needs it (a page colour, even/odd headers, footnotes). */
    private function buildSettings(): string
    {
        // CT_Settings is a sequence: displayBackgroundShape precedes
        // evenAndOddHeaders, then updateFields, then footnotePr. The footnotePr
        // names the two separator footnotes, as Word itself writes it.
        // updateFields asks Word to update the fields when the file opens: what
        // fills in a toc's page numbers.
        return Xml::declaration()
            . '<w:settings xmlns:w="' . self::NS_W . '">'
            . ($this->hasBackground ? '<w:displayBackgroundShape/>' : '')
            . ($this->evenAndOdd ? '<w:evenAndOddHeaders/>' : '')
            . ($this->tocBlocks !== [] ? '<w:updateFields w:val="true"/>' : '')
            . ($this->footnotes !== [] ? '<w:footnotePr><w:footnote w:id="-1"/><w:footnote w:id="0"/></w:footnotePr>' : '')
            . '</w:settings>';
    }

    // ─── Footnotes ───────────────────────────────────────────────────────

    /** The mark that opens a footnote's own text: Word's FootnoteReference-styled w:footnoteRef. */
    private const FOOTNOTE_MARK = '<w:r><w:rPr><w:rStyle w:val="FootnoteReference"/></w:rPr><w:footnoteRef/></w:r>';

    /**
     * A footnote run: its blocks rendered into the next footnote, and the
     * reference run that marks it in the text. Nothing in a header or footer,
     * nothing inside another footnote, and nothing for a footnote with no
     * blocks to render (validation refuses all three).
     *
     * The blocks render with the footnote part's OWN relationships swapped in,
     * as a `{blocks}` band's do, so a link or image in a footnote registers in
     * `word/_rels/footnotes.xml.rels`. Media share the document's counter, so
     * names and drawing ids stay unique across the package.
     *
     * @param  array<string, mixed>  $run
     */
    private function renderFootnoteRun(array $run): string
    {
        $blocks = is_array($run['footnote']) && is_array($run['footnote']['blocks'] ?? null)
            ? array_values($run['footnote']['blocks'])
            : [];
        if ($this->inBand || $this->inFootnote || $blocks === []) {
            return '';
        }

        [$rels, $counter, $linkIds] = [$this->rels, $this->relCounter, $this->linkIds];
        [$this->rels, $this->relCounter, $this->linkIds] = [$this->footnoteRels, $this->footnoteRelCounter, $this->footnoteLinkIds];
        $this->inFootnote = true;
        try {
            $content = $this->renderBlocks($blocks, 'FootnoteText');
        } finally {
            [$this->footnoteRels, $this->footnoteRelCounter, $this->footnoteLinkIds] = [$this->rels, $this->relCounter, $this->linkIds];
            [$this->rels, $this->relCounter, $this->linkIds] = [$rels, $counter, $linkIds];
            $this->inFootnote = false;
        }
        if ($content === '') {
            return '';
        }

        // The mark opens the first paragraph, after its properties, followed by
        // the space Word puts between the number and the text. A footnote that
        // opens with a table or a quote gets a paragraph of its own for the
        // mark, and one that ends with a table a closing paragraph: a footnote
        // is a block container, and must end in a paragraph as a cell must.
        $mark = self::FOOTNOTE_MARK . '<w:r><w:t xml:space="preserve"> </w:t></w:r>';
        if (str_starts_with($content, '<w:p>')) {
            $at = strlen('<w:p>');
            if (substr($content, $at, strlen('<w:pPr>')) === '<w:pPr>') {
                // A formatting change holds the old properties in a w:pPr of its own: skip it.
                $close = (int) strpos($content, '</w:pPr>');
                if (substr($content, $close + strlen('</w:pPr>'), strlen('</w:pPrChange>')) === '</w:pPrChange>') {
                    $close = (int) strpos($content, '</w:pPr>', $close + 1);
                }
                $at = $close + strlen('</w:pPr>');
            }
            $content = substr($content, 0, $at) . $mark . substr($content, $at);
        } else {
            $content = '<w:p><w:pPr><w:pStyle w:val="FootnoteText"/></w:pPr>' . self::FOOTNOTE_MARK . '</w:p>' . $content;
        }
        if (!str_ends_with($content, '</w:p>')) {
            $content .= '<w:p><w:pPr><w:pStyle w:val="FootnoteText"/></w:pPr></w:p>';
        }

        $id = count($this->footnotes) + 1;
        $this->footnotes[$id] = $content;

        return '<w:r><w:rPr><w:rStyle w:val="FootnoteReference"/></w:rPr><w:footnoteReference w:id="' . $id . '"/></w:r>';
    }

    /**
     * word/footnotes.xml: the separator (-1) and continuation separator (0)
     * Word requires before any footnote of the document's own -- without them
     * Word reports the file as damaged -- then the document's, from 1.
     */
    private function buildFootnotes(): string
    {
        $separator = static fn (string $type, int $id, string $tag): string => '<w:footnote w:type="' . $type . '" w:id="' . $id . '">'
            . '<w:p><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:' . $tag . '/></w:r></w:p>'
            . '</w:footnote>';

        $xml = Xml::declaration()
            . '<w:footnotes'
            . ' xmlns:w="' . self::NS_W . '"'
            . ' xmlns:r="' . self::NS_R . '"'
            . ' xmlns:wp="' . self::NS_WP . '"'
            . ' xmlns:a="' . self::NS_A . '"'
            . ' xmlns:pic="' . self::NS_PIC . '">'
            . $separator('separator', -1, 'separator')
            . $separator('continuationSeparator', 0, 'continuationSeparator');
        foreach ($this->footnotes as $id => $content) {
            $xml .= '<w:footnote w:id="' . $id . '">' . $content . '</w:footnote>';
        }

        return $xml . '</w:footnotes>';
    }

    // ─── Blocks ──────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  string|null  $paragraphStyle  Style override for plain paragraphs
     *                                       (used by quote rendering).
     */
    private function renderBlocks(array $blocks, ?string $paragraphStyle = null): string
    {
        $xml = '';
        $prevWasTable = false;
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            if ($this->inBand && in_array($type, Schema::BAND_REFUSED_TYPES, true)) {
                continue; // validation refuses these in a band; unvalidated, they are nothing
            }
            if ($this->inFootnote && in_array($type, Schema::FOOTNOTE_REFUSED_TYPES, true)) {
                continue; // likewise in a footnote
            }
            // OOXML merges adjacent tables — pad with an empty paragraph
            // (both readers recognise and drop content-free paragraphs).
            if ($type === 'table' && $prevWasTable) {
                $xml .= '<w:p/>';
            }
            $xml .= match ($type) {
                'heading' => $this->renderHeading($block),
                'paragraph' => $this->renderParagraph($block, $paragraphStyle),
                'list' => $this->renderList($block),
                'table' => $this->renderTable($block),
                'code' => $this->renderCode($block),
                'quote' => $this->renderQuote($block),
                'image' => $this->renderImage($block),
                'chart' => $this->renderChart($block),
                'shape' => $this->renderShape($block),
                'pageBreak' => '<w:p><w:r><w:br w:type="page"/></w:r></w:p>',
                'columnBreak' => '<w:p><w:r><w:br w:type="column"/></w:r></w:p>',
                'hr' => '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="auto"/></w:pBdr></w:pPr></w:p>',
                // Raw markup no escaped text can contain, replaced once the body is done.
                'toc' => '<lastword:toc n="' . array_push($this->tocBlocks, self::tocLevelsOf($block)) - 1 . '"/>',
                default => '',
            };
            $prevWasTable = $type === 'table';
        }

        return $xml;
    }

    /** @param  array<string, mixed>  $block */
    private function renderHeading(array $block): string
    {
        $level = max(1, min(6, (int) ($block['level'] ?? 1)));
        $block = $this->styledOver($block, 'heading' . $level);

        // A heading is a paragraph and takes the same properties. Without
        // that, a section label that needed spacing or alignment had to be a
        // bold paragraph impersonating a heading — and so appeared in no
        // navigation pane and no table of contents.
        $runs = $this->renderRuns($block['runs'] ?? []);
        $text = trim(self::plainRunText($block['runs'] ?? []));
        if ($level <= $this->tocLevels && $text !== '' && !$this->inBand && !$this->inFootnote && !$this->inTextBox) {
            $name = '_Toc' . (count($this->tocHeadings) + 1);
            $this->tocHeadings[] = ['level' => $level, 'text' => $text, 'name' => $name];
            $id = ++$this->bookmarkId;
            $runs = '<w:bookmarkStart w:id="' . $id . '" w:name="' . $name . '"/>' . $runs . '<w:bookmarkEnd w:id="' . $id . '"/>';
        }

        return '<w:p>' . $this->revisedPPr($block, 'Heading' . $level) . $runs . '</w:p>';
    }

    /** A toc block's levels: its own when valid, else the default. */
    private static function tocLevelsOf(array $block): int
    {
        $levels = $block['levels'] ?? null;

        return is_int($levels) && $levels >= 1 && $levels <= Schema::MAX_HEADING_LEVEL ? $levels : Schema::TOC_LEVELS_DEFAULT;
    }

    /**
     * Runs as plain text: what a toc entry shows for a heading. A footnote mark is nothing.
     *
     * @param  mixed  $runs
     */
    private static function plainRunText(mixed $runs): string
    {
        $text = '';
        foreach (is_array($runs) ? $runs : [] as $run) {
            // A deleted or moved-away run is not in the heading Word lists.
            $gone = is_array($run['revision'] ?? null) && (isset($run['revision']['delete']) || isset($run['revision']['moveFrom']));
            if (is_array($run) && !$gone && !array_key_exists('footnote', $run) && is_string($run['text'] ?? null)) {
                $text .= $run['text'];
            }
        }

        return str_replace(["\r\n", "\n", "\t"], ' ', $text);
    }

    /**
     * A table of contents: one `TOC \o "1-n" \h \z \u` field, its instruction
     * built from the validated level alone -- nothing from the document reaches
     * it. Its cached result is one paragraph per listed heading, each a link to
     * the heading's `_Toc` bookmark and indented by level; there are no page
     * numbers, because the writer does not paginate. `w:dirty` and the settings'
     * `w:updateFields` have Word rebuild it, numbers and its own TOC styles
     * included, when the file opens.
     */
    private function tocXml(int $levels): string
    {
        $begin = '<w:r><w:fldChar w:fldCharType="begin" w:dirty="true"/></w:r>'
            . '<w:r><w:instrText xml:space="preserve"> TOC \\o "1-' . $levels . '" \\h \\z \\u </w:instrText></w:r>'
            . '<w:r><w:fldChar w:fldCharType="separate"/></w:r>';
        $end = '<w:r><w:fldChar w:fldCharType="end"/></w:r>';

        $entries = array_values(array_filter($this->tocHeadings, static fn (array $h): bool => $h['level'] <= $levels));
        if ($entries === []) {
            return '<w:p>' . $begin . $end . '</w:p>';
        }
        $xml = '';
        $last = count($entries) - 1;
        foreach ($entries as $i => $entry) {
            $indent = ($entry['level'] - 1) * 240;
            $xml .= '<w:p><w:pPr><w:spacing w:after="60"/>' . ($indent > 0 ? '<w:ind w:left="' . $indent . '"/>' : '') . '</w:pPr>'
                . ($i === 0 ? $begin : '')
                . '<w:hyperlink w:anchor="' . $entry['name'] . '" w:history="1"><w:r><w:t xml:space="preserve">' . Xml::text($entry['text']) . '</w:t></w:r></w:hyperlink>'
                . ($i === $last ? $end : '')
                . '</w:p>';
        }

        return $xml;
    }

    /** @param  array<string, mixed>  $block */
    private function renderParagraph(array $block, ?string $styleOverride = null): string
    {
        $block = $this->styledOver($block, match ($styleOverride) {
            'Quote' => 'quote', 'FootnoteText' => 'footnote', default => 'paragraph',
        });

        return '<w:p>' . $this->revisedPPr($block, $styleOverride)
            . $this->renderRuns($block['runs'] ?? [])
            . '</w:p>';
    }

    /** @param  array<string, mixed>  $block */
    private function renderList(array $block): string
    {
        $ordered = (bool) ($block['ordered'] ?? false);
        // Bullets share numbering instance 1; every ordered list gets a fresh
        // instance so its numbering restarts at 1.
        $numId = $ordered ? 2 + $this->orderedListCount++ : 1;

        return $this->renderListItems($block['items'] ?? [], $numId, 0);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function renderListItems(array $items, int $numId, int $ilvl): string
    {
        $xml = '';
        $lvl = min($ilvl, 5);
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item = $this->styledOver($item, 'list');
            $xml .= '<w:p><w:pPr>'
                . self::pPrInner($item, 'ListParagraph', '<w:numPr><w:ilvl w:val="' . $lvl . '"/><w:numId w:val="' . $numId . '"/></w:numPr>')
                . $this->markRevisionXml($item)
                . '</w:pPr>'
                . $this->renderRuns($item['runs'] ?? [])
                . '</w:p>';
            if (!empty($item['children']) && is_array($item['children'])) {
                $xml .= $this->renderListItems($item['children'], $numId, $ilvl + 1);
            }
        }

        return $xml;
    }

    /**
     * Lay a table's authored rows onto a grid, resolving both merge
     * directions.
     *
     * The author writes cells HTML-style: a `rowSpan` cell appears ONCE, and
     * the rows it covers list only their own remaining cells. OOXML has no
     * such shorthand — every row must carry a cell for every grid column, and
     * a row that is short is a malformed table Word repairs by shifting
     * everything left. So the covered rows get a synthesised `w:vMerge`
     * continuation here.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<list<array<string, mixed>>>, 1: int}
     *         The laid-out rows, and the column count they need.
     */
    private static function layoutRows(array $rows): array
    {
        /** @var array<int, array{rows: int, span: int, shading: mixed}> $pending */
        $pending = [];
        $out = [];
        $colCount = 1;

        foreach ($rows as $row) {
            $authored = array_values(array_filter($row['cells'] ?? [], 'is_array'));
            $line = [];
            $col = 0;
            $next = 0;

            while (true) {
                if (isset($pending[$col]) && $pending[$col]['rows'] > 0) {
                    // A continuation carries the origin's shading and nothing
                    // else: without the fill the merged block renders striped,
                    // and with the origin's borders it would draw a rule
                    // straight through its own middle.
                    $line[] = [
                        'cell' => ['blocks' => []],
                        'span' => $pending[$col]['span'],
                        'vMerge' => 'continue',
                        'shading' => $pending[$col]['shading'],
                    ];
                    $pending[$col]['rows']--;
                    $col += $pending[$col]['span'];

                    continue;
                }

                if ($next < count($authored)) {
                    $cell = $authored[$next++];
                    $span = max(1, min(Schema::MAX_COL_SPAN, (int) ($cell['colSpan'] ?? 1)));
                    $rowSpan = max(1, (int) ($cell['rowSpan'] ?? 1));
                    $line[] = [
                        'cell' => $cell,
                        'span' => $span,
                        'vMerge' => $rowSpan > 1 ? 'restart' : null,
                        'shading' => $cell['shading'] ?? null,
                    ];
                    if ($rowSpan > 1) {
                        $pending[$col] = [
                            'rows' => $rowSpan - 1,
                            'span' => $span,
                            'shading' => $cell['shading'] ?? null,
                        ];
                    }
                    $col += $span;

                    continue;
                }

                // Nothing authored left — but a merge started further right
                // still owes this row a continuation.
                $ahead = null;
                foreach ($pending as $at => $p) {
                    if ($at > $col && $p['rows'] > 0 && ($ahead === null || $at < $ahead)) {
                        $ahead = $at;
                    }
                }
                if ($ahead === null) {
                    break;
                }
                $col = $ahead;
            }

            $colCount = max($colCount, $col);
            $out[] = $line;
        }

        return [$out, $colCount];
    }

    /** @param  array<string, mixed>  $block */
    private function renderTable(array $block): string
    {
        $rows = array_values(array_filter($block['rows'] ?? [], 'is_array'));
        if ($rows === []) {
            return '';
        }

        [$laid, $colCount] = self::layoutRows($rows);

        // A table narrower than the text column narrows its grid too: emitting
        // w:tblW pct while leaving the grid at full width hands Word two
        // contradictory answers.
        $tableWidth = $this->contentWidth;
        $tblW = '<w:tblW w:w="0" w:type="auto"/>';
        if (is_numeric($block['width'] ?? null) && (float) $block['width'] > 0) {
            $pct = min(100.0, (float) $block['width']);
            $tableWidth = (int) round($this->contentWidth * ($pct / 100));
            $tblW = '<w:tblW w:w="' . (int) round($pct * 50) . '" w:type="pct"/>';
        }

        $weights = null;
        if (is_array($block['widths'] ?? null) && count($block['widths']) === $colCount) {
            $weights = array_map(static fn ($w) => is_numeric($w) ? (float) $w : 0.0, array_values($block['widths']));
        }
        $grid = self::splitColumns($tableWidth, $colCount, $weights);

        $tblPr = $tblW;
        $align = $block['align'] ?? null;
        if (is_string($align) && in_array($align, ['center', 'right'], true)) {
            $tblPr .= '<w:jc w:val="' . $align . '"/>';
        }
        $borders = is_array($block['borders'] ?? null) ? $block['borders'] : null;
        $tblPr .= self::bordersXml(
            'tblBorders',
            $borders ?? array_fill_keys(['top', 'left', 'bottom', 'right', 'insideH', 'insideV'], self::DEFAULT_BORDER),
            ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'],
        );
        if ($weights !== null) {
            // Without w:tblLayout fixed, Word re-fits columns to their content
            // and the requested proportions are advisory.
            $tblPr .= '<w:tblLayout w:type="fixed"/>';
        }
        $padding = is_array($block['cellPadding'] ?? null) ? $block['cellPadding'] : self::DEFAULT_CELL_MARGINS_PT;
        $tblPr .= self::marginsXml('tblCellMar', $padding);

        $xml = '<w:tbl><w:tblPr>' . $tblPr . '</w:tblPr><w:tblGrid>';
        foreach ($grid as $w) {
            $xml .= '<w:gridCol w:w="' . $w . '"/>';
        }
        $xml .= '</w:tblGrid>';

        foreach ($laid as $r => $line) {
            $isHeader = (bool) ($rows[$r]['header'] ?? false);
            $xml .= '<w:tr>';
            if ($isHeader) {
                $xml .= '<w:trPr><w:tblHeader/></w:trPr>';
            }
            $col = 0;
            foreach ($line as $slot) {
                $span = $slot['span'];
                $width = 0;
                for ($i = $col; $i < min($col + $span, count($grid)); $i++) {
                    $width += $grid[$i];
                }
                $col += $span;
                $xml .= '<w:tc>' . $this->tcPrXml($slot, $span, $width, $isHeader) . '</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml . '</w:tbl>';
    }

    /**
     * Cell properties, in CT_TcPr order:
     * tcW, gridSpan, vMerge, tcBorders, shd, tcMar, vAlign — followed by the
     * cell's content, which every cell must end with a w:p of.
     *
     * @param  array<string, mixed>  $slot
     */
    private function tcPrXml(array $slot, int $span, int $width, bool $isHeader): string
    {
        /** @var array<string, mixed> $cell */
        $cell = $slot['cell'];
        $continuation = $slot['vMerge'] === 'continue';

        $tcPr = '<w:tcW w:w="' . $width . '" w:type="dxa"/>';
        if ($span > 1) {
            $tcPr .= '<w:gridSpan w:val="' . $span . '"/>';
        }
        if ($slot['vMerge'] === 'restart') {
            $tcPr .= '<w:vMerge w:val="restart"/>';
        } elseif ($continuation) {
            $tcPr .= '<w:vMerge/>';
        }

        if (!$continuation && is_array($cell['borders'] ?? null)) {
            $tcPr .= self::bordersXml('tcBorders', $cell['borders'], ['top', 'left', 'bottom', 'right']);
        }

        $shading = $slot['shading'] ?? null;
        if ($shading === null && $isHeader && !$continuation) {
            $shading = '#' . self::HEADER_FILL;
        }
        $tcPr .= self::shadingXml($shading);

        if (!$continuation && is_array($cell['padding'] ?? null)) {
            $tcPr .= self::marginsXml('tcMar', $cell['padding']);
        }
        if (!$continuation && is_string($cell['valign'] ?? null)
            && in_array($cell['valign'], ['top', 'center', 'bottom'], true)) {
            $tcPr .= '<w:vAlign w:val="' . $cell['valign'] . '"/>';
        }

        return '<w:tcPr>' . $tcPr . '</w:tcPr>'
            . $this->renderCellBlocks($cell['blocks'] ?? [], $isHeader && !$continuation);
    }

    /**
     * Render cell content; every cell must end with a w:p per OOXML.
     * Header cells force bold on their runs, except one that says `bold: false`.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private function renderCellBlocks(array $blocks, bool $forceBold): string
    {
        if ($forceBold) {
            $blocks = array_map(function ($block) {
                if (is_array($block) && in_array($block['type'] ?? null, ['paragraph', 'heading'], true)) {
                    $block['runs'] = array_map(
                        fn ($run) => is_array($run) && ($run['bold'] ?? null) !== false ? array_merge($run, ['bold' => true]) : $run,
                        $block['runs'] ?? [],
                    );
                }

                return $block;
            }, $blocks);
        }

        $xml = $this->renderBlocks($blocks);
        if ($xml === '' || !str_ends_with($xml, '</w:p>')) {
            $xml .= '<w:p/>';
        }

        return $xml;
    }

    /** @param  array<string, mixed>  $block */
    private function renderCode(array $block): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", (string) ($block['text'] ?? '')));
        $language = $block['language'] ?? null;

        // The model's `language` has no native WordprocessingML slot; carry it
        // in the w:sdt content control's tag — the canonical cross-language
        // slot (survives Word edits; same shape as the Node mirror). The
        // pre-0.2.0 `LastWordCode_{lang}` bookmark is still read for
        // back-compat but no longer written.
        $tag = is_string($language) && $language !== ''
            ? self::SDT_TAG_CODE . ':' . $language
            : self::SDT_TAG_CODE;

        // Onto a template with a code style of its own, `styles` are said here.
        $asked = $this->overTemplate('codeBlock');
        $rPr = isset($asked['size']) ? '<w:rPr>' . self::rPrInner(['size' => $asked['size']]) . '</w:rPr>' : '';
        $pPr = self::pPrInner($asked, 'CodeBlock') . (($asked['spaceBefore'] ?? 0) > 0 || ($asked['spaceAfter'] ?? 0) > 0 ? '<w:contextualSpacing/>' : '');

        $body = '';
        foreach ($lines as $line) {
            $run = $line === '' ? '' : '<w:r>' . $rPr . '<w:t xml:space="preserve">' . Xml::text($line) . '</w:t></w:r>';
            $body .= '<w:p><w:pPr>' . $pPr . '</w:pPr>' . $run . '</w:p>';
        }

        return '<w:sdt><w:sdtPr><w:alias w:val="Code"/><w:tag w:val="' . Xml::attr($tag) . '"/></w:sdtPr>'
            . '<w:sdtContent>' . $body . '</w:sdtContent></w:sdt>';
    }

    /** @param  array<string, mixed>  $block */
    private function renderQuote(array $block): string
    {
        $body = $this->renderBlocks($block['blocks'] ?? [], 'Quote');

        return '<w:sdt><w:sdtPr><w:alias w:val="Quote"/><w:tag w:val="' . self::SDT_TAG_QUOTE . '"/></w:sdtPr>'
            . '<w:sdtContent>' . ($body === '' ? '<w:p/>' : $body) . '</w:sdtContent></w:sdt>';
    }

    /** @param  array<string, mixed>  $block */
    private function renderImage(array $block): string
    {
        $n = $this->imageCounter + 1;
        $mediaPath = $this->mediaPath((string) ($block['src'] ?? ''), $n);
        if ($mediaPath === null) {
            // Unusable src — degrade to the alt text so nothing is lost silently.
            $alt = (string) ($block['alt'] ?? 'image');

            return '<w:p><w:r><w:t xml:space="preserve">' . Xml::text("[image: {$alt}]") . '</w:t></w:r></w:p>';
        }
        $this->imageCounter = $n;
        $bytes = $this->mediaFiles[$mediaPath];

        $rId = 'rId' . ++$this->relCounter;
        $this->rels[$rId] = ['type' => 'image', 'target' => substr($mediaPath, strlen('word/'))];

        [$cx, $cy] = $this->computeExtents($block, $bytes);

        $alt = (string) ($block['alt'] ?? '');
        $descr = $alt !== '' ? ' descr="' . Xml::attr($alt) . '"' : '';
        $name = "Picture {$n}";

        return '<w:p><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:docPr id="' . ($this->drawingIdOffset + $n) . '" name="' . $name . '"' . $descr . '/>'
            . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            . '<a:graphic><a:graphicData uri="' . self::NS_PIC . '">'
            . '<pic:pic>'
            . '<pic:nvPicPr><pic:cNvPr id="' . $n . '" name="' . $name . '"' . $descr . '/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $rId . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic>'
            . '</a:graphicData></a:graphic>'
            . '</wp:inline>'
            . '</w:drawing></w:r></w:p>';
    }

    /**
     * A shape or text box, in its own paragraph: inline, or floating from that
     * paragraph when it has an anchor. A text box's blocks are laid out against
     * the box's inner width. Validation keeps a shape out of a header, a footer,
     * a footnote and another text box; unvalidated, one there is written as its
     * text, which is never dropped.
     *
     * @param  array<string, mixed>  $block
     */
    private function renderShape(array $block): string
    {
        if ($this->inBand || $this->inFootnote || $this->inTextBox) {
            return $this->renderBlocks(Shapes::flatten($block));
        }
        $n = ++$this->shapeCounter;
        $content = null;
        if (is_array($block['blocks'] ?? null) && array_is_list($block['blocks'])) {
            [$width, $this->contentWidth] = [$this->contentWidth, ShapeXml::innerTwips($block)];
            $this->inTextBox = true;
            try {
                $content = $this->renderBlocks($block['blocks']);
            } finally {
                $this->inTextBox = false;
                $this->contentWidth = $width;
            }
            // CT_TxbxContent needs a block, and Word wants a paragraph last, as in a cell.
            if ($content === '' || !str_ends_with($content, '</w:p>')) {
                $content .= '<w:p/>';
            }
        }

        return '<w:p><w:r>' . ShapeXml::drawing($block, $content, $this->drawingIdOffset + self::SHAPE_DOCPR_BASE + $n, $n) . '</w:r></w:p>';
    }

    /**
     * A native chart, inline, in its own paragraph. An option nothing can be
     * drawn from (validation stops those before here) degrades to its title as
     * text rather than vanishing, as an unusable image does.
     *
     * @param  array<string, mixed>  $block
     */
    private function renderChart(array $block): string
    {
        $spec = Chart::spec($block['option'] ?? null);
        if ($spec === null) {
            $label = Chart::title(is_array($block['option'] ?? null) ? ($block['option']['title'] ?? null) : null);

            return '<w:p><w:r><w:t xml:space="preserve">' . Xml::text('[chart' . ($label !== '' ? ": {$label}" : '') . ']') . '</w:t></w:r></w:p>';
        }
        $numberFormat = is_string($block['numberFormat'] ?? null) && $block['numberFormat'] !== '' ? $block['numberFormat'] : null;

        $n = count($this->charts) + 1;
        $this->charts[$n] = [
            'xml' => ChartPart::chartXml($spec, $numberFormat),
            'rels' => ChartPart::relsXml($n),
            'workbook' => ChartPart::workbookParts($spec, $numberFormat),
        ];
        $rId = 'rId' . ++$this->relCounter;
        $this->rels[$rId] = ['type' => 'chart', 'target' => "charts/chart{$n}.xml"];

        [$cx, $cy] = $this->chartExtents($block);
        $alt = is_string($block['alt'] ?? null) ? $block['alt'] : '';
        $descr = $alt !== '' ? ' descr="' . Xml::attr($alt) . '"' : '';

        return '<w:p><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:docPr id="' . ($this->drawingIdOffset + self::CHART_DOCPR_BASE + $n) . '" name="Chart ' . $n . '"' . $descr . '/>'
            . '<wp:cNvGraphicFramePr/>'
            . '<a:graphic><a:graphicData uri="' . self::NS_C . '">'
            . '<c:chart xmlns:c="' . self::NS_C . '" r:id="' . $rId . '"/>'
            . '</a:graphicData></a:graphic>'
            . '</wp:inline>'
            . '</w:drawing></w:r></w:p>';
    }

    /**
     * A chart's extents in EMU. Width: widthPx, else `width` percent of the text
     * column, else the whole column -- never wider than the column. Height:
     * heightPx (scaled with the width when the width was capped), else
     * {@see Chart::DEFAULT_ASPECT} of the width.
     *
     * The reader reverses this, and omits the size when it is exactly the
     * default, so a chart written without one reads back without one.
     *
     * @param  array<string, mixed>  $block
     * @return array{0: int, 1: int}
     */
    private function chartExtents(array $block): array
    {
        $column = $this->contentWidth * self::EMU_PER_TWIP;
        $widthPx = is_int($block['widthPx'] ?? null) || is_float($block['widthPx'] ?? null) ? (float) $block['widthPx'] : null;
        $heightPx = is_int($block['heightPx'] ?? null) || is_float($block['heightPx'] ?? null) ? (float) $block['heightPx'] : null;
        $percent = is_int($block['width'] ?? null) || is_float($block['width'] ?? null) ? (float) $block['width'] : null;

        $cx = $column;
        if ($widthPx !== null && $widthPx > 0) {
            $cx = (int) round($widthPx * self::EMU_PER_PX);
        } elseif ($percent !== null && $percent > 0) {
            $cx = (int) round($column * min(100.0, $percent) / 100);
        }
        $cy = $heightPx !== null && $heightPx > 0 ? (int) round($heightPx * self::EMU_PER_PX) : null;

        if ($cx > $column) {
            if ($cy !== null) {
                $cy = (int) round($cy * $column / $cx);
            }
            $cx = $column;
        }
        $cx = max(1, $cx);

        return [$cx, max(1, $cy ?? (int) round($cx * Chart::DEFAULT_ASPECT))];
    }

    /**
     * The media file of an image, or null for an unusable data URL. An image shown
     * again, by the same data URL or by one of the same bytes, is the file it already
     * is; a new one is named for the picture it first appears in.
     */
    private function mediaPath(string $src, int $picture): ?string
    {
        if (array_key_exists($src, $this->imageFiles)) {
            return $this->imageFiles[$src];
        }
        $this->imageFiles[$src] = null;
        if (preg_match('#^data:image/(png|jpe?g);base64,#', $src, $m) !== 1) {
            return null;
        }
        $bytes = base64_decode(substr($src, strlen($m[0])), true);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $ext = $m[1] === 'png' ? 'png' : 'jpeg';
        $path = $this->mediaPaths[$ext . hash('sha256', $bytes)] ??= "word/media/image{$picture}.{$ext}";
        $this->mediaFiles[$path] ??= $bytes;

        return $this->imageFiles[$src] = $path;
    }

    /**
     * Compute the drawing extents in EMU: explicit widthPx/heightPx wins,
     * one-sided values keep the sniffed aspect, otherwise intrinsic pixel
     * dimensions sniffed from the bytes. Width capped at 6.5in.
     *
     * @param  array<string, mixed>  $block
     * @return array{0: int, 1: int}
     */
    private function computeExtents(array $block, string $bytes): array
    {
        $w = isset($block['widthPx']) && is_numeric($block['widthPx']) ? (float) $block['widthPx'] : null;
        $h = isset($block['heightPx']) && is_numeric($block['heightPx']) ? (float) $block['heightPx'] : null;

        $sniffed = ImageSize::sniff($bytes);
        $aspect = $sniffed !== null && $sniffed['width'] > 0
            ? $sniffed['height'] / $sniffed['width']
            : (2 / 3);

        if ($w === null && $h === null) {
            $w = (float) ($sniffed['width'] ?? 300);
            $h = (float) ($sniffed['height'] ?? 200);
        } elseif ($w === null) {
            $w = $aspect > 0 ? $h / $aspect : $h;
        } elseif ($h === null) {
            $h = $w * $aspect;
        }

        $cx = (int) round(max(1.0, $w) * self::EMU_PER_PX);
        $cy = (int) round(max(1.0, $h) * self::EMU_PER_PX);

        if ($cx > self::MAX_IMAGE_WIDTH_EMU) {
            $cy = (int) round($cy * self::MAX_IMAGE_WIDTH_EMU / $cx);
            $cx = self::MAX_IMAGE_WIDTH_EMU;
        }

        return [$cx, max(1, $cy)];
    }

    // ─── Runs ────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $runs
     */
    private function renderRuns(array $runs, bool $marked = false): string
    {
        if (!$marked && !$this->inBand && !$this->inFootnote && $this->commentsPart !== null) {
            $runs = $this->commentsPart->marks($runs); // review comments: range markers, body only
        }
        if (!$this->inBand && self::hasRunRevision($runs)) {
            return $this->renderRevisedRuns($runs);
        }
        $xml = '';
        foreach ($runs as $run) {
            if (!is_array($run)) {
                continue;
            }
            if (isset($run[CommentsPart::RAW])) {
                $xml .= $run[CommentsPart::RAW];

                continue;
            }
            if (array_key_exists('footnote', $run)) {
                // The mark only: a footnote run carries no text, so no link
                // either. Unvalidated text typed on the mark is written before
                // it rather than lost, which is what repair does.
                if (is_string($run['text'] ?? null) && $run['text'] !== '') {
                    $plain = $run;
                    unset($plain['footnote'], $plain['comments']); // its markers are already placed
                    $xml .= $this->renderRuns([$plain]);
                }
                $xml .= $this->renderFootnoteRun($run);

                continue;
            }
            $link = $run['link'] ?? null;
            $runXml = $this->renderRun($run);
            if (is_string($link) && str_starts_with($link, '#') && Schema::isBookmarkName(substr($link, 1))) {
                // An internal link: an anchor, no relationship. Validation has
                // checked the bookmark exists.
                $anchor = $this->bookmarkNames[strtolower(substr($link, 1))] ?? substr($link, 1);
                $runXml = '<w:hyperlink w:anchor="' . Xml::attr($anchor) . '" w:history="1">' . $runXml . '</w:hyperlink>';
            } elseif (is_string($link) && $link !== '') {
                $runXml = '<w:hyperlink r:id="' . $this->linkId($link) . '">' . $runXml . '</w:hyperlink>';
            }
            // A bookmark spans its run, link and all; an empty run makes it a point.
            // Body only: validation refuses one in a header, a footer or a footnote.
            $name = $run['bookmark'] ?? null;
            if (Schema::isBookmarkName($name) && !$this->inBand && !$this->inFootnote) {
                $id = ++$this->bookmarkId;
                $runXml = '<w:bookmarkStart w:id="' . $id . '" w:name="' . Xml::attr($name) . '"/>' . $runXml . '<w:bookmarkEnd w:id="' . $id . '"/>';
            }
            $xml .= $runXml;
        }

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  bool  $deleted  inside a w:del or w:moveFrom: the text is w:delText
     */
    private function renderRun(array $run, bool $deleted = false): string
    {
        $rPr = self::rPrInner($run);
        // A tracked formatting change: the properties the run had before, last in its rPr.
        $format = !$this->inBand && is_array($run['revision'] ?? null) ? ($run['revision']['format'] ?? null) : null;
        if (is_array($format)) {
            $old = array_intersect_key(is_array($format['from'] ?? null) ? $format['from'] : [], array_flip(Revisions::RUN_FORMAT_KEYS));
            if (isset($run['link'])) {
                $old['link'] = $run['link']; // the link's own style is not part of the change
            }
            $oldPr = self::rPrInner($old);
            $rPr .= '<w:rPrChange' . $this->revisionAttrs($format) . '>' . ($oldPr === '' ? '<w:rPr/>' : '<w:rPr>' . $oldPr . '</w:rPr>') . '</w:rPrChange>';
        }

        $text = (string) ($run['text'] ?? '');
        $open = '<w:r>' . ($rPr !== '' ? "<w:rPr>{$rPr}</w:rPr>" : '');
        if ($deleted) {
            return $open . self::runBody($text, 'delText') . '</w:r>';
        }

        // A run's `field`: one allow-listed token as a live field, its text the
        // cached result. Only a token reaches here, so the instruction is
        // always one {@see Schema::splitFieldTokens()} built.
        if (Schema::isFieldToken($run['field'] ?? null)) {
            return $this->fieldRuns(Schema::splitFieldTokens($run['field'])[0], $open, $text !== '' ? $text : null);
        }

        // In a `{blocks}` band (last-word#6) the field tokens are live fields,
        // as in a band's slots: complex fields, every piece in this run's
        // formatting. In the body they are literal text, as always.
        if ($this->inBand && preg_match(Schema::FIELD_TOKEN, $text) === 1) {
            $out = '';
            foreach (Schema::splitFieldTokens($text) as $piece) {
                $out .= is_array($piece) ? $this->fieldRuns($piece, $open) : $open . self::runBody($piece) . '</w:r>';
            }

            return $out;
        }

        return $open . self::runBody($text) . '</w:r>';
    }

    /**
     * A run's rPr children, without the wrapper: '' for a plain run.
     *
     * @param  array<string, mixed>  $run
     */
    private static function rPrInner(array $run): string
    {
        // rPr children in CT_RPr schema order — it is an xsd:sequence, so this
        // is the schema's order and not a preference:
        // rStyle, rFonts, b, i, smallCaps, strike, color, spacing, sz, szCs, u, shd
        $rPr = '';
        $font = is_string($run['font'] ?? null) && $run['font'] !== '' ? $run['font'] : null;
        if (!empty($run['code'])) {
            // `code` wins over an explicit font: it is the more specific request.
            $rPr .= '<w:rStyle w:val="InlineCode"/>';
            $font = 'Consolas';
        } elseif (isset($run['link']) && is_string($run['link']) && $run['link'] !== '') {
            $rPr .= '<w:rStyle w:val="Hyperlink"/>';
        }
        if ($font !== null) {
            // Three attributes, not one: with only w:ascii, Word picks its own
            // face for anything it classes as high-ANSI or complex-script and
            // one run renders in two fonts.
            $f = Xml::attr($font);
            $rPr .= '<w:rFonts w:ascii="' . $f . '" w:hAnsi="' . $f . '" w:cs="' . $f . '"/>';
        }
        // `false` is written out: the style of the paragraph or the run may turn it
        // on (a heading's bold, a quote's italic, a link's underline).
        if (!empty($run['bold'])) {
            $rPr .= '<w:b/>';
        } elseif (($run['bold'] ?? null) === false) {
            $rPr .= '<w:b w:val="0"/>';
        }
        if (!empty($run['italic'])) {
            $rPr .= '<w:i/>';
        } elseif (($run['italic'] ?? null) === false) {
            $rPr .= '<w:i w:val="0"/>';
        }
        if (!empty($run['smallCaps'])) {
            $rPr .= '<w:smallCaps/>';
        }
        if (!empty($run['strike'])) {
            $rPr .= '<w:strike/>';
        }
        $color = self::hex($run['color'] ?? null);
        if ($color !== null) {
            $rPr .= '<w:color w:val="' . $color . '"/>';
        }
        // Tracking of zero is already the default, so it is absent rather than
        // w:val="0" — otherwise every untracked run would differ from the same
        // run written before this feature existed. Negative is legal, and is
        // how a large display size gets tightened.
        if (is_numeric($run['letterSpacing'] ?? null) && (float) $run['letterSpacing'] != 0.0) {
            $rPr .= '<w:spacing w:val="' . self::twips($run['letterSpacing']) . '"/>';
        }
        $size = self::halfPoints($run['size'] ?? null);
        if ($size !== null) {
            // szCs is not decoration: omit it and a complex-script run
            // silently keeps the default size.
            $rPr .= '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>';
        }
        if (!empty($run['underline'])) {
            $rPr .= '<w:u w:val="single"/>';
        } elseif (($run['underline'] ?? null) === false) {
            $rPr .= '<w:u w:val="none"/>';
        }
        // Exact-hex highlight via run shading — w:highlight only takes named
        // colors; the reader maps both back to `highlight`.
        $rPr .= self::shadingXml($run['highlight'] ?? null);

        return $rPr;
    }

    /** Run text as w:t pieces (w:delText in a deletion), a line break as w:br. */
    private static function runBody(string $text, string $tag = 't'): string
    {
        $parts = explode("\n", str_replace("\r\n", "\n", $text));
        $body = '';
        foreach ($parts as $i => $part) {
            if ($i > 0) {
                $body .= '<w:br/>';
            }
            if ($part !== '') {
                $body .= '<w:' . $tag . ' xml:space="preserve">' . Xml::text($part) . '</w:' . $tag . '>';
            }
        }
        if ($body === '') {
            $body = '<w:' . $tag . ' xml:space="preserve"></w:' . $tag . '>';
        }

        return $body;
    }

    // ─── Units and property fragments ────────────────────────────────────
    //
    // WordprocessingML measures four different things in four different
    // units, and getting one wrong produces a document that opens fine and is
    // the wrong size. They are collected here, once, so the three engines can
    // be compared line for line:
    //
    //   points → TWENTIETHS of a point (twips)  spacing, indents, margins
    //   points → HALF-points                    font size
    //   points → EIGHTHS of a point             border width
    //   percent → FIFTIETHS of a percent        table width
    //
    // Suite: fancy-conformance `last-word/docx-constructs`.

    /** Points → twips. */
    private static function twips(mixed $pt): ?int
    {
        return is_numeric($pt) ? Styles::whole(((float) $pt) * 20) : null;
    }

    /** Points → half-points (w:sz on a run). */
    private static function halfPoints(mixed $pt): ?int
    {
        return is_numeric($pt) && (float) $pt > 0 ? Styles::whole(((float) $pt) * 2) : null;
    }

    /** #RRGGBB → RRGGBB, upper-cased. Anything else is null. */
    private static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#([0-9A-Fa-f]{6})$/D', $value, $m) === 1
            ? strtoupper($m[1])
            : null;
    }

    /** `<w:shd>` — the one spelling used for runs, paragraphs and cells alike. */
    private static function shadingXml(mixed $color): string
    {
        $hex = self::hex($color);

        return $hex === null ? '' : '<w:shd w:val="clear" w:color="auto" w:fill="' . $hex . '"/>';
    }

    /**
     * One border edge.
     *
     * `style: none` becomes `w:val="nil"` with no width and no colour, because
     * nil is the only way to REMOVE a border — a zero width is not it, and a
     * white one only hides it against a white page.
     *
     * @param  array<string, mixed>  $border
     */
    private static function borderEdgeXml(string $tag, array $border): string
    {
        // One of the styles the model has, whoever called: validation refuses any
        // other, and an unvalidated one must not reach the markup.
        $style = in_array($border['style'] ?? null, Schema::BORDER_STYLES, true) ? $border['style'] : 'single';
        if ($style === 'none') {
            return '<w:' . $tag . ' w:val="nil"/>';
        }
        $width = is_numeric($border['width'] ?? null) ? (float) $border['width'] : 0.5;
        $sz = max(2, min(96, (int) round($width * 8)));
        $color = self::hex($border['color'] ?? null) ?? 'auto';

        return '<w:' . $tag . ' w:val="' . $style . '" w:sz="' . $sz . '" w:space="0" w:color="' . $color . '"/>';
    }

    /**
     * A border container (`w:pBdr`, `w:tblBorders`, `w:tcBorders`) in the
     * edge order its CT_ type declares. Absent edges are omitted, so a
     * partial `borders` stays partial.
     *
     * @param  list<string>  $edges
     * @param  array<string, mixed>  $borders
     */
    private static function bordersXml(string $wrapper, array $borders, array $edges): string
    {
        $inner = '';
        foreach ($edges as $edge) {
            $spec = $borders[$edge] ?? null;
            if (is_array($spec)) {
                $inner .= self::borderEdgeXml($edge, $spec);
            }
        }

        return $inner === '' ? '' : '<w:' . $wrapper . '>' . $inner . '</w:' . $wrapper . '>';
    }

    /**
     * A margin container (`w:tblCellMar`, `w:tcMar`). Sides are twips and a
     * side that was not given is not emitted.
     *
     * @param  array<string, mixed>  $sides
     */
    private static function marginsXml(string $wrapper, array $sides): string
    {
        $inner = '';
        foreach (['top', 'left', 'bottom', 'right'] as $side) {
            $twips = self::twips($sides[$side] ?? null);
            if ($twips !== null) {
                $inner .= '<w:' . $side . ' w:w="' . $twips . '" w:type="dxa"/>';
            }
        }

        return $inner === '' ? '' : '<w:' . $wrapper . '>' . $inner . '</w:' . $wrapper . '>';
    }

    /**
     * Page size and margins in twips.
     *
     * `$base` is a template's section geometry (last-word#5). The document wins
     * field by field: its `size` over the template's page shape, its
     * `orientation` over the template's, each of its `margins` over that one
     * template margin, and its `margins.header` / `margins.footer` over the
     * template's header / footer distance. The gutter, which the model has no
     * field for, is the template's. Without a base every value is what it
     * always was.
     *
     * @param  mixed  $page
     * @param  array<string, int|bool|null>|null  $base
     * @return array{w: int, h: int, top: int, right: int, bottom: int, left: int, orientation: string, header: int, footer: int, gutter: int}
     */
    private static function pageGeometry(mixed $page, ?array $base = null): array
    {
        $page = is_array($page) ? $page : [];
        $base ??= [];
        $baseW = is_int($base['w'] ?? null) ? $base['w'] : null;
        $baseH = is_int($base['h'] ?? null) ? $base['h'] : null;

        if (is_string($page['size'] ?? null) || $baseW === null || $baseH === null) {
            $size = is_string($page['size'] ?? null) ? strtolower($page['size']) : 'letter';
            [$w, $h] = self::PAGE_SIZES[$size] ?? self::PAGE_SIZES['letter'];
            $baseLandscape = false;
        } else {
            // The template's own shape, held portrait so orientation applies
            // to it the same way it applies to a named size.
            [$w, $h] = [min($baseW, $baseH), max($baseW, $baseH)];
            $baseLandscape = ($base['landscape'] ?? false) === true || $baseW > $baseH;
        }

        $orientation = match ($page['orientation'] ?? null) {
            'landscape' => 'landscape',
            'portrait' => 'portrait',
            default => $baseLandscape ? 'landscape' : 'portrait',
        };
        if ($orientation === 'landscape') {
            // Swapping the axes without w:orient gives a page that is the
            // right shape and prints portrait. Both are required.
            [$w, $h] = [$h, $w];
        }

        $margins = is_array($page['margins'] ?? null) ? $page['margins'] : [];
        $side = static fn (string $k): int => self::twips($margins[$k] ?? null)
            ?? (is_int($base[$k] ?? null) ? $base[$k] : 1440);
        // The header / footer distances are `margins.header` / `margins.footer`
        // (Word keeps them on w:pgMar too); the document's wins over the
        // template's, as each side does. The gutter has no model field.
        // Unsigned in OOXML (ST_TwipsMeasure): an unvalidated negative is 0.
        $distance = static function (string $k, int $default) use ($margins, $base): int {
            $own = $k !== 'gutter' ? self::twips($margins[$k] ?? null) : null;

            return $own !== null ? max(0, $own) : (is_int($base[$k] ?? null) ? $base[$k] : $default);
        };

        return [
            'w' => $w,
            'h' => $h,
            'top' => $side('top'),
            'right' => $side('right'),
            'bottom' => $side('bottom'),
            'left' => $side('left'),
            'orientation' => $orientation,
            'header' => $distance('header', 720),
            'footer' => $distance('footer', 720),
            'gutter' => $distance('gutter', 0),
        ];
    }

    /**
     * A stretch's w:cols and the width, in twips, its blocks lay out against (the
     * narrowest column). Nothing for one column: absent w:cols is one column, so a
     * document without columns writes the bytes it always did. Equal columns are
     * w:num and w:space; unequal ones w:equalWidth="0" with a w:col each, the gap
     * after each but the last. Widths that do not fit the page actually written --
     * a template's, which validation never saw -- are scaled down to fit it.
     *
     * @return array{0: string, 1: int}
     */
    private static function columnsXml(mixed $columns, int $textTwips): array
    {
        $count = Schema::columnCount($columns);
        if (!is_array($columns) || $count === 1) {
            return ['', $textTwips];
        }
        $tw = static fn (float $pt): int => max(0, (int) round($pt * 20));
        $space = $tw(Schema::isFiniteNumber($columns['space'] ?? null) ? (float) $columns['space'] : Schema::COLUMN_SPACE_DEFAULT);
        $sep = ($columns['separator'] ?? null) === true ? ' w:sep="1"' : '';
        $open = '<w:cols w:num="' . $count . '"' . $sep . ' w:space="' . $space . '"';
        $g = Schema::columnGeometry($columns, $textTwips / 20);
        if (!is_array($columns['widths'] ?? null) || count($columns['widths']) !== $count) {
            return [$open . '/>', Schema::columnTextTwips($columns, $textTwips)];
        }
        $widths = array_map($tw, $g['widths']);
        $gaps = array_map($tw, $g['spaces']);
        $total = array_sum($widths) + array_sum($gaps);
        if ($total > $textTwips && $total > 0) {
            $f = $textTwips / $total;
            $widths = array_map(static fn (int $w): int => max(1, (int) floor($w * $f)), $widths);
            $gaps = array_map(static fn (int $w): int => (int) floor($w * $f), $gaps);
        }
        $xml = $open . ' w:equalWidth="0">';
        foreach ($widths as $i => $w) {
            $xml .= '<w:col w:w="' . $w . '"' . (isset($gaps[$i]) ? ' w:space="' . $gaps[$i] . '"' : '') . '/>';
        }

        return [$xml . '</w:cols>', max(1, min($widths))];
    }

    /**
     * Split a width into `$count` columns by relative weight, giving any
     * rounding remainder to the LAST column so the grid sums to the content
     * width exactly. Three engines rounding independently is how one language
     * ends up with a table a twip narrower than the other two.
     *
     * @param  list<float>|null  $weights
     * @return list<int>
     */
    private static function splitColumns(int $total, int $count, ?array $weights = null): array
    {
        if ($count < 1) {
            return [];
        }
        $weights = $weights !== null && count($weights) === $count ? $weights : array_fill(0, $count, 1.0);
        $sum = array_sum($weights);
        if ($sum <= 0) {
            $weights = array_fill(0, $count, 1.0);
            $sum = (float) $count;
        }

        $out = [];
        $used = 0;
        for ($i = 0; $i < $count - 1; $i++) {
            $w = (int) round($total * ($weights[$i] / $sum));
            $out[] = $w;
            $used += $w;
        }
        $out[] = $total - $used;

        return $out;
    }

    /**
     * The column split for a grid of `$count` equal columns.
     *
     * Public so the READER can ask the writer what it would have produced,
     * rather than carrying a second copy of the rounding rule. Two copies of
     * a rounding rule is how a reader decides a grid is uneven and hands back
     * explicit widths for a table that never asked for any.
     *
     * @return list<int>
     */
    public static function splitColumnsFor(int $total, int $count): array
    {
        return self::splitColumns($total, $count);
    }

    /**
     * Paragraph properties, in CT_PPr order:
     * pStyle, keepNext, numPr, pBdr, shd, spacing, ind, contextualSpacing, jc, outlineLvl.
     *
     * @param  array<string, mixed>  $block
     */
    private static function pPrXml(array $block, ?string $style = null, string $numPr = ''): string
    {
        $inner = self::pPrInner($block, $style, $numPr);

        return $inner === '' ? '' : '<w:pPr>' . $inner . '</w:pPr>';
    }

    /**
     * A paragraph's pPr children, without the wrapper: '' when it has none.
     *
     * @param  array<string, mixed>  $block
     */
    private static function pPrInner(array $block, ?string $style = null, string $numPr = ''): string
    {
        $inner = '';
        if ($style !== null) {
            $inner .= '<w:pStyle w:val="' . $style . '"/>';
        }
        if (!empty($block['keepNext'])) {
            $inner .= '<w:keepNext/>';
        } elseif (($block['keepNext'] ?? null) === false && str_starts_with((string) $style, 'Heading')) {
            $inner .= '<w:keepNext w:val="0"/>';
        }
        $inner .= $numPr;

        if (is_array($block['borders'] ?? null)) {
            $inner .= self::bordersXml('pBdr', $block['borders'], ['top', 'left', 'bottom', 'right']);
        }
        $inner .= self::shadingXml($block['shading'] ?? null);

        // before, after, line and lineRule all live on ONE w:spacing element;
        // emitting two would be invalid.
        $spacing = '';
        $before = self::twips($block['spaceBefore'] ?? null);
        if ($before !== null) {
            $spacing .= ' w:before="' . $before . '"';
        }
        $after = self::twips($block['spaceAfter'] ?? null);
        if ($after !== null) {
            $spacing .= ' w:after="' . $after . '"';
        }
        if (is_numeric($block['lineHeight'] ?? null) && (float) $block['lineHeight'] > 0) {
            $spacing .= ' w:line="' . Styles::whole(((float) $block['lineHeight']) * 240) . '" w:lineRule="auto"';
        }
        if ($spacing !== '') {
            $inner .= '<w:spacing' . $spacing . '/>';
        }

        $ind = '';
        $left = self::twips($block['indentLeft'] ?? null);
        if ($left !== null) {
            $ind .= ' w:left="' . $left . '"';
        }
        $right = self::twips($block['indentRight'] ?? null);
        if ($right !== null) {
            $ind .= ' w:right="' . $right . '"';
        }
        if ($ind !== '') {
            $inner .= '<w:ind' . $ind . '/>';
        }
        // A list item sits against the next one (its style's contextual spacing)
        // until it says how far apart they are.
        if ($numPr !== '' && ($before !== null || $after !== null)) {
            $inner .= '<w:contextualSpacing w:val="0"/>';
        }

        $align = $block['align'] ?? null;
        if (is_string($align) && $align !== 'left') {
            $jc = match ($align) {
                'center' => 'center',
                'right' => 'right',
                'justify' => 'both',
                default => null,
            };
            if ($jc !== null) {
                $inner .= '<w:jc w:val="' . $jc . '"/>';
            }
        }

        return $inner;
    }

    // ─── Tracked changes ─────────────────────────────────────────────────
    //
    // A run's `revision` becomes the element Word wraps it in: w:ins and
    // w:moveTo outermost, a w:del or w:moveFrom inside them (a deletion inside
    // an insertion), a hyperlink outside both. Runs sharing an id are one
    // element; a move's runs, in each direction, sit inside one range. The
    // model's ids only group runs: every w:id is numbered from 1 in the order
    // written, so the bytes never depend on the ids chosen.

    /** @param  array<string, mixed>  $doc */
    private function startRevisions(array $doc): void
    {
        $this->revisionId = 0;
        $this->moveRanges = [];
        Revisions::map($doc, null, function (array $run, string $path, string $where): array {
            foreach (['moveFrom' => 'from', 'moveTo' => 'to'] as $kind => $dir) {
                $name = is_array($run['revision'] ?? null) && is_array($run['revision'][$kind] ?? null) ? ($run['revision'][$kind]['name'] ?? null) : null;
                if ($where === 'body' && is_string($name)) {
                    $key = $dir . '|' . $name;
                    $this->moveRanges[$key] ??= ['total' => 0, 'seen' => 0, 'id' => 0];
                    $this->moveRanges[$key]['total']++;
                }
            }

            return $run;
        });
    }

    /** @param  array<mixed>  $runs */
    private static function hasRunRevision(array $runs): bool
    {
        foreach ($runs as $run) {
            if (is_array($run) && is_array($run['revision'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A run's arrival (insert or moveTo) and departure (delete or moveFrom).
     *
     * @param  array<string, mixed>  $run
     * @return array{0: ?string, 1: ?array<string, mixed>, 2: ?string, 3: ?array<string, mixed>}
     */
    private static function revisionParts(array $run): array
    {
        $rev = is_array($run['revision'] ?? null) ? $run['revision'] : [];
        $pick = static function (array $kinds) use ($rev): array {
            foreach ($kinds as $kind) {
                if (is_array($rev[$kind] ?? null)) {
                    return [$kind, $rev[$kind]];
                }
            }

            return [null, null];
        };

        return [...$pick(['insert', 'moveTo']), ...$pick(['delete', 'moveFrom'])];
    }

    /** @param  array<string, mixed>  $run */
    private static function linkOf(array $run): ?string
    {
        return is_string($run['link'] ?? null) && $run['link'] !== '' && !array_key_exists('footnote', $run) ? $run['link'] : null;
    }

    /**
     * ` w:id="N" w:author="..." w:date="..."`, the next id taken. No date unless the model has one.
     *
     * @param  array<string, mixed>  $entry
     */
    private function revisionAttrs(array $entry): string
    {
        $attrs = ' w:id="' . ++$this->revisionId . '" w:author="' . Xml::attr((string) ($entry['author'] ?? '')) . '"';
        if (is_string($entry['date'] ?? null) && $entry['date'] !== '') {
            $attrs .= ' w:date="' . Xml::attr($entry['date']) . '"';
        }

        return $attrs;
    }

    private const REVISION_TAGS = ['insert' => 'ins', 'delete' => 'del', 'moveFrom' => 'moveFrom', 'moveTo' => 'moveTo'];

    /**
     * Runs, some carrying a revision, grouped into the elements Word wraps them in.
     * A review comment's range markers (the pseudo-runs {@see CommentsPart::marks()}
     * places) are transparent: inside one revision they stay inside it, so a
     * comment on part of an insertion does not split the insertion in two.
     *
     * @param  array<mixed>  $runs
     */
    private function renderRevisedRuns(array $runs): string
    {
        $runs = array_values($runs);
        $n = count($runs);
        $xml = '';
        $i = 0;
        while ($i < $n) {
            $run = $runs[$i];
            if (!is_array($run)) {
                $i++;

                continue;
            }
            [$arrKind, $arr, $depKind, $dep] = self::revisionParts($run);
            if (self::isMarker($run) || ($arr === null && $dep === null)) {
                // A run with no revision element: one without any revision goes the
                // ordinary way, so whatever that path writes for a run, it still does.
                $xml .= is_array($run['revision'] ?? null)
                    ? $this->renderOneRun($run, self::linkOf($run), false) // a formatting change only
                    : $this->renderRuns([$run], true);
                $i++;

                continue;
            }
            [$kind, $outer] = $arr !== null ? [$arrKind, $arr] : [$depKind, $dep];
            $link = self::linkOf($run);
            $continues = static function (array $r) use ($arr, $kind, $outer, $link): bool {
                [$ak, $a, $dk, $d] = self::revisionParts($r);
                [$k, $o] = $arr !== null ? [$ak, $a] : ($a === null ? [$dk, $d] : [null, null]);

                return $k === $kind && $o !== null && ($o['id'] ?? null) === ($outer['id'] ?? null) && self::linkOf($r) === $link;
            };
            $end = self::span($runs, $i, $continues);
            $group = array_slice($runs, $i, max(1, $end - $i));
            $i = max($i + 1, $end);
            $real = count(array_filter($group, static fn (mixed $g): bool => !self::isMarker($g)));

            $start = $this->moveRangeStart($kind, $outer);
            $tag = self::REVISION_TAGS[$kind];
            $body = '<w:' . $tag . $this->revisionAttrs($outer) . '>';
            if ($arr === null) {
                foreach ($group as $g) {
                    $body .= $this->renderOneRun($g, null, true);
                }
            } else {
                $m = count($group);
                for ($k = 0; $k < $m;) {
                    [, , $dk, $d] = self::revisionParts($group[$k]);
                    if ($d === null || self::isMarker($group[$k])) {
                        $body .= $this->renderOneRun($group[$k], null, false);
                        $k++;

                        continue;
                    }
                    $same = static function (array $r) use ($dk, $d): bool {
                        [, , $dk2, $d2] = self::revisionParts($r);

                        return $d2 !== null && $dk2 === $dk && ($d2['id'] ?? null) === ($d['id'] ?? null);
                    };
                    $stop = max($k + 1, self::span($group, $k, $same));
                    $body .= '<w:' . self::REVISION_TAGS[$dk] . $this->revisionAttrs($d) . '>';
                    for (; $k < $stop; $k++) {
                        $body .= $this->renderOneRun($group[$k], null, true);
                    }
                    $body .= '</w:' . self::REVISION_TAGS[$dk] . '>';
                }
            }
            $body .= '</w:' . $tag . '>';
            $xml .= $start . $this->withLink($link, $body) . $this->moveRangeEnd($kind, $outer, $real);
        }

        return $xml;
    }

    /** Whether a run-list entry is a review comment's range marker, not a run. */
    private static function isMarker(mixed $run): bool
    {
        return is_array($run) && isset($run[CommentsPart::RAW]);
    }

    /**
     * Where a span that starts at `$i` ends (exclusive): every run `$continues`
     * accepts, and the markers between them, never a marker at its end.
     *
     * @param  list<mixed>  $runs
     */
    private static function span(array $runs, int $i, callable $continues): int
    {
        $n = count($runs);
        $end = $i;
        $j = $i;
        while ($j < $n && is_array($runs[$j])) {
            if (self::isMarker($runs[$j])) {
                $j++;

                continue;
            }
            if (!$continues($runs[$j])) {
                break;
            }
            $end = ++$j;
        }

        return $end;
    }

    /**
     * One run with no revision element around it: a comment's marker, a footnote
     * mark, or a run with its bookmark, in a hyperlink when `$link` names one.
     *
     * @param  array<string, mixed>  $run
     */
    private function renderOneRun(array $run, ?string $link, bool $deleted): string
    {
        if (self::isMarker($run)) {
            return (string) $run[CommentsPart::RAW];
        }
        if (array_key_exists('footnote', $run)) {
            return $this->renderFootnoteRun($run);
        }
        $xml = $this->withLink($link, $this->renderRun($run, $deleted));
        // A bookmark spans its run, as the ordinary path writes it. Body only.
        $name = $run['bookmark'] ?? null;
        if (Schema::isBookmarkName($name) && !$this->inBand && !$this->inFootnote) {
            $id = ++$this->bookmarkId;
            $xml = '<w:bookmarkStart w:id="' . $id . '" w:name="' . Xml::attr($name) . '"/>' . $xml . '<w:bookmarkEnd w:id="' . $id . '"/>';
        }

        return $xml;
    }

    /** A hyperlink around `$xml`: an anchor for an internal link (`#name`), a relationship for any other. */
    private function withLink(?string $link, string $xml): string
    {
        if ($link === null) {
            return $xml;
        }
        if (str_starts_with($link, '#') && Schema::isBookmarkName(substr($link, 1))) {
            $anchor = $this->bookmarkNames[strtolower(substr($link, 1))] ?? substr($link, 1);

            return '<w:hyperlink w:anchor="' . Xml::attr($anchor) . '" w:history="1">' . $xml . '</w:hyperlink>';
        }
        return '<w:hyperlink r:id="' . $this->linkId($link) . '">' . $xml . '</w:hyperlink>';
    }

    /** The relationship a link target has in the part being written: one each, however many runs link to it. */
    private function linkId(string $target): string
    {
        if (!isset($this->linkIds[$target])) {
            $rId = 'rId' . ++$this->relCounter;
            $this->rels[$rId] = ['type' => 'hyperlink', 'target' => $target];
            $this->linkIds[$target] = $rId;
        }

        return $this->linkIds[$target];
    }

    /** @param  array<string, mixed>  $entry */
    private function moveRangeStart(string $kind, array $entry): string
    {
        $key = self::moveKey($kind, $entry);
        if ($key === null || $this->inFootnote || !isset($this->moveRanges[$key]) || $this->moveRanges[$key]['seen'] > 0) {
            return '';
        }
        $tag = $kind === 'moveFrom' ? 'moveFromRangeStart' : 'moveToRangeStart';
        $attrs = $this->revisionAttrs($entry);
        $this->moveRanges[$key]['id'] = $this->revisionId;

        return '<w:' . $tag . $attrs . ' w:name="' . Xml::attr((string) $entry['name']) . '"/>';
    }

    /** @param  array<string, mixed>  $entry */
    private function moveRangeEnd(string $kind, array $entry, int $runs): string
    {
        $key = self::moveKey($kind, $entry);
        if ($key === null || $this->inFootnote || !isset($this->moveRanges[$key])) {
            return '';
        }
        $this->moveRanges[$key]['seen'] += $runs;
        if ($this->moveRanges[$key]['seen'] < $this->moveRanges[$key]['total']) {
            return '';
        }

        return '<w:' . ($kind === 'moveFrom' ? 'moveFromRangeEnd' : 'moveToRangeEnd') . ' w:id="' . $this->moveRanges[$key]['id'] . '"/>';
    }

    /** @param  array<string, mixed>  $entry */
    private static function moveKey(string $kind, array $entry): ?string
    {
        if (($kind !== 'moveFrom' && $kind !== 'moveTo') || !is_string($entry['name'] ?? null)) {
            return null;
        }

        return ($kind === 'moveFrom' ? 'from' : 'to') . '|' . $entry['name'];
    }

    /**
     * A paragraph's pPr with its tracked changes: the mark's insertion or
     * deletion in the mark's rPr, then a w:pPrChange holding the properties it
     * had before, with the style unchanged. Exactly {@see pPrXml()} for a
     * paragraph without any.
     *
     * @param  array<string, mixed>  $block
     */
    private function revisedPPr(array $block, ?string $style = null, string $numPr = ''): string
    {
        $rev = !$this->inBand && is_array($block['revision'] ?? null) ? $block['revision'] : null;
        if ($rev === null) {
            return self::pPrXml($block, $style, $numPr);
        }
        $inner = self::pPrInner($block, $style, $numPr) . $this->markRevisionXml($block);
        if (is_array($rev['format'] ?? null)) {
            $from = array_intersect_key(is_array($rev['format']['from'] ?? null) ? $rev['format']['from'] : [], array_flip(Revisions::PARAGRAPH_FORMAT_KEYS));
            $old = self::pPrInner($from, $style, $numPr);
            $inner .= '<w:pPrChange' . $this->revisionAttrs($rev['format']) . '>' . ($old === '' ? '<w:pPr/>' : '<w:pPr>' . $old . '</w:pPr>') . '</w:pPrChange>';
        }

        return $inner === '' ? '' : '<w:pPr>' . $inner . '</w:pPr>';
    }

    /**
     * The paragraph mark's rPr when its insertion or deletion is tracked, else ''.
     *
     * @param  array<string, mixed>  $owner
     */
    private function markRevisionXml(array $owner): string
    {
        $rev = !$this->inBand && is_array($owner['revision'] ?? null) ? $owner['revision'] : [];
        $mark = '';
        foreach (['insert' => 'ins', 'delete' => 'del'] as $kind => $tag) {
            if (is_array($rev[$kind] ?? null)) {
                $mark .= '<w:' . $tag . $this->revisionAttrs($rev[$kind]) . '/>';
            }
        }

        return $mark === '' ? '' : '<w:rPr>' . $mark . '</w:rPr>';
    }

    // ─── Static parts ────────────────────────────────────────────────────

    /**
     * The styles part this writer gives a document of these defaults, without a
     * template: what a reader compares a file's own styles with, so that what is
     * written unasked is never surfaced. Holds the footnote style too.
     *
     * @param  array<string, mixed>  $doc
     */
    public static function ownStyles(array $doc): string
    {
        $writer = new self();
        $writer->footnotes = [[]];
        $writer->useStyles($doc);

        return $writer->buildStyles($doc);
    }

    /**
     * `word/styles.xml`.
     *
     * With a template (last-word#3) the template's OWN part is emitted, and only
     * the definitions this writer emits that the template does not declare are
     * appended. Two failure modes that shape this:
     *
     *  - **A missing definition is not an error in Word.** A `w:pStyle` naming a
     *    style nobody defined renders unstyled, silently -- so a template with no
     *    `CodeBlock` would quietly produce unformatted code blocks, which is the
     *    same class of wrong-looking-but-valid output the template option exists
     *    to end.
     *  - **A duplicate definition is not an error either**, and the LATER one
     *    wins. Appending a style the template already defines would therefore
     *    override the house style with ours -- silently, and only for the styles
     *    we happen to share, which is the worst possible subset.
     */
    private function buildStyles(array $doc = []): string
    {
        $definitions = $this->styleDefinitions($doc);

        if ($this->template !== null && $this->template->hasStyles()) {
            $missing = '';
            foreach ($definitions as $styleId => $xml) {
                if (! $this->template->defines($styleId)) {
                    $missing .= $xml;
                }
            }

            return $this->template->stylesWith($missing);
        }

        $xml = Xml::declaration();
        $xml .= '<w:styles xmlns:w="' . self::NS_W . '">';
        $xml .= $this->docDefaults($doc);
        $xml .= implode('', $definitions);
        $xml .= '</w:styles>';

        return $xml;
    }

    /** @param array<string, mixed> $doc */
    private function docDefaults(array $doc): string
    {
        $font = is_string($doc['defaultFont'] ?? null) && $doc['defaultFont'] !== ''
            ? Xml::attr($doc['defaultFont'])
            : 'Calibri';
        $size = $this->defaultHalfPoints;
        $paragraph = Styles::DEFAULTS['paragraph'];

        return '<w:docDefaults>'
            . '<w:rPrDefault><w:rPr><w:rFonts w:ascii="' . $font . '" w:hAnsi="' . $font . '"'
            . ' w:eastAsia="' . $font . '" w:cs="' . $font . '"/>'
            . '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="' . Styles::units('spaceAfter', $paragraph['spaceAfter']) . '" w:line="' . Styles::units('lineHeight', $paragraph['lineHeight']) . '" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
            . '</w:docDefaults>';
    }

    /**
     * A style's own `w:spacing`, from {@see Styles}: what the style always says
     * (`$always`), and every other value that is not the paragraph's, which is what
     * a style would take from Normal. Onto a template only what `styles` asks for
     * is added: the template's Normal is not ours to compare with.
     *
     * @param  list<string>  $always
     */
    private function styleSpacing(string $style, array $always = []): string
    {
        $values = $this->styles[$style];
        $out = '';
        foreach (['spaceBefore' => 'before', 'spaceAfter' => 'after', 'lineHeight' => 'line'] as $property => $attribute) {
            $units = Styles::units($property, $values[$property]);
            $says = in_array($property, $always, true) || ($this->template?->hasStyles()
                ? isset($this->given[$style][$property])
                : $units !== Styles::units($property, $this->styles['paragraph'][$property]));
            if ($says) {
                $out .= ' w:' . $attribute . '="' . $units . '"' . ($attribute === 'line' ? ' w:lineRule="auto"' : '');
            }
        }

        return $out === '' ? '' : '<w:spacing' . $out . '/>';
    }

    /** A style's own `w:ind`; the right side only when it has one. */
    private function styleIndent(string $style, bool $always): string
    {
        $left = Styles::units('indentLeft', $this->styles[$style]['indentLeft']);
        $right = Styles::units('indentRight', $this->styles[$style]['indentRight']);
        $out = ($always || $left !== 0 ? ' w:left="' . $left . '"' : '') . ($right !== 0 ? ' w:right="' . $right . '"' : '');

        return $out === '' ? '' : '<w:ind' . $out . '/>';
    }

    private function styleSize(string $style): string
    {
        $size = Styles::units('size', $this->styles[$style]['size']);

        return '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>';
    }

    /** The size of a list or a quote, which is the document's until it has one of its own. */
    private function ownSize(string $style): string
    {
        $says = $this->template?->hasStyles()
            ? isset($this->given[$style]['size'])
            : Styles::units('size', $this->styles[$style]['size']) !== $this->defaultHalfPoints;

        return $says ? $this->styleSize($style) : '';
    }

    /**
     * What `styles` ask of a paragraph set in a style the TEMPLATE defines. The
     * template's definition is copied as it is, so the paragraph says it itself.
     *
     * @return array<string, int|float>
     */
    private function overTemplate(string $style): array
    {
        $asked = $this->given[$style] ?? [];

        return $asked !== [] && $this->template?->hasStyles() && ($style === 'paragraph' || $this->template->defines(self::STYLE_IDS[$style])) ? $asked : [];
    }

    /**
     * A block or list item with {@see overTemplate()} under what it says itself,
     * and its runs with the size.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private function styledOver(array $block, string $style): array
    {
        $asked = $this->overTemplate($style);
        $size = $asked['size'] ?? null;
        unset($asked['size']);
        if ($style === 'list') {
            unset($asked['indentLeft']); // the numbering part's, which is never the template's
            if (($asked['spaceBefore'] ?? 0) == 0 && ($asked['spaceAfter'] ?? 0) == 0) {
                unset($asked['spaceBefore'], $asked['spaceAfter']); // items that touch, as they do unasked
            }
        }
        $code = $this->overTemplate('inlineCode')['size'] ?? null;
        foreach ($asked as $property => $value) {
            $block[$property] ??= $value;
        }
        if (($size !== null || $code !== null) && is_array($block['runs'] ?? null)) {
            $fill = static function (array $run) use ($size, $code): array {
                $own = !empty($run['code']) ? $code : $size;

                return $own === null || isset($run['size']) ? $run : ['size' => $own] + $run;
            };
            foreach ($block['runs'] as $i => $run) {
                if (!is_array($run)) {
                    continue;
                }
                $block['runs'][$i] = $fill($run);
                if (is_array($run['revision']['format']['from'] ?? null)) {
                    $block['runs'][$i]['revision']['format']['from'] = $fill($run['revision']['format']['from']);
                }
            }
        }

        return $block;
    }

    /** @param  array<string, mixed>  $doc */
    private function useStyles(array $doc): void
    {
        $this->styles = Styles::effective($doc);
        $this->given = Styles::given($doc);
        $this->defaultHalfPoints = self::halfPoints($doc['defaultSize'] ?? null) ?? Styles::units('size', Styles::DEFAULT_SIZE);
    }

    /**
     * Every style this writer can emit, keyed by `w:styleId`.
     *
     * Insertion order is the emission order, and it is unchanged from when this
     * was one concatenation -- the no-template output is byte-identical, which
     * the parity and determinism suites both check.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, string>
     */
    private function styleDefinitions(array $doc = []): array
    {
        $styles = [];

        // The paragraph's own spacing where it is not the document default's.
        $body = '';
        foreach (['spaceBefore' => 'before', 'spaceAfter' => 'after', 'lineHeight' => 'line'] as $property => $attribute) {
            $units = Styles::units($property, $this->styles['paragraph'][$property]);
            if ($units !== Styles::units($property, Styles::DEFAULTS['paragraph'][$property])) {
                $body .= ' w:' . $attribute . '="' . $units . '"' . ($attribute === 'line' ? ' w:lineRule="auto"' : '');
            }
        }
        $styles['Normal'] = '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/>'
            . ($body === '' ? '' : '<w:pPr><w:spacing' . $body . '/></w:pPr>') . '</w:style>';

        $styles['Title'] = '<w:style w:type="paragraph" w:styleId="Title">'
            . '<w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr>' . $this->styleSpacing('title', ['spaceAfter']) . '</w:pPr>'
            . '<w:rPr><w:b/>' . $this->styleSize('title') . '</w:rPr>'
            . '</w:style>';

        for ($level = 1; $level <= 6; $level++) {
            $styles['Heading' . $level] = '<w:style w:type="paragraph" w:styleId="Heading' . $level . '">'
                . '<w:name w:val="heading ' . $level . '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
                . '<w:pPr><w:keepNext/>' . $this->styleSpacing('heading' . $level, ['spaceBefore', 'spaceAfter']) . '<w:outlineLvl w:val="' . ($level - 1) . '"/></w:pPr>'
                . '<w:rPr><w:b/>' . $this->styleSize('heading' . $level) . '</w:rPr>'
                . '</w:style>';
        }

        $styles['Quote'] = '<w:style w:type="paragraph" w:styleId="Quote">'
            . '<w:name w:val="Quote"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr>' . $this->styleSpacing('quote') . $this->styleIndent('quote', true) . '</w:pPr>'
            . '<w:rPr><w:i/><w:color w:val="595959"/>' . $this->ownSize('quote') . '</w:rPr>'
            . '</w:style>';

        // Every line of a block is a paragraph, so space either side of the block is
        // what contextual spacing leaves of it.
        $apart = $this->styles['codeBlock']['spaceBefore'] > 0 || $this->styles['codeBlock']['spaceAfter'] > 0;

        $styles['CodeBlock'] = '<w:style w:type="paragraph" w:styleId="CodeBlock">'
            . '<w:name w:val="Code Block"/><w:basedOn w:val="Normal"/><w:qFormat/>'
            . '<w:pPr>' . $this->styleSpacing('codeBlock', ['spaceAfter', 'lineHeight']) . '<w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/>'
            . $this->styleIndent('codeBlock', false) . ($apart ? '<w:contextualSpacing/>' : '') . '</w:pPr>'
            . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/>' . $this->styleSize('codeBlock') . '</w:rPr>'
            . '</w:style>';

        // Items touch until they are given a space of their own.
        $touch = $this->styles['list']['spaceBefore'] == 0 && $this->styles['list']['spaceAfter'] == 0;
        $list = $this->styleSpacing('list');
        if ($touch) {
            $line = Styles::units('lineHeight', $this->styles['list']['lineHeight']);
            $says = $this->template?->hasStyles() ? isset($this->given['list']['lineHeight']) : $line !== Styles::units('lineHeight', $this->styles['paragraph']['lineHeight']);
            $list = ($says ? '<w:spacing w:line="' . $line . '" w:lineRule="auto"/>' : '') . '<w:contextualSpacing/>';
        }
        $size = $this->ownSize('list');

        $styles['ListParagraph'] = '<w:style w:type="paragraph" w:styleId="ListParagraph">'
            . '<w:name w:val="List Paragraph"/><w:basedOn w:val="Normal"/><w:qFormat/>'
            . ($list === '' ? '' : '<w:pPr>' . $list . '</w:pPr>')
            . ($size === '' ? '' : '<w:rPr>' . $size . '</w:rPr>')
            . '</w:style>';

        $styles['InlineCode'] = '<w:style w:type="character" w:styleId="InlineCode">'
            . '<w:name w:val="Inline Code"/><w:qFormat/>'
            . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/><w:sz w:val="' . Styles::units('size', $this->styles['inlineCode']['size']) . '"/><w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/></w:rPr>'
            . '</w:style>';

        $styles['Hyperlink'] = '<w:style w:type="character" w:styleId="Hyperlink">'
            . '<w:name w:val="Hyperlink"/><w:qFormat/>'
            . '<w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr>'
            . '</w:style>';

        // Only with a footnote (or a size or space of its own), so every other document's styles stay byte-identical.
        // Word's own names ("footnote text", "footnote reference"): a template
        // that defines them keeps its own, as for every other style.
        if ($this->footnotes !== [] || isset($this->given['footnote'])) {
            $styles['FootnoteText'] = '<w:style w:type="paragraph" w:styleId="FootnoteText">'
                . '<w:name w:val="footnote text"/><w:basedOn w:val="Normal"/><w:uiPriority w:val="99"/><w:unhideWhenUsed/>'
                . '<w:pPr>' . $this->styleSpacing('footnote', ['spaceAfter', 'lineHeight']) . '</w:pPr>'
                . '<w:rPr>' . $this->styleSize('footnote') . '</w:rPr>'
                . '</w:style>';
            $styles['FootnoteReference'] = '<w:style w:type="character" w:styleId="FootnoteReference">'
                . '<w:name w:val="footnote reference"/><w:uiPriority w:val="99"/><w:unhideWhenUsed/>'
                . '<w:rPr><w:vertAlign w:val="superscript"/></w:rPr>'
                . '</w:style>';
        }

        // Likewise only with a comment: Word's "annotation text" and "annotation reference".
        if ($this->commentsPart?->has()) {
            $styles['CommentText'] = '<w:style w:type="paragraph" w:styleId="CommentText">'
                . '<w:name w:val="annotation text"/><w:basedOn w:val="Normal"/><w:uiPriority w:val="99"/><w:unhideWhenUsed/>'
                . '<w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>'
                . '<w:rPr><w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr>'
                . '</w:style>';
            $styles['CommentReference'] = '<w:style w:type="character" w:styleId="CommentReference">'
                . '<w:name w:val="annotation reference"/><w:uiPriority w:val="99"/><w:unhideWhenUsed/>'
                . '<w:rPr><w:sz w:val="16"/><w:szCs w:val="16"/></w:rPr>'
                . '</w:style>';
        }

        return $styles;
    }

    private function buildNumbering(): string
    {
        // `styles.list.indentLeft` is the first level's; Word goes no further than 22 inches.
        $step = Styles::units('indentLeft', $this->styles['list']['indentLeft']);
        $hanging = min(self::LIST_HANGING, $step);
        $xml = Xml::declaration();
        $xml .= '<w:numbering xmlns:w="' . self::NS_W . '">';

        // Abstract 0: bullets, 6 indent levels.
        $xml .= '<w:abstractNum w:abstractNumId="0">';
        for ($lvl = 0; $lvl < 6; $lvl++) {
            $indent = min(self::MAX_INDENT, $step * ($lvl + 1));
            $xml .= '<w:lvl w:ilvl="' . $lvl . '">'
                . '<w:start w:val="1"/>'
                . '<w:numFmt w:val="bullet"/>'
                . '<w:lvlText w:val="&#8226;"/>'
                . '<w:lvlJc w:val="left"/>'
                . '<w:pPr><w:ind w:left="' . $indent . '" w:hanging="' . $hanging . '"/></w:pPr>'
                . '</w:lvl>';
        }
        $xml .= '</w:abstractNum>';

        // Abstract 1: decimal, 6 indent levels.
        $xml .= '<w:abstractNum w:abstractNumId="1">';
        for ($lvl = 0; $lvl < 6; $lvl++) {
            $indent = min(self::MAX_INDENT, $step * ($lvl + 1));
            $xml .= '<w:lvl w:ilvl="' . $lvl . '">'
                . '<w:start w:val="1"/>'
                . '<w:numFmt w:val="decimal"/>'
                . '<w:lvlText w:val="%' . ($lvl + 1) . '."/>'
                . '<w:lvlJc w:val="left"/>'
                . '<w:pPr><w:ind w:left="' . $indent . '" w:hanging="' . $hanging . '"/></w:pPr>'
                . '</w:lvl>';
        }
        $xml .= '</w:abstractNum>';

        // Instance 1: shared bullet list. Instances 2..N+1: one per ordered
        // list in the document so each restarts its numbering.
        $xml .= '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>';
        for ($i = 0; $i < $this->orderedListCount; $i++) {
            $xml .= '<w:num w:numId="' . (2 + $i) . '"><w:abstractNumId w:val="1"/></w:num>';
        }
        $xml .= '</w:numbering>';

        return $xml;
    }
}
