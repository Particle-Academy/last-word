<?php

declare(strict_types=1);

namespace LastWord\Layout;

/**
 * What stands either side of a block, where it decides the block's space.
 *
 * List items, and the lines of code, take no space against another paragraph of
 * their own style: Word's contextual spacing, which the writer asks for. So the
 * space of a list or of code depends on the paragraph before it and after it.
 * last-word-ui has the same walk in `doc-styles.ts`.
 */
final class Neighbours
{
    /**
     * Each block's neighbours: `list`, `code`, `other`, or null for none.
     *
     * @param  list<mixed>  $blocks
     * @param  array{before: ?string, after: ?string}  $outer  what stands either side of the blocks themselves
     * @return list<array{before: ?string, after: ?string}>
     */
    public static function of(array $blocks, array $outer = ['before' => null, 'after' => null]): array
    {
        $out = [];
        $before = $outer['before'];
        foreach ($blocks as $i => $block) {
            $out[$i] = ['before' => $before, 'after' => null];
            $before = self::edge($block, true) ?? $before;
        }
        $after = $outer['after'];
        for ($i = count($blocks) - 1; $i >= 0; $i--) {
            $out[$i]['after'] = $after;
            $after = self::edge($blocks[$i], false) ?? $after;
        }

        return $out;
    }

    /** The kind of paragraph a block starts or ends with; null for a block that writes none. */
    private static function edge(mixed $block, bool $last): ?string
    {
        if (! is_array($block)) {
            return null;
        }
        switch ($block['type'] ?? null) {
            case 'list':
                return is_array($block['items'] ?? null) && $block['items'] !== [] ? 'list' : null;
            case 'code':
                return 'code';
            case 'quote':
                $inner = is_array($block['blocks'] ?? null) ? $block['blocks'] : [];
                foreach ($last ? array_reverse($inner) : $inner as $child) {
                    $edge = self::edge($child, $last);
                    if ($edge !== null) {
                        return $edge;
                    }
                }

                return 'other';
            default:
                return 'other';
        }
    }
}
