<?php

declare(strict_types=1);

namespace LastWord\Schema;

use LastWord\Exchange\Content;
use LastWord\Exchange\Portable;
use LastWord\Helpers\Chart;
use LastWord\Writer\NamedImages;
use LastWord\Writer\TemplateSection;

/**
 * Structural validation of the Doc model. Returns a flat error list —
 * `{path, message}` pairs, empty when the document is valid — designed to
 * hand straight back to an agent so it can correct its next emission.
 *
 * Lenient about unknown extra keys (agents decorate), strict about the
 * keys the writer actually consumes.
 */
final class Validator
{
    private const BORDER_STYLES = ['single', 'double', 'dashed', 'dotted', 'none'];

    private const BOX_EDGES = ['top', 'right', 'bottom', 'left'];

    private const TABLE_EDGES = ['top', 'right', 'bottom', 'left', 'insideH', 'insideV'];

    /**
     * Where the blocks being validated live: the body, a header or footer, or a
     * footnote. A footnote run is refused in the last two -- Word has no
     * footnote in a running header, and none inside another footnote.
     */
    private string $context = 'body';

    /** Band image bytes so far, across the document's page and every break's: the limit is the document's. */
    private int $bandMedia = 0;

    /** @var array<string, true> the images in that total, by the hash of their bytes: one shown again adds nothing */
    private array $bandImages = [];

    /** @var array<string, string|null> a band image's data URL => what is wrong with it, decoded once however often it is shown */
    private array $bandImageErrors = [];

    /**
     * A top-level break's path => the document as its stretch sees it. Holding the
     * paths is also what tells a top-level break from a nested one.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $stretchAt = [];

    /**
     * A top-level block's index => how many columns its stretch has: where a
     * columnBreak can go.
     *
     * @var array<int, int>
     */
    private array $columnsAt = [];

