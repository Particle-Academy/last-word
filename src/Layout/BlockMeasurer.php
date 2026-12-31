<?php

declare(strict_types=1);

namespace LastWord\Layout;

use LastWord\Schema\Styles;

/**
 * Measures blocks the way last-word-ui renders them (`render.tsx` and the
 * measuring copy in `DocViewer.tsx`), in Blink LayoutUnits (1/64 px).
 *
 * Each method mirrors one renderer: the same box model (paragraph borders with
 * 1pt / 4pt padding, border widths snapped to whole px as Blink draws them, cell
 * padding 3/5.4pt, 0.5pt table borders) and the same line boxes. Sizes, spaces,
 * line heights and indents are the writer's own table and the document's `styles`
 * ({@see Styles}). A change to a renderer there needs the same change here; the
 * shared agreement fixtures are what notice when it does not happen.
 *
 * What is NOT exact, and why: text in a font other than Calibri (measured with
 * Carlito's advances, but the browser uses whatever that font is), code
 * (Consolas is not bundled), characters Carlito does not map, and date fields
 * in a band (their text depends on the reader's clock and locale).
 */
final class BlockMeasurer
{
    public const BAND_SIZE = 9.0;

    /** Indents stop at 22 inches, and at the sixth level: the writer defines no more. */
    private const MAX_INDENT = 1584.0;

    private const MAX_LIST_LEVEL = 5;

    /** A rule is an empty line's bottom border: 1pt above it, and its 0.75pt. */
    private const RULE = 1.75;

    private int $nextMark = 0;

    /**
     * @param  array<string, array<string, float>>  $look  {@see look()}
     * @param  array<string, string>|null  $fields  band field values, by token name; null in the body
     */
    public function __construct(
        private readonly Metrics $m,
        private readonly array $look,
        private readonly bool $marks = true,
        private readonly ?array $fields = null,
    ) {}

    /**
     * Every size and space of the document by kind of text, in points and as the file
     * holds them (half-points, twips, 240ths of a line), so what is measured is what is
     * written. Body text's size, which `styles` has no key for, is the `paragraph`'s here.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, array<string, float>>
     */
    public static function look(array $doc): array
    {
        $styles = Styles::effective($doc);
        // The document's size is what a list has when `styles` says nothing.
        $styles['paragraph']['size'] = Styles::effective(['defaultSize' => $doc['defaultSize'] ?? null])['list']['size'];
        $out = [];
        foreach ($styles as $style => $values) {
            foreach ($values as $property => $value) {
                $out[$style][$property] = (float) (Styles::units($property, $value) / Styles::units($property, 1));
            }
        }
        // Items stand against each other until the list has a space of its own.
        $out['list']['touch'] = $styles['list']['spaceBefore'] == 0 && $styles['list']['spaceAfter'] == 0 ? 1.0 : 0.0;

        return $out;
    }

    /**
     * Context: `width` (LayoutUnits of the box the block lays out in), `contentPt`
     * (the column the renderer was told, in points: images and charts are capped at
     * it), `text` (what a plain paragraph is here: `paragraph`, `quote` or `footnote`)
     * and `bold` (a header row's cell, whose own paragraphs and headings are bold).
     *
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     * @param  array{before: ?string, after: ?string}  $near  {@see Neighbours::of()}
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>, rows?: list<array{h: int, marks: array<int, int>}>}
     */
    public function block(array $block, array $ctx, array $near = ['before' => null, 'after' => null]): array
    {
        $body = $this->look['paragraph'];

        return match ($block['type'] ?? null) {
            'paragraph' => $this->paragraph($block, $this->look[$ctx['text']], $ctx['width'], $ctx['bold'], false, $ctx['text'] === 'quote'),
            'heading' => $this->heading($block, $ctx),
            'list' => $this->listLevel($block['items'] ?? [], $ctx['width'], 0, 0.0, $near['before'] !== 'list', $near['after'] !== 'list'),
            'table' => $this->table($block, $ctx),
            'code' => $this->code($block, $ctx, $near),
            // A quote is a style of its own paragraphs, not a box: what else is in it keeps its own.
            'quote' => $this->blocks($block['blocks'] ?? null, ['text' => 'quote', 'bold' => false] + $ctx, $near),
            'image' => $this->standing($this->image($block, $ctx)),
            'chart' => $this->standing($this->chart($block, $ctx)),
            'shape' => $this->standing($this->shape($block)),
            'hr' => $this->standing(Metrics::lu(round($body['size'] * $body['lineHeight'] * Metrics::SINGLE_LINE + self::RULE, 3))),
            default => ['h' => 0, 'lines' => [], 'marks' => []],
        };
    }

