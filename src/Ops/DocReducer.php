<?php

declare(strict_types=1);

namespace LastWord\Ops;

/**
 * Apply {@see DocOpSchema} ops to a Last Word document, returning a new document.
 *
 * Pure: the input is never modified. An op whose `path` does not reach a list of
 * the kind it edits, or whose index is out of range, is skipped, so a replayed
 * history degrades rather than throws.
 *
 * ## Paths
 *
 * A list op names the LIST it edits with a JSON Pointer, and the item by index
 * in it:
 *
 * | op | path ends in | e.g. |
 * |---|---|---|
 * | `blocks.*` | `blocks` | `/blocks`, `/blocks/4/blocks` (a quote), `/blocks/2/rows/1/cells/0/blocks` |
 * | `items.*` | `items` or `children` | `/blocks/3/items`, `/blocks/3/items/0/children` |
 * | `rows.*` | `rows` | `/blocks/2/rows` |
 * | `cells.*` | `cells` | `/blocks/2/rows/1/cells` |
 *
 * Each kind has `insert {path, index, <value>}`, `remove {path, index}`,
 * `move {path, from, to}` and `replace {path, index, <value>}`, where the value
 * key is `block`, `item`, `row` or `cell`. Inserting into a `children` list that
 * is not there yet creates it.
 */
final class DocReducer
{
    /** List kind => [the value key its ops carry, the path tokens a list of that kind ends in]. */
    public const KINDS = [
        'blocks' => ['block', ['blocks']],
        'items' => ['item', ['items', 'children']],
        'rows' => ['row', ['rows']],
        'cells' => ['cell', ['cells']],
    ];

    /**
     * Why an op was skipped: the closed list of codes {@see applyAllWithReport()}
     * reports, each with what it means. The Node and Python ports carry the same
     * codes and messages.
     */
    public const SKIP_CODES = [
        'unknown-op' => '`op` is not a string naming an op in the op schema',
        'invalid-doc' => 'a doc.replace whose `doc` is not an object',
        'invalid-key' => 'a doc.set whose `key` is not a non-empty string, or is `blocks`',
        'invalid-path' => '`path` is not a string holding a JSON Pointer',
        'wrong-list-kind' => '`path` ends in a list of another kind than the op edits (an items op at /blocks)',
        'path-unresolved' => '`path` leads nowhere in the document, or to a list that is not there for an op other than insert',
        'not-a-list' => '`path` leads to a value that is not a list',
        'missing-value' => 'the op does not carry its value under the key its kind uses (`block`, `item`, `row`, `cell`)',
        'invalid-index' => '`index`, `from` or `to` is missing where required, or not a 0-based integer',
        'index-out-of-range' => '`index` or `from` is an integer outside the list',
    ];

    /**
     * @param  array<string,mixed>  $doc
     * @param  list<array<string,mixed>>  $ops
     * @return array<string,mixed>
     */
    public static function applyAll(array $doc, array $ops): array
    {
        return self::applyAllWithReport($doc, $ops)['document'];
    }

    /**
     * {@see applyAll()}, plus each op it skipped: `{index, op, code, reason}`,
     * where `index` is the op's position in `$ops`, `op` its name (null when
     * not a string), `code` one of {@see SKIP_CODES} and `reason` a message.
     * The same decision skips the op and writes the entry, so the document is
     * always the one applyAll() returns.
     *
     * @param  array<string,mixed>  $doc
     * @param  list<array<string,mixed>>  $ops
     * @return array{document: array<string,mixed>, skipped: list<array{index: int, op: ?string, code: string, reason: string}>}
     */
    public static function applyAllWithReport(array $doc, array $ops): array
    {
        $skipped = [];

        foreach (array_values($ops) as $i => $op) {
            [$doc, $skip] = self::step($doc, $op);

            if ($skip !== null) {
                $skipped[] = ['index' => $i, 'op' => is_string($op['op'] ?? null) ? $op['op'] : null, 'code' => $skip[0], 'reason' => $skip[1]];
            }
        }

        return ['document' => $doc, 'skipped' => $skipped];
    }