    /**
     * @param  list<string>  $imageNames  the images the host registered (CC-fancy-0039):
     *   an image `src` of `image:<name>` is valid for exactly these, and refused with
     *   the code `image_unknown` for any other name -- including when there are none
     */
    public function __construct(private readonly array $imageNames = [])
    {
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return list<array{path: string, message: string, code?: string}>
     */
    public function validate(array $doc): array
    {
        $errors = [];

        if (array_key_exists('sections', $doc)) {
            $errors[] = self::error('sections', 'there is no sections key; use pageBreak.page');
        }

        if (array_key_exists('title', $doc) && !is_string($doc['title'])) {
            $errors[] = self::error('title', 'title must be a string when present');
        }

        if (array_key_exists('meta', $doc)) {
            $this->validateMeta($doc['meta'], $errors);
        }

        if (isset($doc['defaultFont']) && !is_string($doc['defaultFont'])) {
            $errors[] = self::error('defaultFont', 'defaultFont must be a font family name');
        }
        $this->validateNumber($doc['defaultSize'] ?? null, 'defaultSize', 'defaultSize', $errors, true);
        if (isset($doc['styles'])) {
            array_push($errors, ...Styles::validate($doc['styles']));
        }

        $this->bandMedia = 0;
        $this->bandImages = [];
        $this->bandImageErrors = [];
        $this->stretchAt = [];
        if (isset($doc['page'])) {
            if (!is_array($doc['page'])) {
                $errors[] = self::error('page', 'page must be an object ({size?, orientation?, margins?})');
            } else {
                $this->validatePage($doc['page'], $doc, 'page', $errors);
            }
        }

        if (!array_key_exists('blocks', $doc)) {
            $errors[] = self::error('blocks', 'missing required key "blocks" (array of block objects)');

            return $errors;
        }
        if (!is_array($doc['blocks']) || !array_is_list($doc['blocks'])) {
            $errors[] = self::error('blocks', 'blocks must be a list of block objects');

            return $errors;
        }

        // Comments (Word review comments): the list, and every run that anchors one.
        array_push($errors, ...Comments::validate($doc));

        // Each break is judged against the document as its stretch sees it: margins
        // it inherits, on the paper it turns to.
        $this->columnsAt = [];
        foreach (Schema::stretches($doc) as $stretch) {
            if ($stretch['break'] !== null) {
                $this->stretchAt["blocks[{$stretch['break']}]"] = $stretch['doc'];
            }
            $count = Schema::columnCount($stretch['doc']['page']['columns'] ?? null);
            foreach (array_keys($stretch['blocks']) as $i) {
                $this->columnsAt[$i] = $count;
            }
            $this->validateInheritedColumns($stretch, $doc, $errors);
        }
        $this->validateBlocks($doc['blocks'], 'blocks', $errors);
        foreach (Nesting::tooDeep($doc) as $path) {
            $errors[] = self::error($path, 'blocks nest too deep here: the quotes (2 each), tables (3) and text boxes (9) around a block may add up to ' . Nesting::MAX) + ['code' => 'nesting_too_deep'];
        }
        $this->validateBookmarks($doc, $errors);
        $shapes = Shapes::count($doc['blocks']);
        if ($shapes > Shapes::MAX_SHAPES) {
            $errors[] = ['path' => 'blocks', 'message' => 'a document holds at most ' . Shapes::MAX_SHAPES . " shapes and text boxes (found {$shapes})", 'code' => 'shape_count_exceeded'];
        }

        // Tracked changes: every revision a run or a paragraph carries, across the document.
        array_push($errors, ...Revisions::validate($doc));

        return $errors;
    }

    /**
     * What only the whole document can say: every body bookmark unique (ignoring
     * case, as Word compares them), at most {@see Schema::MAX_BOOKMARKS} of them
     * and {@see Schema::MAX_TOCS} toc blocks, and every internal link (`"#name"`,
     * in the body, a footnote or a header or footer) naming one that exists. A
     * link to nothing is refused rather than written: Word would make it a link
     * that goes nowhere, and the reader could not read it back.
     *
     * @param  array<string, mixed>  $doc
     * @param  list<array{path: string, message: string, code?: string}>  $errors
     */
    private function validateBookmarks(array $doc, array &$errors): void
    {
        $tocs = count(array_filter($doc['blocks'], static fn (mixed $b): bool => is_array($b) && ($b['type'] ?? null) === 'toc'));
        if ($tocs > Schema::MAX_TOCS) {
            $errors[] = self::error('blocks', 'a document holds at most ' . Schema::MAX_TOCS . ' toc blocks');
        }

        $names = [];
        $seen = [];
        $links = []; // [path, link], judged once every bookmark is known
        RunWalk::each($doc, static function (array $run, string $path, string $where) use (&$names, &$seen, &$links, &$errors): void {
            $link = $run['link'] ?? null;
            if (is_string($link) && str_starts_with($link, '#')) {
                $links[] = [$path, $link];
            }
            $name = $run['bookmark'] ?? null;
            if ($where !== 'body' || array_key_exists('footnote', $run) || !Schema::isBookmarkName($name)
                || str_starts_with($name, Schema::BOOKMARK_RESERVED_PREFIX)) {
                return;
            }
            $key = strtolower($name);
            if (isset($seen[$key])) {
                $errors[] = self::error("{$path}.bookmark", "bookmark \"{$name}\" is already used at {$seen[$key]} (names are compared ignoring case, as Word does)");

                return;
            }
            $seen[$key] = $path;
            $names[$key] = $name;
        });
        if (count($seen) > Schema::MAX_BOOKMARKS) {
            $errors[] = self::error('blocks', 'a document holds at most ' . Schema::MAX_BOOKMARKS . ' bookmarks (found ' . count($seen) . ')');
        }

        $known = array_slice(array_values($names), 0, 10);
        $list = $known === [] ? 'none' : implode(', ', $known) . (count($names) > 10 ? ', ...' : '');
        foreach ($links as [$path, $link]) {
            $target = substr($link, 1);
            if (!Schema::isBookmarkName($target)) {
                $errors[] = self::error("{$path}.link", 'an internal link is "#" and a bookmark name: a letter, then letters, digits or _, at most 40 characters');

                continue;
            }
            // Matched ignoring case, as Word resolves an anchor.
            if (!isset($names[strtolower($target)])) {
                $errors[] = self::error("{$path}.link", "no bookmark named \"{$target}\" in the document (bookmarks: {$list}); put \"bookmark\": \"{$target}\" on the run to jump to") + ['code' => 'bookmark_unknown'];
            }
        }
    }

    /**
     * A table of contents: `levels` 1-6 when present, and only at the top level
     * of the body (a header, a footer and a footnote refuse it by type).
     *
     * @param  array<string, mixed>  $block
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateToc(array $block, string $path, array &$errors): void
    {
        if (array_key_exists('levels', $block)) {
            $levels = $block['levels'];
            if (!is_int($levels) || $levels < 1 || $levels > Schema::MAX_HEADING_LEVEL) {
                $errors[] = self::error("{$path}.levels", 'toc levels must be an integer from 1 to ' . Schema::MAX_HEADING_LEVEL);
            }
        }
        if ($this->context === 'body' && preg_match('/^blocks\[\d+\]$/', $path) !== 1) {
            $errors[] = self::error("{$path}.type", 'a toc goes at the top level of the body, not in a quote or a table cell');
        }
    }

    /**
     * A page object, wherever it sits: the document's or a break's. `$view` is the
     * document as this page sees it, so what is judged is what would be drawn.
     *
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>  $view
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validatePage(array $page, array $view, string $at, array &$errors): void
    {
        $this->validateEnum($page['size'] ?? null, "{$at}.size", 'page size', ['letter', 'legal', 'a4'], $errors);
        $this->validateEnum($page['orientation'] ?? null, "{$at}.orientation", 'page orientation', ['portrait', 'landscape'], $errors);
        $this->validateSides($page['margins'] ?? null, "{$at}.margins", 'page margins', $errors);
        $margins = $page['margins'] ?? null;
        foreach (['header', 'footer'] as $distance) {
            $value = is_array($margins) ? ($margins[$distance] ?? null) : null;
            if ($value !== null && (!(is_int($value) || is_float($value)) || !is_finite((float) $value) || $value < 0)) {
                $errors[] = self::error("{$at}.margins.{$distance}", "page margins {$distance} is the distance from the page edge to the {$distance}: a number of points, 0 or more (36 by default)");
            }
        }
        foreach (Schema::PAGE_BANDS as $kind) {
            $band = $page[$kind] ?? null;
            if ($band === null) {
                continue;
            }
            if (!is_array($band)) {
                $errors[] = self::error("{$at}.{$kind}", "page {$kind} must be an object ({left?, center?, right?, size?, color?} or {blocks})");

                continue;
            }
            if (array_key_exists('blocks', $band)) {
                $this->validateBlocksBand($band, $kind, $at, $errors);

                continue;
            }
            foreach (['left', 'center', 'right'] as $slot) {
                if (isset($band[$slot]) && !is_string($band[$slot])) {
                    $errors[] = self::error("{$at}.{$kind}.{$slot}", "page {$kind} {$slot} must be text");
                }
            }
            if (isset($band['size']) && (!Schema::isPositive($band['size'], true))) {
                $errors[] = self::error("{$at}.{$kind}.size", "page {$kind} size must be a positive number of points");
            }
            if (isset($band['color']) && (!is_string($band['color']) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $band['color']) !== 1)) {
                $errors[] = self::error("{$at}.{$kind}.color", "page {$kind} color must be #RRGGBB");
            }
        }
        $this->validatePageDecoration($page, $view, $at, $errors);
        if ($at === 'page' && array_key_exists('start', $page)) {
            $errors[] = self::error('page.start', 'start says how a break\'s stretch begins: put it on a pageBreak\'s page, not the document\'s') + ['code' => 'section_start_invalid'];
        }
        if (array_key_exists('columns', $page)) {
            $this->validateColumns($page['columns'], $view, "{$at}.columns", $errors);
        }
    }

    /**
     * A page's `columns` (Word's `w:cols`): a closed object, a whole `count` of 1 to
     * {@see Schema::MAX_COLUMNS}, a gap of 0 or more, `widths` (one per column, each
     * at least {@see Schema::MIN_COLUMN_WIDTH}) and `spaces` (with widths, instead of
     * space, one per gap), and all of it inside the text width of the page it is
     * on. Every refusal carries a `code`.
     *
     * @param  array<string, mixed>|null  $view  the document as this page sees it; null checks the shape alone
     * @param  list<array{path: string, message: string, code?: string}>  $errors
     */
    private function validateColumns(mixed $columns, ?array $view, string $path, array &$errors): void
    {
        $bad = static function (string $where, string $message, string $code) use (&$errors): void {
            $errors[] = self::error($where, $message) + ['code' => $code];
        };
        if (!is_array($columns) || $columns === [] || array_is_list($columns)) {
            $bad($path, 'columns must be an object ({count, space?, separator?, widths?, spaces?})', 'columns_invalid');

            return;
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($columns)), Schema::COLUMNS_KEYS));
        if ($unknown !== []) {
            // The keys are the document's own strings: counted, never echoed.
            $bad($path, 'columns takes only count, space, separator, widths and spaces (' . count($unknown) . ' other key' . (count($unknown) === 1 ? '' : 's') . ')', 'columns_invalid');

            return;
        }
        $count = $columns['count'] ?? null;
        if (!is_int($count) || $count < 1) {
            $bad("{$path}.count", 'columns count must be a whole number from 1 to ' . Schema::MAX_COLUMNS, 'columns_invalid');

            return;
        }
        if ($count > Schema::MAX_COLUMNS) {
            $bad("{$path}.count", 'columns count is at most ' . Schema::MAX_COLUMNS . ', as in Word', 'columns_count_exceeded');

            return;
        }
        if ($count === 1) {
            if (count($columns) > 1) {
                $bad($path, 'one column takes no other key: {"count": 1}', 'columns_invalid');
            }

            return;
        }
        $before = count($errors);
        if (array_key_exists('separator', $columns) && !is_bool($columns['separator'])) {
            $bad("{$path}.separator", 'columns separator must be true or false', 'columns_invalid');
        }
        if (array_key_exists('space', $columns) && (!Schema::isFiniteNumber($columns['space']) || $columns['space'] < 0)) {
            $bad("{$path}.space", 'columns space is the points between columns: a number, 0 or more', 'columns_space_invalid');
        }
        $widths = $columns['widths'] ?? null;
        if (array_key_exists('spaces', $columns)) {
            if ($widths === null) {
                $bad("{$path}.spaces", 'columns spaces go with widths; for equal columns use space', 'columns_invalid');
            } elseif (array_key_exists('space', $columns)) {
                $bad("{$path}.spaces", 'columns takes space or spaces, not both', 'columns_invalid');
            } else {
                $spaces = $columns['spaces'];
                if (!is_array($spaces) || !array_is_list($spaces) || count($spaces) !== $count - 1) {
                    $bad("{$path}.spaces", 'columns spaces must list ' . ($count - 1) . ' gaps, one after each column but the last', 'columns_space_invalid');
                } else {
                    foreach ($spaces as $k => $gap) {
                        if (!Schema::isFiniteNumber($gap) || $gap < 0) {
                            $bad("{$path}.spaces[{$k}]", 'a column gap is a number of points, 0 or more', 'columns_space_invalid');

                            break;
                        }
                    }
                }
            }
        }
        if ($widths !== null) {
            if (!is_array($widths) || !array_is_list($widths) || count($widths) !== $count) {
                $bad("{$path}.widths", "columns widths must list {$count} widths, one per column", 'columns_width_invalid');
            } else {
                foreach ($widths as $k => $w) {
                    if (!Schema::isFiniteNumber($w) || $w < Schema::MIN_COLUMN_WIDTH) {
                        $bad("{$path}.widths[{$k}]", 'a column width is a number of points, at least ' . Schema::MIN_COLUMN_WIDTH, 'columns_width_invalid');

                        break;
                    }
                }
            }
        }
        if ($view !== null && count($errors) === $before && !Schema::columnsFit($columns, Schema::textTwips($view))) {
            $bad($path, self::tooWide($count, Schema::textWidth($view)), 'columns_too_wide');
        }
    }

    private static function tooWide(int $count, float $textWidth): string
    {
        return "{$count} columns and their gaps do not fit a text width of " . round($textWidth, 2) . 'pt with every column at least ' . Schema::MIN_COLUMN_WIDTH . 'pt';
    }

    /**
     * Columns a stretch takes from before its break are checked against ITS page,
     * which may be narrower: landscape widths carried onto a portrait page.
     *
     * @param  array{doc: array<string, mixed>, break: ?int}  $stretch
     * @param  array<string, mixed>  $doc
     * @param  list<array{path: string, message: string, code?: string}>  $errors
     */
    private function validateInheritedColumns(array $stretch, array $doc, array &$errors): void
    {
        $at = $stretch['break'];
        if ($at === null) {
            return;
        }
        $own = $doc['blocks'][$at]['page'] ?? null;
        $columns = $stretch['doc']['page']['columns'] ?? null;
        if (!is_array($own) || array_key_exists('columns', $own) || !is_array($columns)) {
            return;
        }
        $probe = [];
        $this->validateColumns($columns, null, 'x', $probe);
        if ($probe !== []) {
            return; // its own page reports what is wrong with it
        }
        if (!Schema::columnsFit($columns, Schema::textTwips($stretch['doc']))) {
            $errors[] = self::error("blocks[{$at}].page.columns", 'the columns this break carries on from before it: ' . self::tooWide(Schema::columnCount($columns), Schema::textWidth($stretch['doc'])) . '; set columns on this break') + ['code' => 'columns_too_wide'];
        }
    }

    /**
     * A column break: top level of the body only (Word breaks a column of the
     * section, not of a quote or a cell), in a stretch that has columns.
     *
     * @param  list<array{path: string, message: string, code?: string}>  $errors
     */
    private function validateColumnBreak(string $path, array &$errors): void
    {
        if ($this->context !== 'body' || preg_match('/^blocks\[(\d+)\]$/', $path, $m) !== 1) {
            $errors[] = self::error("{$path}.type", 'a columnBreak goes at the top level of the body, not in a quote or a table cell') + ['code' => 'column_break_nested'];

            return;
        }
        if (($this->columnsAt[(int) $m[1]] ?? 1) < 2) {
            $errors[] = self::error("{$path}.type", 'a columnBreak needs columns: this stretch has one; set page.columns ({"count": 2}) or remove the break') + ['code' => 'column_break_outside_columns'];
        }
    }

    /**
     * `meta` (0.16.0): an object whose `author` is text. The title is the
     * top-level `title`, not `meta.title` -- one slot for dc:title, so the two
     * cannot disagree; repair moves a `meta.title` there.
     *
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateMeta(mixed $meta, array &$errors): void
    {
        if (!is_array($meta) || ($meta !== [] && array_is_list($meta))) {
            $errors[] = self::error('meta', 'meta must be an object ({author?})');

            return;
        }
        if (array_key_exists('author', $meta) && !is_string($meta['author'])) {
            $errors[] = self::error('meta.author', 'meta author must be text (docProps/core.xml dc:creator)');
        }
        if (array_key_exists('title', $meta)) {
            $errors[] = self::error('meta.title', 'the document title is the top-level "title", not meta.title');
        }
    }

    /**
     * A `{blocks}` header or footer (last-word#6): never mixed with the slot
     * form, the body's block rules for every block, nothing
     * {@see Schema::BAND_REFUSED_TYPES} at any depth, and every image's BYTES
     * checked the way a template letterhead's media are -- PNG or JPEG matching
     * the declared type by its leading bytes, at most
     * {@see TemplateSection::MEDIA_LIMIT} each and
     * {@see TemplateSection::MEDIA_TOTAL_LIMIT} across every header and footer,
     * where an image shown more than once counts once.
     *
     * @param  array<string, mixed>  $band
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBlocksBand(array $band, string $kind, string $at, array &$errors): void
    {
        $mixed = array_values(array_intersect(['left', 'center', 'right', 'size', 'color'], array_keys($band)));
        if ($mixed !== []) {
            $errors[] = self::error("{$at}.{$kind}", "page {$kind} is either {left, center, right, size, color} or {blocks}, never both (found blocks with " . implode(', ', $mixed) . ')');
        }
        $blocks = $band['blocks'];
        if (!is_array($blocks) || !array_is_list($blocks)) {
            $errors[] = self::error("{$at}.{$kind}.blocks", "page {$kind} blocks must be a list of block objects");

            return;
        }
        $path = "{$at}.{$kind}.blocks";
        [$outer, $this->context] = [$this->context, 'band'];
        try {
            foreach ($blocks as $i => $block) {
                if (is_array($block) && in_array($block['type'] ?? null, Schema::BAND_REFUSED_TYPES, true)) {
                    continue; // refused below; its own rules are beside the point
                }
                $this->validateBlock($block, "{$path}[{$i}]", $errors);
            }
        } finally {
            $this->context = $outer;
        }
        $this->validateBandContent($blocks, $path, $errors);
    }

    /**
     * @param  list<mixed>  $blocks
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBandContent(array $blocks, string $path, array &$errors): void
    {
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $at = "{$path}[{$i}]";
            $type = $block['type'] ?? null;
            if (in_array($type, Schema::BAND_REFUSED_TYPES, true)) {
                $errors[] = self::error("{$at}.type", "a header or footer cannot hold a {$type} block");

                continue;
            }
            if ($type === 'image' && is_string($block['src'] ?? null)) {
                $error = $this->bandImageError($block['src']);
                if ($error !== null) {
                    $errors[] = self::error("{$at}.src", $error);
                }
            }
            if ($type === 'quote' && is_array($block['blocks'] ?? null)) {
                $this->validateBandContent($block['blocks'], "{$at}.blocks", $errors);
            }
            if ($type === 'table' && is_array($block['rows'] ?? null)) {
                foreach ($block['rows'] as $r => $row) {
                    foreach (is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : [] as $c => $cell) {
                        if (is_array($cell) && is_array($cell['blocks'] ?? null)) {
                            $this->validateBandContent($cell['blocks'], "{$at}.rows[{$r}].cells[{$c}].blocks", $errors);
                        }
                    }
                }
            }
        }
    }

    /**
     * What is wrong with a header or footer image's bytes, or null. The total counts
     * each distinct image once, so the one that goes over it is reported once too.
     */
    private function bandImageError(string $src): ?string
    {
        if (array_key_exists($src, $this->bandImageErrors)) {
            return $this->bandImageErrors[$src];
        }
        $this->bandImageErrors[$src] = null;
        if (preg_match('#^data:image/(png|jpe?g);base64,#', $src, $m) !== 1) {
            return null; // refused as an image, or a registered one
        }
        $bytes = base64_decode(substr($src, strlen($m[0])), true);
        if ($bytes === false || !TemplateSection::looksLike($m[1] === 'png' ? 'png' : 'jpeg', $bytes)) {
            return $this->bandImageErrors[$src] = 'a header or footer image must be PNG or JPEG bytes matching its data URL type';
        }
        if (strlen($bytes) > TemplateSection::MEDIA_LIMIT) {
            return $this->bandImageErrors[$src] = 'a header or footer image is over ' . TemplateSection::MEDIA_LIMIT . ' bytes';
        }
        $hash = hash('sha256', $bytes);
        if (!isset($this->bandImages[$hash])) {
            $this->bandImages[$hash] = true;
            $this->bandMedia += strlen($bytes);
            if ($this->bandMedia > TemplateSection::MEDIA_TOTAL_LIMIT) {
                return 'header and footer images together are over ' . TemplateSection::MEDIA_TOTAL_LIMIT . ' bytes';
            }
        }

        return null;
    }

    /**
     * `page.background` and `page.border`, with fine-print's rules: hex
     * colours, a known style, a positive width, a non-negative inset, and a
     * frame that leaves room inside it on both axes.
     *
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>  $view
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validatePageDecoration(array $page, array $view, string $at, array &$errors): void
    {
        $this->validateHex($page['background'] ?? null, "{$at}.background", 'page background', $errors);
        if (!isset($page['border'])) {
            return;
        }
        $border = $page['border'];
        if (!is_array($border) || ($border !== [] && array_is_list($border))) {
            $errors[] = self::error("{$at}.border", 'page border must be an object ({style?, width?, color?, inset?})');

            return;
        }
        $before = count($errors);
        $this->validateEnum($border['style'] ?? null, "{$at}.border.style", 'page border style', self::BORDER_STYLES, $errors);
        $this->validateFrameNumber($border['width'] ?? null, "{$at}.border.width", 'page border width', true, $errors);
        $this->validateHex($border['color'] ?? null, "{$at}.border.color", 'page border color', $errors);
        $this->validateFrameNumber($border['inset'] ?? null, "{$at}.border.inset", 'page border inset', false, $errors);
        $frame = Schema::pageFrame($view);
        if (count($errors) === $before && $frame !== null) {
            [$w, $h] = Schema::pageSize($view);
            if (2 * ($frame['inset'] + $frame['width']) >= min($w, $h)) {
                $errors[] = self::error("{$at}.border", 'page border inset + width must leave room inside the frame on both axes');
            }
        }
    }

    /** @param  list<array{path: string, message: string}>  $errors */
    private function validateFrameNumber(mixed $value, string $path, string $label, bool $positive, array &$errors): void
    {
        if ($value === null) {
            return;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            $errors[] = self::error($path, "{$label} must be a number of points");
        } elseif ($positive && $value <= 0) {
            $errors[] = self::error($path, "{$label} must be greater than zero");
        } elseif (!$positive && $value < 0) {
            $errors[] = self::error($path, "{$label} must not be negative");
        } elseif (abs((float) $value) > 10000) {
            $errors[] = self::error($path, "{$label} is out of range");
        }
    }

    /**
     * @param  list<mixed>  $blocks
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBlocks(array $blocks, string $path, array &$errors): void
    {
        foreach ($blocks as $i => $block) {
            $this->validateBlock($block, "{$path}[{$i}]", $errors);
        }
    }

    /**
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBlock(mixed $block, string $path, array &$errors): void
    {
        if (!is_array($block)) {
            $errors[] = self::error($path, 'block must be an object, got ' . get_debug_type($block));

            return;
        }
        $type = $block['type'] ?? null;
        if (!is_string($type)) {
            $errors[] = self::error("{$path}.type", 'block is missing its "type" discriminator');

            return;
        }
        if ($type === Portable::TYPE) {
            // Portable content from another package: checked closed and against
            // the exchange limits; expanded by validateAndRepair and on write.
            $check = Content::validate($block['content'] ?? null);
            if (!$check['ok']) {
                $errors[] = self::error("{$path}.content", "portable content is invalid: {$check['code']} at \"{$check['path']}\" (fancyContent 1; see the exchange spec)");
            }

            return;
        }
        if (!in_array($type, Schema::BLOCK_TYPES, true)) {
            $errors[] = self::error("{$path}.type", "unknown block type \"{$type}\" (expected one of: " . implode(', ', Schema::BLOCK_TYPES) . ', or portable)');

            return;
        }

        match ($type) {
            'heading' => $this->validateHeading($block, $path, $errors),
            'paragraph' => $this->validateParagraph($block, $path, $errors),
            'list' => $this->validateList($block, $path, $errors),
            'table' => $this->validateTable($block, $path, $errors),
            'code' => $this->validateCode($block, $path, $errors),
            'quote' => $this->validateQuote($block, $path, $errors),
            'image' => $this->validateImage($block, $path, $errors),
            'chart' => $this->validateChart($block, $path, $errors),
            'pageBreak' => $this->validatePageBreak($block, $path, $errors),
            'hr' => null,
            'toc' => $this->validateToc($block, $path, $errors),
            'columnBreak' => $this->validateColumnBreak($path, $errors),
            'shape' => $this->validateShape($block, $path, $errors),
        };
    }

    /**
     * A page break, and what it may carry. A page key sitting on the break itself is
     * a near-miss: ignored, the agent would think it had turned the page. `page` is
     * a page object, on a top-level break, with no background: Word has one page
     * colour per document. The words are fine-print's, and the same bytes in the
     * Node and Python ports.
     *
     * @param  array<string, mixed>  $block
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validatePageBreak(array $block, string $path, array &$errors): void
    {
        foreach (Schema::PAGE_BREAK_NEAR_MISS_KEYS as $key) {
            if (array_key_exists($key, $block)) {
                $errors[] = self::error("{$path}.{$key}", "a pageBreak has no {$key} key; use pageBreak.page");
            }
        }
        if (!isset($block['page'])) {
            return;
        }
        $page = $block['page'];
        if (!Schema::isPageObject($page)) {
            $errors[] = self::error("{$path}.page", 'page on a break must be an object of page settings, {} for a new stretch with nothing changed');

            return;
        }
        $view = $this->stretchAt[$path] ?? null;
        if ($view === null) {
            $errors[] = self::error("{$path}.page", 'page settings go on a top-level page break; a break nested in a quote or a table cell cannot change the page');

            return;
        }
        if (array_key_exists('background', $page)) {
            $errors[] = self::error("{$path}.page.background", 'a document has one page colour: set background on the top-level page, not on a break');
            unset($page['background']);
        }
        if (array_key_exists('start', $page)) {
            $start = $page['start'];
            if (!is_string($start) || !in_array($start, Schema::SECTION_STARTS, true)) {
                $errors[] = self::error("{$path}.page.start", 'start is "nextPage" (a new page, the default) or "continuous" (the same page, to change columns there)') + ['code' => 'section_start_invalid'];
            } elseif ($start === 'continuous') {
                $other = array_values(array_diff(array_intersect(array_map('strval', array_keys($page)), Schema::PAGE_BREAK_NEAR_MISS_KEYS), Schema::CONTINUOUS_KEYS));
                if ($other !== []) {
                    // Named only when they are page keys: anything else is the document's own string.
                    $named = array_values(array_intersect($other, Schema::PAGE_BREAK_NEAR_MISS_KEYS));
                    $what = $named !== [] ? implode(', ', $named) : 'other keys';
                    $errors[] = self::error("{$path}.page", "a continuous break changes only columns; {$what} need a new page: drop start, or move them to a break of their own") + ['code' => 'section_continuous_invalid'];
                }
            }
        }
        $this->validatePage($page, $view, "{$path}.page", $errors);
    }

    /**
     * A chart block. Everything {@see Chart::spec()} needs to draw is checked
     * here, so a valid chart is always a drawable one: the writer's fallback text
     * is for unvalidated input, never for an agent's document.
     *
     * @param  array<string, mixed>  $block
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateChart(array $block, string $path, array &$errors): void
    {
        foreach (['widthPx', 'heightPx'] as $dim) {
            $value = $block[$dim] ?? null;
            if ($value !== null && !Schema::isPositive($value)) {
                $errors[] = self::error("{$path}.{$dim}", "{$dim} must be a positive number of px when present");
            }
        }
        $width = $block['width'] ?? null;
        if ($width !== null && (!Schema::isPositive($width) || $width > 100)) {
            $errors[] = self::error("{$path}.width", 'chart width must be a percentage of the text column, above 0 and at most 100');
        }
        if (isset($block['numberFormat']) && (!is_string($block['numberFormat']) || $block['numberFormat'] === '')) {
            $errors[] = self::error("{$path}.numberFormat", 'numberFormat must be an Excel number format string, e.g. "#,##0" or "0.0%"');
        }
        if (isset($block['alt']) && !is_string($block['alt'])) {
            $errors[] = self::error("{$path}.alt", 'alt must be a string when present');
        }

        $option = $block['option'] ?? null;
        if (!is_array($option) || ($option !== [] && array_is_list($option))) {
            $errors[] = self::error("{$path}.option", 'chart requires an "option" object: an Apache ECharts option, e.g. {"xAxis": {"type": "category", "data": ["Q1", "Q2"]}, "yAxis": {"type": "value"}, "series": [{"type": "bar", "name": "Revenue", "data": [120, 135]}]}');

            return;
        }
        $optPath = "{$path}.option";

        $series = $option['series'] ?? null;
        if (is_array($series) && $series !== [] && !array_is_list($series)) {
            $series = [$series];
        }
        if (!is_array($series) || $series === []) {
            $errors[] = self::error("{$optPath}.series", 'chart option requires "series": a list of {type, name, data} objects');

            return;
        }

        $supported = implode(', ', Chart::SUPPORTED_TYPES);
        $kind = null;
        foreach ($series as $i => $one) {
            $serPath = "{$optPath}.series[{$i}]";
            if (!is_array($one) || ($one !== [] && array_is_list($one))) {
                $errors[] = self::error($serPath, 'a series must be an object ({type, name, data})');

                continue;
            }
            $type = $one['type'] ?? 'bar';
            if (!is_string($type) || !in_array($type, Chart::SUPPORTED_TYPES, true)) {
                $errors[] = self::error("{$serPath}.type", "series type must be one of: {$supported} (a document chart cannot draw " . (is_string($type) ? "\"{$type}\"" : 'that') . ')');

                continue;
            }
            if ($kind === null) {
                $kind = $type;
            } elseif ($type !== $kind) {
                $errors[] = self::error("{$serPath}.type", "every series in a chart must be the same type: this one is \"{$type}\", the first is \"{$kind}\"");
            }
            if (isset($one['name']) && !is_string($one['name']) && !Schema::isFiniteNumber($one['name'])) {
                $errors[] = self::error("{$serPath}.name", 'series name must be a string');
            }
            $this->validateHex(is_array($one['itemStyle'] ?? null) ? ($one['itemStyle']['color'] ?? null) : null, "{$serPath}.itemStyle.color", 'series colour', $errors);

            $data = $one['data'] ?? null;
            if (!is_array($data) || ($data !== [] && !array_is_list($data))) {
                $hint = isset($one['values']) ? ' (ECharts calls it "data", not "values")' : '';
                $errors[] = self::error("{$serPath}.data", 'series requires a "data" list of numbers' . $hint);

                continue;
            }
            foreach ($data as $p => $point) {
                if (Chart::pointValue($point) === null) {
                    $errors[] = self::error("{$serPath}.data[{$p}]", $type === 'pie'
                        ? 'a pie point must be {"name": string, "value": number}'
                        : 'a point must be a number, or {"value": number}');

                    continue;
                }
                if (is_array($point)) {
                    $this->validateHex(is_array($point['itemStyle'] ?? null) ? ($point['itemStyle']['color'] ?? null) : null, "{$serPath}.data[{$p}].itemStyle.color", 'point colour', $errors);
                }
            }
        }
        if ($kind === 'pie' && count($series) > 1) {
            $errors[] = self::error("{$optPath}.series", 'a pie chart takes exactly one series');
        }

        foreach (['xAxis', 'yAxis'] as $key) {
            $axis = $option[$key] ?? null;
            if ($axis === null) {
                continue;
            }
            if (is_array($axis) && $axis !== [] && array_is_list($axis)) {
                $axis = $axis[0];
            }
            if (!is_array($axis)) {
                $errors[] = self::error("{$optPath}.{$key}", "{$key} must be an object ({type, data, name})");

                continue;
            }
            $this->validateEnum($axis['type'] ?? null, "{$optPath}.{$key}.type", "{$key} type", ['category', 'value'], $errors);
            if (isset($axis['data']) && (!is_array($axis['data']) || ($axis['data'] !== [] && !array_is_list($axis['data'])))) {
                $errors[] = self::error("{$optPath}.{$key}.data", "{$key}.data must be a list of category labels");
            } else {
                foreach ($axis['data'] ?? [] as $n => $label) {
                    if (is_float($label) && !is_finite($label)) {
                        $errors[] = self::error("{$optPath}.{$key}.data[{$n}]", 'a category label that is a number must be a finite one');
                    }
                }
            }
            if (isset($axis['name']) && !is_string($axis['name'])) {
                $errors[] = self::error("{$optPath}.{$key}.name", "{$key}.name (the axis title) must be a string");
            }
        }

        if (isset($option['color'])) {
            if (!is_array($option['color']) || ($option['color'] !== [] && !array_is_list($option['color']))) {
                $errors[] = self::error("{$optPath}.color", 'option.color must be a list of #RRGGBB colours');
            } else {
                foreach ($option['color'] as $c => $color) {
                    $this->validateHex($color, "{$optPath}.color[{$c}]", 'palette colour', $errors);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $block */
    private function validateHeading(array $block, string $path, array &$errors): void
    {
        $level = $block['level'] ?? null;
        if (!is_int($level) && !(is_float($level) && floor($level) === $level)) {
            $errors[] = self::error("{$path}.level", 'heading requires an integer "level" (1-' . Schema::MAX_HEADING_LEVEL . ')');
        } elseif ($level < 1 || $level > Schema::MAX_HEADING_LEVEL) {
            $errors[] = self::error("{$path}.level", "heading level {$level} is out of range 1-" . Schema::MAX_HEADING_LEVEL);
        }
        $this->validateRuns($block['runs'] ?? null, "{$path}.runs", $errors);
        // A heading is a paragraph and takes the same properties — before
        // this, a section label that needed spacing had to be a bold paragraph
        // impersonating one, and so appeared in no navigation pane.
        $this->validateParagraphProps($block, $path, $errors);
    }

    /** @param  array<string, mixed>  $block */
    private function validateParagraph(array $block, string $path, array &$errors): void
    {
        $this->validateRuns($block['runs'] ?? null, "{$path}.runs", $errors);
        $this->validateParagraphProps($block, $path, $errors);
    }

    /**
     * The properties every paragraph-shaped block accepts — `paragraph`,
     * `heading` and a list item alike.
     *
     * @param  array<string, mixed>  $block
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateParagraphProps(array $block, string $path, array &$errors): void
    {
        if (isset($block['align']) && !in_array($block['align'], Schema::ALIGNMENTS, true)) {
            $errors[] = self::error("{$path}.align", 'align must be one of: ' . implode(', ', Schema::ALIGNMENTS));
        }
        $this->validateNumber($block['spaceBefore'] ?? null, "{$path}.spaceBefore", 'spaceBefore', $errors);
        $this->validateNumber($block['spaceAfter'] ?? null, "{$path}.spaceAfter", 'spaceAfter', $errors);
        $this->validateNumber($block['lineHeight'] ?? null, "{$path}.lineHeight", 'lineHeight (a multiple of single spacing)', $errors, true);
        $this->validateNumber($block['indentLeft'] ?? null, "{$path}.indentLeft", 'indentLeft', $errors);
        $this->validateNumber($block['indentRight'] ?? null, "{$path}.indentRight", 'indentRight', $errors);
        if (isset($block['keepNext']) && !is_bool($block['keepNext'])) {
            $errors[] = self::error("{$path}.keepNext", 'keepNext must be a boolean');
        }
        $this->validateHex($block['shading'] ?? null, "{$path}.shading", 'shading', $errors);
        $this->validateBorders($block['borders'] ?? null, "{$path}.borders", 'borders', self::BOX_EDGES, $errors);
    }

    /**
     * A finite number of points, or absent.
     *
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateNumber(mixed $value, string $path, string $label, array &$errors, bool $positive = false): void
    {
        if ($value === null) {
            return;
        }
        if (!Schema::isFiniteNumber($value)) {
            $errors[] = self::error($path, "{$label} must be a number of points");

            return;
        }
        if ($positive && $value <= 0) {
            $errors[] = self::error($path, "{$label} must be greater than zero");
        }
    }

    /** @param  list<array{path: string, message: string}>  $errors */
    private function validateHex(mixed $value, string $path, string $label, array &$errors): void
    {
        if ($value !== null && (!is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $value) !== 1)) {
            $errors[] = self::error($path, "{$label} must be a #RRGGBB hex string");
        }
    }

    /**
     * @param  list<string>  $allowed
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateEnum(mixed $value, string $path, string $label, array $allowed, array &$errors): void
    {
        if ($value !== null && !in_array($value, $allowed, true)) {
            $errors[] = self::error($path, "{$label} must be one of: " . implode(', ', $allowed));
        }
    }

    /** @param  list<array{path: string, message: string}>  $errors */
    private function validateSides(mixed $value, string $path, string $label, array &$errors): void
    {
        if ($value === null) {
            return;
        }
        if (!is_array($value)) {
            $errors[] = self::error($path, "{$label} must be an object of sides in points");

            return;
        }
        foreach (self::BOX_EDGES as $side) {
            $this->validateNumber($value[$side] ?? null, "{$path}.{$side}", $side, $errors);
        }
    }

    /**
     * @param  list<string>  $edges
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBorders(mixed $value, string $path, string $label, array $edges, array &$errors): void
    {
        if ($value === null) {
            return;
        }
        if (!is_array($value)) {
            $errors[] = self::error($path, "{$label} must be an object keyed by edge");

            return;
        }
        foreach ($edges as $edge) {
            $border = $value[$edge] ?? null;
            if ($border === null) {
                continue;
            }
            $edgePath = "{$path}.{$edge}";
            if (!is_array($border)) {
                $errors[] = self::error($edgePath, 'a border must be an object ({style?, width?, color?})');

                continue;
            }
            $this->validateEnum($border['style'] ?? null, "{$edgePath}.style", 'border style', self::BORDER_STYLES, $errors);
            $this->validateNumber($border['width'] ?? null, "{$edgePath}.width", 'border width', $errors, true);
            $this->validateHex($border['color'] ?? null, "{$edgePath}.color", 'border color', $errors);
        }
    }

    /** @param  array<string, mixed>  $block */
    private function validateList(array $block, string $path, array &$errors): void
    {
        $items = $block['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            $errors[] = self::error("{$path}.items", 'list requires an "items" array');

            return;
        }
        $this->validateListItems($items, "{$path}.items", $errors);
    }

    /**
     * @param  list<mixed>  $items
     */
    private function validateListItems(array $items, string $path, array &$errors, int $depth = 0): void
    {
        foreach ($items as $i => $item) {
            $itemPath = "{$path}[{$i}]";
            if (!is_array($item)) {
                $errors[] = self::error($itemPath, 'list item must be an object with "runs"');

                continue;
            }
            $this->validateRuns($item['runs'] ?? null, "{$itemPath}.runs", $errors);
            $this->validateParagraphProps($item, $itemPath, $errors);
            if (isset($item['children'])) {
                if (!is_array($item['children']) || !array_is_list($item['children'])) {
                    $errors[] = self::error("{$itemPath}.children", 'children must be a list of list items');
                } else {
                    $this->validateListItems($item['children'], "{$itemPath}.children", $errors, $depth + 1);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $block */
    private function validateTable(array $block, string $path, array &$errors): void
    {
        $this->validateEnum($block['align'] ?? null, "{$path}.align", 'table align', ['left', 'center', 'right'], $errors);
        $this->validateBorders($block['borders'] ?? null, "{$path}.borders", 'table borders', self::TABLE_EDGES, $errors);
        $this->validateSides($block['cellPadding'] ?? null, "{$path}.cellPadding", 'table cellPadding', $errors);

        $width = $block['width'] ?? null;
        if ($width !== null && (!Schema::isPositive($width) || $width > 100)) {
            $errors[] = self::error("{$path}.width", 'table width must be a percentage of the text column, above 0 and at most 100');
        }

        $widths = $block['widths'] ?? null;
        if ($widths !== null) {
            if (!is_array($widths) || !array_is_list($widths) || $widths === []) {
                $errors[] = self::error("{$path}.widths", 'table widths must be a non-empty array of relative column weights');
            } else {
                foreach ($widths as $i => $w) {
                    if (!Schema::isFiniteNumber($w) || $w < 0) {
                        $errors[] = self::error("{$path}.widths[{$i}]", 'a column weight must be a non-negative number');
                    }
                }
            }
        }

        $rows = $block['rows'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            $errors[] = self::error("{$path}.rows", 'table requires a "rows" array');

            return;
        }
        foreach ($rows as $r => $row) {
            $rowPath = "{$path}.rows[{$r}]";
            if (!is_array($row) || !is_array($row['cells'] ?? null) || !array_is_list($row['cells'])) {
                $errors[] = self::error("{$rowPath}.cells", 'table row requires a "cells" array');

                continue;
            }
            foreach ($row['cells'] as $c => $cell) {
                $cellPath = "{$rowPath}.cells[{$c}]";
                if (!is_array($cell) || !is_array($cell['blocks'] ?? null) || !array_is_list($cell['blocks'])) {
                    $errors[] = self::error("{$cellPath}.blocks", 'table cell requires a "blocks" array');

                    continue;
                }
                $this->validateHex($cell['shading'] ?? null, "{$cellPath}.shading", 'cell shading', $errors);
                $this->validateBorders($cell['borders'] ?? null, "{$cellPath}.borders", 'cell borders', self::BOX_EDGES, $errors);
                $this->validateSides($cell['padding'] ?? null, "{$cellPath}.padding", 'cell padding', $errors);
                $this->validateEnum($cell['valign'] ?? null, "{$cellPath}.valign", 'cell valign', ['top', 'center', 'bottom'], $errors);
                foreach (['colSpan', 'rowSpan'] as $span) {
                    $value = $cell[$span] ?? null;
                    if ($value !== null && (!is_int($value) || $value < 1)) {
                        $errors[] = self::error("{$cellPath}.{$span}", "{$span} must be an integer of 1 or more");
                    } elseif ($span === 'colSpan' && $value !== null && $value > Schema::MAX_COL_SPAN) {
                        $errors[] = self::error("{$cellPath}.colSpan", 'colSpan must be at most '.Schema::MAX_COL_SPAN);
                    }
                }
                $this->validateBlocks($cell['blocks'], "{$cellPath}.blocks", $errors);
            }
        }
    }

    /** @param  array<string, mixed>  $block */
    private function validateCode(array $block, string $path, array &$errors): void
    {
        if (!is_string($block['text'] ?? null)) {
            $errors[] = self::error("{$path}.text", 'code block requires a string "text"');
        }
        if (isset($block['language']) && !is_string($block['language'])) {
            $errors[] = self::error("{$path}.language", 'code language must be a string when present');
        }
    }

    /** @param  array<string, mixed>  $block */
    private function validateQuote(array $block, string $path, array &$errors): void
    {
        $blocks = $block['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            $errors[] = self::error("{$path}.blocks", 'quote requires a "blocks" array');

            return;
        }
        $this->validateBlocks($blocks, "{$path}.blocks", $errors);
    }

    /** @param  array<string, mixed>  $block */
    private function validateImage(array $block, string $path, array &$errors): void
    {
        $src = $block['src'] ?? null;
        if (!is_string($src)) {
            $errors[] = self::error("{$path}.src", 'image requires a string "src" data URL');
        } elseif (str_starts_with($src, NamedImages::PREFIX)) {
            // A registered image, by name (CC-fancy-0039); resolved at write time.
            $name = substr($src, strlen(NamedImages::PREFIX));
            if (!in_array($name, $this->imageNames, true)) {
                $errors[] = NamedImages::unknownError("{$path}.src", $name, $this->imageNames);
            }
        } elseif (preg_match('#^data:image/(png|jpe?g);base64,#', $src) !== 1) {
            $errors[] = self::error("{$path}.src", 'image src must be a PNG or JPEG data URL (data:image/png;base64,… or data:image/jpeg;base64,…)');
        }
        foreach (['widthPx', 'heightPx'] as $dim) {
            if (isset($block[$dim]) && !Schema::isPositive($block[$dim], true)) {
                $errors[] = self::error("{$path}.{$dim}", "{$dim} must be a positive number when present");
            }
        }
        if (isset($block['alt']) && !is_string($block['alt'])) {
            $errors[] = self::error("{$path}.alt", 'alt must be a string when present');
        }
    }

    /**
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateRuns(mixed $runs, string $path, array &$errors): void
    {
        if (!is_array($runs) || !array_is_list($runs)) {
            $errors[] = self::error($path, 'missing "runs" (array of {text, …} run objects)');

            return;
        }
        foreach ($runs as $i => $run) {
            $runPath = "{$path}[{$i}]";
            if (!is_array($run)) {
                $errors[] = self::error($runPath, 'run must be an object with "text", got ' . get_debug_type($run));

                continue;
            }
            if (!is_string($run['text'] ?? null)) {
                $errors[] = self::error("{$runPath}.text", array_key_exists('footnote', $run)
                    ? 'a footnote run requires "text": "" (Word numbers the mark)'
                    : 'run requires a string "text"');
            }
            if (array_key_exists('bookmark', $run)) {
                $this->validateBookmark($run, $runPath, $errors);
            }
            if (array_key_exists('field', $run)) {
                if (array_key_exists('footnote', $run)) {
                    $errors[] = self::error("{$runPath}.field", 'a footnote mark cannot carry a field; put it on a run of its own');
                } elseif ($this->context === 'band') {
                    $errors[] = self::error("{$runPath}.field", 'in a header or footer write the token in the text ("Page {page}"); field is for body text');
                } elseif (!Schema::isFieldToken($run['field'])) {
                    $errors[] = self::error("{$runPath}.field", 'field must be exactly one field token: {page}, {pages}, {section}, {sectionpages}, {author}, {title}, {filename}, {date}, {time}, {date:FORMAT} or {time:FORMAT}');
                }
            }
            if (array_key_exists('footnote', $run)) {
                $this->validateFootnote($run, $runPath, $errors);
            }
            foreach (Schema::RUN_FLAGS as $flag) {
                if (isset($run[$flag]) && !is_bool($run[$flag])) {
                    $errors[] = self::error("{$runPath}.{$flag}", "run flag \"{$flag}\" must be a boolean");
                }
            }
            if (isset($run['link']) && !is_string($run['link'])) {
                $errors[] = self::error("{$runPath}.link", 'run link must be a string URL');
            }
            foreach (['color', 'highlight'] as $colorKey) {
                if (isset($run[$colorKey]) && (!is_string($run[$colorKey]) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $run[$colorKey]) !== 1)) {
                    $errors[] = self::error("{$runPath}.{$colorKey}", "run {$colorKey} must be a #RRGGBB hex string");
                }
            }
            if (isset($run['font']) && !is_string($run['font'])) {
                $errors[] = self::error("{$runPath}.font", 'run font must be a font family name');
            }
            $this->validateNumber($run['size'] ?? null, "{$runPath}.size", 'run size', $errors, true);
            $this->validateNumber($run['letterSpacing'] ?? null, "{$runPath}.letterSpacing", 'run letterSpacing', $errors);
        }
    }

    /**
     * A run's `bookmark`: a name ({@see Schema::BOOKMARK_NAME}), not reserved, on
     * a run of body text. Uniqueness is the document's, checked once it is all seen.
     *
     * @param  array<string, mixed>  $run
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateBookmark(array $run, string $runPath, array &$errors): void
    {
        if ($this->context === 'textbox') {
            return; // refused with the text box's content ({@see Shapes::validateContent()})
        }
        $at = "{$runPath}.bookmark";
        $name = $run['bookmark'];
        if (array_key_exists('footnote', $run)) {
            $errors[] = self::error($at, 'a footnote mark cannot carry a bookmark; put it on the run before it');
        } elseif ($this->context === 'band') {
            $errors[] = self::error($at, 'a bookmark goes in the body, not in a header or footer');
        } elseif ($this->context === 'footnote') {
            $errors[] = self::error($at, 'a bookmark goes in the body, not in a footnote');
        } elseif (!Schema::isBookmarkName($name)) {
            $errors[] = self::error($at, 'a bookmark name is a letter, then letters, digits or _, at most 40 characters');
        } elseif (str_starts_with($name, Schema::BOOKMARK_RESERVED_PREFIX)) {
            $errors[] = self::error($at, 'bookmark names starting ' . Schema::BOOKMARK_RESERVED_PREFIX . ' are reserved');
        }
    }

    /**
     * A footnote run: `{"text": "", "footnote": {"blocks": [...]}}`, in the body
     * only, its blocks the body's rules less {@see Schema::FOOTNOTE_REFUSED_TYPES}
     * at any depth.
     *
     * @param  array<string, mixed>  $run
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateFootnote(array $run, string $runPath, array &$errors): void
    {
        $at = "{$runPath}.footnote";
        if ($this->context === 'textbox') {
            return; // refused with the text box's content ({@see Shapes::validateContent()})
        }
        if ($this->context === 'band') {
            $errors[] = self::error($at, 'a header or footer cannot hold a footnote');

            return;
        }
        if ($this->context === 'footnote') {
            $errors[] = self::error($at, 'a footnote cannot hold a footnote');

            return;
        }
        if (is_string($run['text'] ?? null) && $run['text'] !== '') {
            $errors[] = self::error("{$runPath}.text", 'a footnote run\'s text must be "": Word numbers the mark. Put the text it follows in the run before it');
        }
        $note = $run['footnote'];
        if (!is_array($note) || ($note !== [] && array_is_list($note))) {
            $errors[] = self::error($at, 'footnote must be an object: {"blocks": [{"type": "paragraph", "runs": [{"text": "..."}]}]}');

            return;
        }
        $blocks = $note['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks) || $blocks === []) {
            $errors[] = self::error("{$at}.blocks", 'footnote requires "blocks": a non-empty list of blocks, e.g. [{"type": "paragraph", "runs": [{"text": "Source: ..."}]}]');

            return;
        }

        [$outer, $this->context] = [$this->context, 'footnote'];
        try {
            foreach ($blocks as $i => $block) {
                if (is_array($block) && in_array($block['type'] ?? null, Schema::FOOTNOTE_REFUSED_TYPES, true)) {
                    continue; // refused below
                }
                $this->validateBlock($block, "{$at}.blocks[{$i}]", $errors);
            }
        } finally {
            $this->context = $outer;
        }
        $this->refuseInFootnote($blocks, "{$at}.blocks", $errors);
    }

    /**
     * A shape or text box: its own keys ({@see Shapes::validateOwn()}), then its
     * blocks under the body's rules less what a text box refuses. A shape in a
     * header, footer or footnote is refused by type there, and one inside a text
     * box is `shape_nested`.
     *
     * @param  array<string, mixed>  $block
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateShape(array $block, string $path, array &$errors): void
    {
        if ($this->context === 'band' || $this->context === 'footnote') {
            return; // refused by type where it sits
        }
        if ($this->context === 'textbox') {
            $errors[] = ['path' => $path, 'message' => 'a text box cannot hold another shape or text box; put it beside this one', 'code' => 'shape_nested'];

            return;
        }
        array_push($errors, ...Shapes::validateOwn($block, $path));
        $blocks = $block['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return;
        }
        [$outer, $this->context] = [$this->context, 'textbox'];
        try {
            foreach ($blocks as $i => $child) {
                if (is_array($child) && in_array($child['type'] ?? null, Shapes::TEXTBOX_REFUSED_TYPES, true)) {
                    continue; // refused below
                }
                $this->validateBlock($child, "{$path}.blocks[{$i}]", $errors);
            }
        } finally {
            $this->context = $outer;
        }
        array_push($errors, ...Shapes::validateContent($blocks, "{$path}.blocks"));
    }

    /**
     * @param  list<mixed>  $blocks
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function refuseInFootnote(array $blocks, string $path, array &$errors): void
    {
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $at = "{$path}[{$i}]";
            $type = $block['type'] ?? null;
            if (in_array($type, Schema::FOOTNOTE_REFUSED_TYPES, true)) {
                $errors[] = self::error("{$at}.type", "a footnote cannot hold a {$type} block");

                continue;
            }
            if ($type === 'quote' && is_array($block['blocks'] ?? null)) {
                $this->refuseInFootnote($block['blocks'], "{$at}.blocks", $errors);
            }
            if ($type === 'table' && is_array($block['rows'] ?? null)) {
                foreach ($block['rows'] as $r => $row) {
                    foreach (is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : [] as $c => $cell) {
                        if (is_array($cell) && is_array($cell['blocks'] ?? null)) {
                            $this->refuseInFootnote($cell['blocks'], "{$at}.rows[{$r}].cells[{$c}].blocks", $errors);
                        }
                    }
                }
            }
        }
    }

    /**
     * @return array{path: string, message: string}
     */
    private static function error(string $path, string $message): array
    {
        return ['path' => $path, 'message' => $message];
    }
}