    /**
     * What stands in the text without being text is a body paragraph, so it has its space.
     *
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function standing(int $height): array
    {
        $body = $this->look['paragraph'];

        return ['h' => Metrics::lu($body['spaceBefore']) + $height + Metrics::lu($body['spaceAfter']), 'lines' => [], 'marks' => []];
    }

    /**
     * Blocks one under another.
     *
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     * @param  array{before: ?string, after: ?string}  $near
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function blocks(mixed $blocks, array $ctx, array $near = ['before' => null, 'after' => null]): array
    {
        $blocks = is_array($blocks) ? array_values($blocks) : [];
        $beside = Neighbours::of($blocks, $near);
        $h = 0;
        $lines = [];
        $marks = [];
        foreach ($blocks as $i => $block) {
            if (is_array($block)) {
                $this->place($this->block($block, $ctx, $beside[$i]), $h, $lines, $marks);
            }
        }

        return ['h' => $h, 'lines' => $lines, 'marks' => $marks];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function heading(array $block, array $ctx): array
    {
        $level = in_array($block['level'] ?? 1, [1, 2, 3, 4, 5, 6], true) ? $block['level'] ?? 1 : 1;

        return $this->paragraph($block, $this->look['heading' . $level], $ctx['width'], $ctx['bold'], true, false);
    }

    private static function num(mixed $v, float $fallback): float
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) ? (float) $v : $fallback;
    }

    /** A CSS border width in points as Blink draws it: under 1px is 1px, else whole px. */
    public static function borderLu(float $pt): int
    {
        $px = Metrics::px($pt);
        if ($px <= 0) {
            return 0;
        }

        return $px < 1 ? 64 : (int) floor($px + 1e-6) * 64;
    }

    /**
     * The drawn width of one border edge (`borderCss`), LayoutUnits; 0 for none.
     *
     * @param  mixed  $b
     */
    public static function edge($b): int
    {
        if (! is_array($b)) {
            return 0;
        }
        $style = $b['style'] ?? 'single';
        if (! in_array($style, ['single', 'double', 'dashed', 'dotted'], true)) {
            return 0;
        }

        return self::borderLu(max($style === 'double' ? 2.25 : 0.25, self::num($b['width'] ?? null, 0.5)));
    }