    /**
     * @param  array<string,mixed>  $doc
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    public static function apply(array $doc, array $op): array
    {
        return self::step($doc, $op)[0];
    }

    /**
     * Apply one op: the document, and null or why the op was skipped as
     * `[code, reason]`. A skipped op leaves the document as it was.
     *
     * @param  array<string,mixed>  $doc
     * @param  array<string,mixed>  $op
     * @return array{0: array<string,mixed>, 1: array{0: string, 1: string}|null}
     */
    private static function step(array $doc, array $op): array
    {
        // Strings only: an array cast to string is "Array" and a warning.
        $name = is_string($op['op'] ?? null) ? $op['op'] : '';

        if ($name === 'doc.replace') {
            return is_array($op['doc'] ?? null)
                ? [$op['doc'], null]
                : [$doc, ['invalid-doc', 'doc.replace needs a `doc` object.']];
        }

        if ($name === 'doc.set') {
            // A string key only: `(string) true` is "1", which set a key "1".
            $key = is_string($op['key'] ?? null) ? $op['key'] : '';

            if ($key === '' || $key === 'blocks') {
                return [$doc, ['invalid-key', 'doc.set needs a string `key` other than `blocks`.']];
            }

            if (($op['value'] ?? null) === null) {
                unset($doc[$key]);
            } else {
                $doc[$key] = $op['value'];
            }

            return [$doc, null];
        }

        [$kind, $action] = array_pad(explode('.', $name, 2), 2, '');

        if (! isset(self::KINDS[$kind]) || ! in_array($action, ['insert', 'remove', 'move', 'replace'], true)) {
            return [$doc, ['unknown-op', 'Not an op in the op schema.']];
        }

        $tokens = is_string($op['path'] ?? null) ? self::tokens($op['path']) : null;

        if ($tokens === null || $tokens === []) {
            return [$doc, ['invalid-path', '`path` is not a JSON Pointer.']];
        }

        if (! in_array(end($tokens), self::KINDS[$kind][1], true)) {
            $ends = implode(' or ', array_map(static fn (string $end): string => '/'.$end, self::KINDS[$kind][1]));

            return [$doc, ['wrong-list-kind', "{$kind} ops edit a list whose path ends in {$ends}."]];
        }

        $skip = null;
        // A closure, not `fn`: an arrow function captures $skip by value, and
        // editList()'s reason would never reach it.
        $change = static function (?array $list) use ($name, $action, $op, $kind, &$skip): ?array {
            return self::editList($list, $name, $action, $op, self::KINDS[$kind][0], $skip);
        };
        $edited = self::edit($doc, $tokens, $change, $skip);

        return [$skip === null ? $edited : $doc, $skip];
    }

    /**
     * Walk to the list at `$tokens` and replace it with `$change($list)`. A null
     * result (or an unreachable path) leaves the document as it was, and sets
     * `$skip` to why.
     *
     * @param  array<mixed>  $node
     * @param  list<string>  $tokens
     * @param  callable(?array): ?array  $change
     * @param  array{0: string, 1: string}|null  $skip
     * @return array<mixed>
     */
    private static function edit(array $node, array $tokens, callable $change, ?array &$skip): array
    {
        $token = array_shift($tokens);

        // A list is reached by position only. A name on a non-empty list (the
        // `blocks` in `/blocks/blocks`) is a path that does not resolve; setting
        // it turned the list into a map (found by the Node port).
        if ($node !== [] && array_is_list($node) && ! ctype_digit($token)) {
            $skip = self::unresolved();

            return $node;
        }

        $key = array_is_list($node) && ctype_digit($token) ? (int) $token : $token;

        if ($tokens === []) {
            $current = $node[$key] ?? null;

            if ($current !== null && (! is_array($current) || ! array_is_list($current))) {
                $skip = ['not-a-list', 'The path leads to something that is not a list.'];

                return $node;
            }

            $changed = $change($current);

            if ($changed !== null) {
                $node[$key] = $changed;
            }

            return $node;
        }

        if (! is_array($node[$key] ?? null)) {
            $skip = self::unresolved();

            return $node;
        }

        $node[$key] = self::edit($node[$key], $tokens, $change, $skip);

        return $node;
    }

