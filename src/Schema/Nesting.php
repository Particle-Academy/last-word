<?php

declare(strict_types=1);

namespace LastWord\Schema;

use LastWord\Archive\PartXml;

/**
 * How deep blocks may nest, so that what is written can be opened again: a part's
 * elements nest at most {@see PartXml::MAX_DEPTH} deep, and a reader refuses the
 * whole file past that.
 *
 * Each block around another adds the levels of its own markup: a quote 2, a table 3,
 * a text box 9. Together they may add {@see MAX}; the rest is for the part around
 * them and the deepest thing inside (a picture or a shape). A footnote and a header
 * are parts of their own and start again.
 *
 * @internal
 */
final class Nesting
{
    /** The most levels the blocks around a block may add. */
    public const MAX = 240;

    private const LEVELS = ['quote' => 2, 'table' => 3, 'shape' => 9];

    /**
     * The paths of the blocks that nest too deep, the outermost of each only.
     *
     * @param  array<string, mixed>  $doc
     * @return list<string>
     */
    public static function tooDeep(array $doc): array
    {
        $paths = [];
        self::doc($doc, static function (array $block, string $path) use (&$paths): array {
            $paths[] = $path;

            return [$block];
        });

        return $paths;
    }

    /**
     * The document with every block that nests too deep replaced by what it holds:
     * the text stays, the quote or table around it goes.
     *
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $paths  where, in the document as it was given
     * @return array<string, mixed>
     */
    public static function fit(array $doc, array &$paths = []): array
    {
        return self::doc($doc, static function (array $block, string $path) use (&$paths): array {
            $paths[] = $path;
            $out = [];
            self::leaves($block, $out);

            return $out;
        });
    }

    /** @param  callable(array<string, mixed>, string): list<mixed>  $over  what stands for a block too deep */
    private static function doc(array $doc, callable $over): array
    {
        if (is_array($doc['blocks'] ?? null)) {
            $new = self::blocks($doc['blocks'], 'blocks', self::MAX, $over);
            if ($new !== $doc['blocks']) {
                $doc['blocks'] = $new;
            }
        }
        if (is_array($doc['page'] ?? null)) {
            $doc['page'] = self::page($doc['page'], 'page', $over);
        }

        return $doc;
    }

    private static function page(array $page, string $path, callable $over): array
    {
        foreach (Schema::PAGE_BANDS as $band) {
            if (is_array($page[$band] ?? null) && is_array($page[$band]['blocks'] ?? null)) {
                $new = self::blocks($page[$band]['blocks'], "{$path}.{$band}.blocks", self::MAX, $over);
                if ($new !== $page[$band]['blocks']) {
                    $page[$band]['blocks'] = $new;
                }
            }
        }

        return $page;
    }

    /** @param  int  $room  the levels left for these blocks to add */
    private static function blocks(array $blocks, string $path, int $room, callable $over): array
    {
        $out = null; // null while nothing changed: what is unchanged stays one array
        foreach ($blocks as $i => $block) {
            $new = [$block];
            if (is_array($block)) {
                $at = "{$path}[{$i}]";
                $type = $block['type'] ?? null;
                $left = $room - (is_string($type) ? self::LEVELS[$type] ?? 0 : 0);
                $holds = $type === 'table' ? is_array($block['rows'] ?? null) : is_array($block['blocks'] ?? null);
                $new = $left < 0 && $holds ? $over($block, $at) : [self::inside($block, $type, $at, $left, $over)];
            }
            if ($out === null && $new !== [$block]) {
                $out = array_slice($blocks, 0, is_int($i) ? $i : 0);
            }
            if ($out !== null) {
                array_push($out, ...$new);
            }
        }

        return $out ?? $blocks;
    }

    private static function inside(array $block, mixed $type, string $at, int $left, callable $over): array
    {
        if ($type === 'quote' || $type === 'shape') {
            if (is_array($block['blocks'] ?? null)) {
                $new = self::blocks($block['blocks'], "{$at}.blocks", $left, $over);
                if ($new !== $block['blocks']) {
                    $block['blocks'] = $new;
                }
            }
        } elseif ($type === 'table') {
            foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $r => $row) {
                foreach (is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : [] as $c => $cell) {
                    if (is_array($cell) && is_array($cell['blocks'] ?? null)) {
                        $new = self::blocks($cell['blocks'], "{$at}.rows[{$r}].cells[{$c}].blocks", $left, $over);
                        if ($new !== $cell['blocks']) {
                            $block['rows'][$r]['cells'][$c]['blocks'] = $new;
                        }
                    }
                }
            }
        } elseif ($type === 'pageBreak') {
            if (is_array($block['page'] ?? null)) {
                $block['page'] = self::page($block['page'], "{$at}.page", $over);
            }
        } elseif ($type === 'list') {
            if (is_array($block['items'] ?? null)) {
                $block['items'] = self::items($block['items'], "{$at}.items", $over);
            }
        } elseif (is_array($block['runs'] ?? null)) {
            $block['runs'] = self::runs($block['runs'], "{$at}.runs", $over);
        }

        return $block;
    }

    private static function items(array $items, string $path, callable $over): array
    {
        foreach ($items as $i => $item) {
            foreach (is_array($item) ? ['runs', 'children'] : [] as $key) {
                if (is_array($item[$key] ?? null)) {
                    $at = "{$path}[{$i}].{$key}";
                    $new = $key === 'runs' ? self::runs($item[$key], $at, $over) : self::items($item[$key], $at, $over);
                    if ($new !== $item[$key]) {
                        $items[$i][$key] = $new;
                    }
                }
            }
        }

        return $items;
    }

    /** A footnote is a part of its own: its blocks start again. */
    private static function runs(array $runs, string $path, callable $over): array
    {
        foreach ($runs as $j => $run) {
            if (is_array($run) && is_array($run['footnote'] ?? null) && is_array($run['footnote']['blocks'] ?? null)) {
                $new = self::blocks($run['footnote']['blocks'], "{$path}[{$j}].footnote.blocks", self::MAX, $over);
                if ($new !== $run['footnote']['blocks']) {
                    $runs[$j]['footnote']['blocks'] = $new;
                }
            }
        }

        return $runs;
    }

    /**
     * What a block holds that holds no blocks itself, in order.
     *
     * @param  list<mixed>  $out
     */
    private static function leaves(array $block, array &$out): void
    {
        $lists = match ($block['type'] ?? null) {
            'quote', 'shape' => [$block['blocks'] ?? null],
            'table' => array_merge(...array_map(
                static fn (mixed $row): array => array_map(
                    static fn (mixed $cell): mixed => is_array($cell) ? $cell['blocks'] ?? null : null,
                    array_values(is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : []),
                ),
                array_values(is_array($block['rows'] ?? null) ? $block['rows'] : []),
            )),
            default => null,
        };
        if ($lists === null) {
            $out[] = $block;

            return;
        }
        foreach ($lists as $list) {
            foreach (is_array($list) ? $list : [] as $child) {
                if (is_array($child)) {
                    self::leaves($child, $out);
                }
            }
        }
    }
}