    /**
     * A paragraph, a heading or a list item: `spacingStyle` padding around a
     * `paragraphStyle` box. What it says itself wins over `$look`, its style.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, float>  $look
     * @param  bool  $header  its runs are bold for being in a header row
     * @param  bool  $bold  its style is bold
     * @param  bool  $italic  its style is italic
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function paragraph(array $p, array $look, int $width, bool $header, bool $bold, bool $italic): array
    {
        $padTop = Metrics::lu(max(0.0, self::num($p['spaceBefore'] ?? null, $look['spaceBefore'])));
        $padBottom = Metrics::lu(max(0.0, self::num($p['spaceAfter'] ?? null, $look['spaceAfter'])));
        $box = $this->paraBox($p, $look);
        $inner = ($width - $box['ml'] - $box['mr'] - $box['bl'] - $box['br'] - $box['pl'] - $box['pr']) / 64;
        $pieces = $this->pieces($p['runs'] ?? [], $look['size'], $header, $bold, $italic);
        // A line height of zero or less is not written, so the style's stands.
        $own = self::num($p['lineHeight'] ?? null, 0.0);
        $multiple = ($own > 0 ? $own : $look['lineHeight']) * Metrics::SINGLE_LINE;
        $text = LineBreaker::layout($pieces, $inner, $look['size'], $multiple, $this->m);
        $offset = $padTop + $box['bt'] + $box['pt'];

        return [
            'h' => $offset + $text['height'] + $box['pb'] + $box['bb'] + $padBottom,
            'lines' => self::lines($text['lines'], $offset),
            'marks' => array_map(static fn (int $at): int => $offset + $at, $text['marks']),
        ];
    }

    /**
     * Indents, borders and the padding a border brings, LayoutUnits.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, float>  $look
     * @return array{ml: int, mr: int, bt: int, bb: int, bl: int, br: int, pt: int, pb: int, pl: int, pr: int}
     */
    private function paraBox(array $p, array $look): array
    {
        $b = is_array($p['borders'] ?? null) ? $p['borders'] : [];
        $bt = self::edge($b['top'] ?? null);
        $bb = self::edge($b['bottom'] ?? null);
        $bl = self::edge($b['left'] ?? null);
        $br = self::edge($b['right'] ?? null);

        return [
            'ml' => Metrics::lu(self::num($p['indentLeft'] ?? null, $look['indentLeft'] ?? 0.0)),
            'mr' => Metrics::lu(self::num($p['indentRight'] ?? null, $look['indentRight'] ?? 0.0)),
            'bt' => $bt, 'bb' => $bb, 'bl' => $bl, 'br' => $br,
            'pt' => $bt > 0 ? Metrics::lu(1.0) : 0,
            'pb' => $bb > 0 ? Metrics::lu(1.0) : 0,
            'pl' => $bl > 0 ? Metrics::lu(4.0) : 0,
            'pr' => $br > 0 ? Metrics::lu(4.0) : 0,
        ];
    }

    /**
     * Runs as line-breaker pieces: each run's size, weight, slant and letter
     * spacing, its footnote mark (a superscript at 0.65em) after it. `false` on a run
     * turns off what its style or a header row turns on; a mark has only the style's.
     *
     * @return list<array<string, mixed>>
     */
    private function pieces(mixed $runs, float $size, bool $header, bool $bold, bool $italic): array
    {
        $out = [];
        $visible = false;
        foreach (is_array($runs) ? $runs : [] as $run) {
            if (! is_array($run)) {
                continue;
            }
            $text = is_string($run['text'] ?? null) ? $run['text'] : '';
            if ($this->fields !== null) {
                $text = $this->substitute($text);
            }
            if ($text !== '') {
                $visible = true;
                $pt = (is_int($run['size'] ?? null) || is_float($run['size'] ?? null)) && $run['size'] > 0 ? (float) $run['size'] : (! empty($run['code']) ? $this->look['inlineCode']['size'] : $size);
                $ls = (is_int($run['letterSpacing'] ?? null) || is_float($run['letterSpacing'] ?? null)) ? Metrics::px((float) $run['letterSpacing']) : 0.0;
                $out[] = [
                    'text' => $text,
                    'pt' => $pt,
                    'bold' => ! empty($run['bold']) || (($bold || $header) && ($run['bold'] ?? null) !== false),
                    'italic' => ! empty($run['italic']) || ($italic && ($run['italic'] ?? null) !== false),
                    'ls' => $ls,
                    'mono' => ! empty($run['code']),
                    'caps' => ! empty($run['smallCaps']),
                ];
            }
            if ($this->marks && is_array($run['footnote'] ?? null) && is_array($run['footnote']['blocks'] ?? null)) {
                $visible = true;
                $id = ++$this->nextMark;
                $out[] = ['text' => (string) $id, 'pt' => $size * 0.65, 'bold' => $bold, 'italic' => $italic, 'mark' => $id];
            }
        }
        if (! $visible) {
            // An empty paragraph still draws a line (a zero-width space).
            $out[] = ['text' => '', 'pt' => $size];
        }

        return $out;
    }