    /** @return array{0: string, 1: string} */
    private static function unresolved(): array
    {
        return ['path-unresolved', 'The path does not lead to a list in this document.'];
    }

    /**
     * The edited list, or null with `$skip` set to why the op cannot apply.
     *
     * @param  list<mixed>|null  $list
     * @param  array<string,mixed>  $op
     * @param  array{0: string, 1: string}|null  $skip
     * @return list<mixed>|null
     */
    private static function editList(?array $list, string $name, string $action, array $op, string $valueKey, ?array &$skip): ?array
    {
        if ($list === null && $action !== 'insert') {
            $skip = self::unresolved();

            return null;
        }

        $list ??= [];
        $count = count($list);
        $noValue = ['missing-value', "{$name} carries its value under `{$valueKey}`."];

        switch ($action) {
            case 'insert':
                if (! array_key_exists($valueKey, $op)) {
                    $skip = $noValue;

                    return null;
                }
                $index = array_key_exists('index', $op) ? self::position($op['index']) : $count;
                if ($index === null) {
                    $skip = self::notAPosition('index');

                    return null;
                }
                $index = max(0, min($count, $index));
                array_splice($list, $index, 0, [$op[$valueKey]]);

                return $list;

            case 'remove':
                $index = self::position($op['index'] ?? null);
                if (($skip = self::outside('index', $index, $count)) !== null) {
                    return null;
                }
                array_splice($list, $index, 1);

                return $list;

            case 'replace':
                $index = self::position($op['index'] ?? null);
                if (($skip = self::outside('index', $index, $count)) !== null) {
                    return null;
                }
                if (! array_key_exists($valueKey, $op)) {
                    $skip = $noValue;

                    return null;
                }
                $list[$index] = $op[$valueKey];

                return $list;

            case 'move':
                $from = self::position($op['from'] ?? null);
                if (($skip = self::outside('from', $from, $count)) !== null) {
                    return null;
                }
                $to = array_key_exists('to', $op) ? self::position($op['to']) : $from;
                if ($to === null) {
                    $skip = self::notAPosition('to');

                    return null;
                }
                [$moved] = array_splice($list, $from, 1);
                $to = max(0, min(count($list), $to));
                array_splice($list, $to, 0, [$moved]);

                return $list;
        }

        // Unreachable: step() only passes the four actions.
        $skip = ['unknown-op', 'Not an op in the op schema.'];

        return null;
    }

    /**
     * Null when `$position` is an index into a list of `$count`, else why not.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function outside(string $field, ?int $position, int $count): ?array
    {
        if ($position === null) {
            return self::notAPosition($field);
        }

        return $position < 0 || $position >= $count
            ? ['index-out-of-range', "`{$field}` {$position} is outside a list of {$count}."]
            : null;
    }

    /** @return array{0: string, 1: string} */
    private static function notAPosition(string $field): array
    {
        return ['invalid-index', "`{$field}` is not a 0-based integer."];
    }

    /**
     * A list position: an int, or a string of digits. Anything else is null, so
     * an op carrying one is skipped — `(int) "abc"` is 0, which edited the
     * first item.
     */
    private static function position(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * RFC 6901 JSON Pointer tokens, or null for a pointer that is not one.
     *
     * @return list<string>|null
     */
    public static function tokens(string $pointer): ?array
    {
        if ($pointer === '' || $pointer[0] !== '/') {
            return null;
        }

        return array_map(
            static fn (string $t): string => str_replace(['~1', '~0'], ['/', '~'], $t),
            explode('/', substr($pointer, 1)),
        );
    }
}
