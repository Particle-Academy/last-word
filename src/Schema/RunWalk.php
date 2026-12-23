<?php

declare(strict_types=1);

namespace LastWord\Schema;


/**
 * Every run of a document, wherever it sits, with the path the validator
 * names it by and where it is: `body`, `footnote`, `band` (a header or
 * footer) or `textbox` (a shape's blocks). What bookmarks and internal links
 * need: a link in a footnote or a header jumps to a bookmark in the body, so
 * neither can be judged one run at a time.
 *
 * Order: the body's blocks in order (a footnote's runs where its mark is, a
 * break's bands where the break is), then the page's bands. Every depth is walked.
 *
 * What `$fn` leaves as it was is never written back: a header many sections show,
 * or a footnote many marks refer to, stays one array however often it is met.
 */
final class RunWalk
{
    /**
     * The document with every run replaced by what `$fn` returns for it.
     *
     * @param  array<string, mixed>  $doc
     * @param  callable(array<string, mixed>, string, string): array<string, mixed>  $fn  (run, path, where) => run
     * @return array<string, mixed>
     */
    public static function map(array $doc, callable $fn): array
    {
        if (is_array($doc['blocks'] ?? null) && array_is_list($doc['blocks'])) {
            $doc['blocks'] = self::blocks($doc['blocks'], 'blocks', 'body', $fn);
        }
        if (is_array($doc['page'] ?? null)) {
            $doc['page'] = self::page($doc['page'], 'page', $fn);
        }

        return $doc;
    }

    /**
     * Every run in walk order, handed to `$fn` one at a time: no list of them is made.
     *
     * @param  array<string, mixed>  $doc
     * @param  callable(array<string, mixed>, string, string): void  $fn  (run, path, where)
     */
    public static function each(array $doc, callable $fn): void
    {
        self::map($doc, static function (array $run, string $path, string $where) use ($fn): array {
            $fn($run, $path, $where);

            return $run;
        });
    }

    /**
     * Every run, in walk order.
     *
     * @param  array<string, mixed>  $doc
     * @return list<array{run: array<string, mixed>, path: string, where: string}>
     */
    public static function all(array $doc): array
    {
        $out = [];
        self::map($doc, static function (array $run, string $path, string $where) use (&$out): array {
            $out[] = ['run' => $run, 'path' => $path, 'where' => $where];

            return $run;
        });

        return $out;
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private static function page(array $page, string $at, callable $fn): array
    {
        foreach (Schema::PAGE_BANDS as $kind) {
            $band = $page[$kind] ?? null;
            if (is_array($band) && is_array($band['blocks'] ?? null) && array_is_list($band['blocks'])) {
                $new = self::blocks($band['blocks'], "{$at}.{$kind}.blocks", 'band', $fn);
                if ($new !== $band['blocks']) {
                    $page[$kind]['blocks'] = $new;
                }
            }
        }

        return $page;
    }

    /**
     * @param  list<mixed>  $blocks
     * @return list<mixed>
     */
    private static function blocks(array $blocks, string $path, string $where, callable $fn): array
    {
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $was = $block;
            $at = "{$path}[{$i}]";
            switch ($block['type'] ?? null) {
                case 'heading':
                case 'paragraph':
                    $block = self::owner($block, $at, $where, $fn);

                    break;
                case 'list':
                    if (is_array($block['items'] ?? null) && array_is_list($block['items'])) {
                        $block['items'] = self::items($block['items'], "{$at}.items", $where, $fn);
                    }

                    break;
                case 'quote':
                    if (is_array($block['blocks'] ?? null) && array_is_list($block['blocks'])) {
                        $block['blocks'] = self::blocks($block['blocks'], "{$at}.blocks", $where, $fn);
                    }

                    break;
                case 'table':
                    foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $r => $row) {
                        foreach (is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : [] as $c => $cell) {
                            if (is_array($cell) && is_array($cell['blocks'] ?? null) && array_is_list($cell['blocks'])) {
                                $new = self::blocks($cell['blocks'], "{$at}.rows[{$r}].cells[{$c}].blocks", $where, $fn);
                                if ($new !== $cell['blocks']) {
                                    $block['rows'][$r]['cells'][$c]['blocks'] = $new;
                                }
                            }
                        }
                    }

                    break;
                case 'shape':
                    // A text box's runs: `textbox`, which nothing treats as body text.
                    if (is_array($block['blocks'] ?? null) && array_is_list($block['blocks'])) {
                        $block['blocks'] = self::blocks($block['blocks'], "{$at}.blocks", $where === 'body' ? 'textbox' : $where, $fn);
                    }

                    break;
                case 'pageBreak':
                    if (is_array($block['page'] ?? null)) {
                        $block['page'] = self::page($block['page'], "{$at}.page", $fn);
                    }

                    break;
                default:
                    break;
            }
            if ($block !== $was) {
                $blocks[$i] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    private static function items(array $items, string $path, string $where, callable $fn): array
    {
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $was = $item;
            $at = "{$path}[{$i}]";
            $item = self::owner($item, $at, $where, $fn);
            if (is_array($item['children'] ?? null) && array_is_list($item['children'])) {
                $item['children'] = self::items($item['children'], "{$at}.children", $where, $fn);
            }
            if ($item !== $was) {
                $items[$i] = $item;
            }
        }

        return $items;
    }

    /**
     * A run-bearing block or list item.
     *
     * @param  array<string, mixed>  $owner
     * @return array<string, mixed>
     */
    private static function owner(array $owner, string $at, string $where, callable $fn): array
    {
        if (!is_array($owner['runs'] ?? null) || !array_is_list($owner['runs'])) {
            return $owner;
        }
        foreach ($owner['runs'] as $j => $run) {
            if (!is_array($run)) {
                continue;
            }
            $was = $run;
            $runPath = "{$at}.runs[{$j}]";
            $run = $fn($run, $runPath, $where);
            if (is_array($run['footnote'] ?? null) && is_array($run['footnote']['blocks'] ?? null) && array_is_list($run['footnote']['blocks'])) {
                $run['footnote']['blocks'] = self::blocks($run['footnote']['blocks'], "{$runPath}.footnote.blocks", $where === 'body' ? 'footnote' : $where, $fn);
            }
            if ($run !== $was) {
                $owner['runs'][$j] = $run;
            }
        }

        return $owner;
    }
}