    /** Band field tokens as text, for measuring (see the class note on dates). */
    private function substitute(string $text): string
    {
        $fields = $this->fields ?? [];

        return (string) preg_replace_callback(
            '/\{(page|pages|section|sectionpages|author|title|filename)\}|\{(date|time)(?::([^{}"\\\\]+))?\}/',
            static function (array $m) use ($fields): string {
                if (($m[1] ?? '') !== '') {
                    return $fields[$m[1]] ?? '';
                }

                return $m[2] === 'time' ? '9:00:00 AM' : '11/1/2026';
            },
            $text,
        );
    }

    /**
     * One level of a list, in a box `$width` wide whose left edge is `$from` points from
     * the column: where the text of the item holding it starts.
     *
     * @param  bool  $first  its first item is the first of a run of items
     * @param  bool  $last  its last item is the last of one
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function listLevel(mixed $items, int $width, int $level, float $from, bool $first, bool $last): array
    {
        $look = $this->look['list'];
        $at = min(self::MAX_INDENT, $look['indentLeft'] * (min($level, self::MAX_LIST_LEVEL) + 1));
        $width -= Metrics::lu(round($at - $from, 3));
        $items = is_array($items) ? array_values($items) : [];
        $h = 0;
        $lines = [];
        $marks = [];
        foreach ($items as $i => $item) {
            $item = is_array($item) ? $item : [];
            $children = is_array($item['children'] ?? null) ? $item['children'] : [];
            $ends = $last && $i === count($items) - 1;
            $left = self::num($item['indentLeft'] ?? null, $at);
            $inner = $width - Metrics::lu(round($left - $at, 3));
            $space = $this->itemSpace($item, $first && $i === 0, $ends && $children === []);
            $this->place($this->paragraph(['indentLeft' => 0] + $item, $space + $look, $inner, false, false, false), $h, $lines, $marks);
            if ($children !== []) {
                $this->place($this->listLevel($children, $inner, $level + 1, $left, false, $ends), $h, $lines, $marks);
            }
        }

        return ['h' => $h, 'lines' => $lines, 'marks' => $marks];
    }

    /**
     * The space its style leaves a list item: none against another item, unless the
     * item or `styles.list` says one.
     *
     * @param  array<string, mixed>  $item
     * @return array{spaceBefore: float, spaceAfter: float}
     */
    private function itemSpace(array $item, bool $first, bool $last): array
    {
        $touch = $this->look['list']['touch'] > 0;
        $look = $this->look[$touch ? 'paragraph' : 'list'];
        $all = ! $touch || is_finite(self::num($item['spaceBefore'] ?? null, INF)) || is_finite(self::num($item['spaceAfter'] ?? null, INF));

        return ['spaceBefore' => $all || $first ? $look['spaceBefore'] : 0.0, 'spaceAfter' => $all || $last ? $look['spaceAfter'] : 0.0];
    }

    /**
     * Where each line's text starts and ends, `$offset` further down.
     *
     * @param  list<array{top: int, height: int, from: int, bottom: int}>  $lines
     * @return list<array{0: int, 1: int}>
     */
    private static function lines(array $lines, int $offset): array
    {
        return array_map(static fn (array $l): array => [$offset + $l['from'], $offset + $l['bottom']], $lines);
    }

    /**
     * Stack a measured piece under what is already there.
     *
     * @param  array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}  $piece
     * @param  list<array{0: int, 1: int}>  $lines
     * @param  array<int, int>  $marks
     */
    private function place(array $piece, int &$h, array &$lines, array &$marks): void
    {
        foreach ($piece['lines'] as [$from, $to]) {
            $lines[] = [$h + $from, $h + $to];
        }
        foreach ($piece['marks'] as $id => $at) {
            $marks[$id] = $h + $at;
        }
        $h += $piece['h'];
    }

    /**
     * Code: monospace, and every line a paragraph of its style, so the space is only
     * round a run of them. Consolas is not bundled, so the wrap is an estimate on its
     * advance; the line height is Carlito's.
     *
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     * @param  array{before: ?string, after: ?string}  $near
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>}
     */
    private function code(array $block, array $ctx, array $near): array
    {
        $text = is_string($block['text'] ?? null) ? $block['text'] : '';
        $look = $this->look['codeBlock'];
        $width = $ctx['width'] - Metrics::lu($look['indentLeft']) - Metrics::lu($look['indentRight']);
        $r = LineBreaker::layout([['text' => $text, 'pt' => $look['size'], 'mono' => true]], $width / 64, $look['size'], $look['lineHeight'] * Metrics::SINGLE_LINE, $this->m);
        $top = $near['before'] === 'code' ? 0 : Metrics::lu($look['spaceBefore']);
        $bottom = $near['after'] === 'code' ? 0 : Metrics::lu($look['spaceAfter']);

        return ['h' => $top + $r['height'] + $bottom, 'lines' => self::lines($r['lines'], $top), 'marks' => []];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     */
    private function image(array $block, array $ctx): int
    {
        $size = ImageSize::resolve(
            is_string($block['src'] ?? null) ? $block['src'] : '',
            $block['widthPx'] ?? null,
            $block['heightPx'] ?? null,
            Metrics::px($ctx['contentPt']),
        );

        return $size['height'] * 64;
    }

    /**
     * A shape: inline, the height of its box, as an image; floating, the empty
     * paragraph it is anchored to, because it is drawn out of the flow. Either
     * way an estimate: `approximate` says so.
     *
     * @param  array<string, mixed>  $block
     */
    private function shape(array $block): int
    {
        if (is_array($block['anchor'] ?? null)) {
            return $this->m->lineBox($this->look['paragraph']['size'], $this->look['paragraph']['lineHeight'] * Metrics::SINGLE_LINE);
        }

        return Metrics::luPx(max(0.0, self::num($block['heightPx'] ?? null, 0.0)));
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     */
    private function chart(array $block, array $ctx): int
    {
        $max = Metrics::px($ctx['contentPt']);
        $pct = (is_int($block['width'] ?? null) || is_float($block['width'] ?? null)) && $block['width'] > 0 ? $max * min(100, (float) $block['width']) / 100 : $max;
        $width = min($max, self::num($block['widthPx'] ?? null, $pct));
        $height = self::num($block['heightPx'] ?? null, $width * 0.6);

        return Metrics::luPx($height);
    }

    // ── Tables ──────────────────────────────────────────────────────────

    /**
     * A table: collapsed borders, fixed column widths from `widths`, each row
     * as tall as its tallest single-row cell. Each edge between two rows is
     * shared: a row carries half of the border above it and half below.
     *
     * @param  array<string, mixed>  $block
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     * @return array{h: int, lines: list<array{0: int, 1: int}>, marks: array<int, int>, rows: list<array{h: int, marks: array<int, int>}>}
     */
    private function table(array $block, array $ctx): array
    {
        $rows = is_array($block['rows'] ?? null) ? array_values($block['rows']) : [];
        $grid = TableGrid::of($rows);
        $pct = TableGrid::columnPercents($grid['colCount'], $block['widths'] ?? null);
        $widthPct = (is_int($block['width'] ?? null) || is_float($block['width'] ?? null)) && $block['width'] > 0 ? min(100.0, (float) $block['width']) : 100.0;
        $tableW = (int) floor($ctx['width'] * $widthPct / 100);
        $hasBorders = is_array($block['borders'] ?? null);
        $tb = $hasBorders ? $block['borders'] : array_fill_keys(['top', 'right', 'bottom', 'left', 'insideH', 'insideV'], ['style' => 'single', 'width' => 0.5]);
        $padBase = is_array($block['cellPadding'] ?? null)
            ? self::sides(['top' => 0.0, 'right' => 5.4, 'bottom' => 0.0, 'left' => 5.4], $block['cellPadding'])
            : ['top' => 3.0, 'right' => 5.4, 'bottom' => 3.0, 'left' => 5.4];
        $n = count($rows);

        $rowOut = [];
        $total = 0;
        // Borders collapse: a row holds its half of an edge, and the other half of the
        // table's own top and bottom edges is outside the rows.
        $over = 0;
        $under = 0;
        $cells = [];
        foreach ($rows as $r => $row) {
            $row = is_array($row) ? $row : [];
            $header = ($row['header'] ?? false) === true;
            $rowH = 0;
            $rowMarks = [];
            foreach ($grid['rows'][$r] ?? [] as $gc) {
                $cell = is_array($row['cells'][$gc['cell']] ?? null) ? $row['cells'][$gc['cell']] : [];
                $cb = is_array($cell['borders'] ?? null) ? $cell['borders'] : [];
                $edgeOf = static fn ($own, $outer, $inner, bool $isOuter): int => self::edge($own ?? ($isOuter ? $outer : $inner));
                $top = $edgeOf($cb['top'] ?? null, $tb['top'] ?? null, $tb['insideH'] ?? null, $gc['row'] === 0);
                $bottom = $edgeOf($cb['bottom'] ?? null, $tb['bottom'] ?? null, $tb['insideH'] ?? null, $gc['row'] + $gc['rowSpan'] >= $n);
                $left = $edgeOf($cb['left'] ?? null, $tb['left'] ?? null, $tb['insideV'] ?? null, $gc['col'] === 0);
                $right = $edgeOf($cb['right'] ?? null, $tb['right'] ?? null, $tb['insideV'] ?? null, $gc['col'] + $gc['colSpan'] >= $grid['colCount']);
                $pad = self::sides($padBase, $cell['padding'] ?? null);
                $share = array_sum(array_slice($pct, $gc['col'], $gc['colSpan'])) / 100;
                $colW = (int) floor($tableW * $share);
                $innerW = $colW - intdiv($left, 2) - intdiv($right + 1, 2) - Metrics::lu($pad['left']) - Metrics::lu($pad['right']);
                $inner = [
                    'width' => $innerW,
                    'contentPt' => $ctx['contentPt'] * $widthPct * $share / 100,
                    'text' => 'paragraph',
                    'bold' => $header,
                ];
                ['h' => $h, 'lines' => $lines, 'marks' => $marks] = $this->blocks($cell['blocks'] ?? null, $inner);
                $cellH = intdiv($top, 2) + Metrics::lu($pad['top']) + $h + Metrics::lu($pad['bottom']) + ($bottom - intdiv($bottom, 2));
                foreach ($marks as $id => $at) {
                    $rowMarks[$id] = $at;
                }
                if ($gc['rowSpan'] === 1) {
                    $rowH = max($rowH, $cellH);
                }
                if ($gc['row'] === 0) {
                    $over = max($over, $top - intdiv($top, 2));
                }
                if ($gc['row'] + $gc['rowSpan'] >= $n) {
                    $under = max($under, intdiv($bottom, 2));
                }
                $cells[] = [
                    'row' => $r, 'end' => min($n, $gc['row'] + $gc['rowSpan']), 'h' => $cellH, 'text' => intdiv($top, 2) + Metrics::lu($pad['top']),
                    'valign' => $cell['valign'] ?? null, 'lines' => $lines, 'marks' => $marks,
                ];
            }
            $rowOut[] = ['h' => $rowH, 'marks' => $rowMarks];
            $total += $rowH;
        }

        // Where the text is when the table stands in a quote, which a page may cut.
        $tops = [$over];
        foreach ($rowOut as $row) {
            $tops[] = end($tops) + $row['h'];
        }
        $lines = [];
        $marks = [];
        foreach ($cells as $c) {
            $spare = max(0, $tops[$c['end']] - $tops[$c['row']] - $c['h']);
            $at = $tops[$c['row']] + $c['text'] + match ($c['valign']) {
                'center' => intdiv($spare, 2),
                'bottom' => $spare,
                default => 0,
            };
            $this->place(['h' => 0, 'lines' => $c['lines'], 'marks' => $c['marks']], $at, $lines, $marks);
        }

        return ['h' => $over + $total + $under, 'lines' => $lines, 'marks' => $marks, 'rows' => $rowOut];
    }

    /**
     * @param  array{top: float, right: float, bottom: float, left: float}  $base
     * @return array{top: float, right: float, bottom: float, left: float}
     */
    private static function sides(array $base, mixed $over): array
    {
        if (! is_array($over)) {
            return $base;
        }

        return [
            'top' => self::num($over['top'] ?? null, $base['top']),
            'right' => self::num($over['right'] ?? null, $base['right']),
            'bottom' => self::num($over['bottom'] ?? null, $base['bottom']),
            'left' => self::num($over['left'] ?? null, $base['left']),
        ];
    }

    // ── Bands + footnotes ───────────────────────────────────────────────

    /**
     * A header or footer's height: a one-line band (9pt at body text's line
     * height, one line per text line) or its blocks.
     *
     * @param  array<string, mixed>  $band
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     */
    public function band(array $band, array $ctx): int
    {
        if (is_array($band['blocks'] ?? null)) {
            $drawn = array_filter($band['blocks'], static fn ($b): bool => is_array($b) && ! in_array($b['type'] ?? null, ['pageBreak', 'chart'], true));

            return $this->blocks($drawn, $ctx)['h'];
        }
        $size = self::num($band['size'] ?? null, self::BAND_SIZE);
        $lines = 1;
        foreach (['left', 'center', 'right'] as $slot) {
            if (is_string($band[$slot] ?? null)) {
                $lines = max($lines, substr_count($this->substitute($band[$slot]), "\n") + 1);
            }
        }

        return $lines * $this->m->lineBox($size, $this->look['paragraph']['lineHeight'] * Metrics::SINGLE_LINE);
    }

    /**
     * One footnote at the foot of a page: its number (0.65 of the note's size,
     * line-height 1, 2pt and the first line's own space above it) beside its blocks,
     * 3pt apart.
     *
     * @param  array<string, mixed>  $footnote
     * @param  array{width: int, contentPt: float, text: string, bold: bool}  $ctx
     */
    public function footnote(int $id, array $footnote, array $ctx): int
    {
        $look = $this->look['footnote'];
        $blocks = is_array($footnote['blocks'] ?? null) ? array_values($footnote['blocks']) : [];
        $opening = is_array($blocks[0] ?? null) && ($blocks[0]['type'] ?? null) === 'paragraph' ? $blocks[0] : null;
        $above = $opening !== null ? max(0.0, self::num($opening['spaceBefore'] ?? null, $look['spaceBefore'])) : 0.0;
        $numPt = round($look['size'] * 0.65, 3);
        $numW = (int) ceil($this->m->textWidth((string) $id, $numPt, false, false) * 64);
        $numH = $this->m->lineBox($numPt, 1.0) + Metrics::lu(2.0 + $above);
        $h = $this->blocks($blocks, ['text' => 'footnote', 'bold' => false, 'width' => $ctx['width'] - $numW - Metrics::lu(3.0)] + $ctx)['h'];

        return max($h, $numH);
    }
}
