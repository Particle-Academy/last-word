<?php

declare(strict_types=1);

namespace LastWord\Schema;

/**
 * The sizes and spacing of a document: what it is written with when it says
 * nothing, and what its `styles` object may say instead.
 *
 * This is the only place these numbers stand. The writer makes its style
 * definitions from them, the validator takes the names and ranges from here, and
 * an app reads them through {@see \LastWord\Agent::styles()}. The Node and Python
 * packages hold the same table; tests/fixtures/doc-styles.json, shared with them
 * byte for byte, fails in all three when one moves.
 */
final class Styles
{
    /** `defaultSize` when a document has none, in points. */
    public const DEFAULT_SIZE = 11;

    /**
     * By style, in points (`lineHeight` is a multiple). A list or a quote whose size
     * is null is set in the document's `defaultSize`, and a null space or line is
     * the `paragraph`'s. A list's `indentLeft` is the first level's; each level
     * below adds as much again.
     */
    public const DEFAULTS = [
        'title' => ['size' => 28, 'spaceBefore' => 0, 'spaceAfter' => 12, 'lineHeight' => 1.079],
        'heading1' => ['size' => 18, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'heading2' => ['size' => 16, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'heading3' => ['size' => 14, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'heading4' => ['size' => 13, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'heading5' => ['size' => 12, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'heading6' => ['size' => 11, 'spaceBefore' => 12, 'spaceAfter' => 6, 'lineHeight' => 1.079],
        'paragraph' => ['spaceBefore' => 0, 'spaceAfter' => 8, 'lineHeight' => 1.079],
        'list' => ['size' => null, 'spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => null, 'indentLeft' => 36],
        'quote' => ['size' => null, 'spaceBefore' => null, 'spaceAfter' => null, 'lineHeight' => null, 'indentLeft' => 36, 'indentRight' => 0],
        'codeBlock' => ['size' => 10, 'spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1, 'indentLeft' => 0, 'indentRight' => 0],
        'inlineCode' => ['size' => 10],
        'footnote' => ['size' => 10, 'spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1],
    ];

    /** The least and the most each property may be: what Word itself takes. */
    public const LIMITS = [
        'size' => [1, 1638],
        'spaceBefore' => [0, 1584],
        'spaceAfter' => [0, 1584],
        'lineHeight' => [0.06, 132],
        'indentLeft' => [0, 1584],
        'indentRight' => [0, 1584],
    ];

    /** How many of the file's units one point is: half-points, twips, and 240ths of a line. */
    private const UNITS = ['size' => 2, 'spaceBefore' => 20, 'spaceAfter' => 20, 'lineHeight' => 240, 'indentLeft' => 20, 'indentRight' => 20];

    private const DESCRIPTIONS = [
        'title' => 'The Title style. This package never puts the title on the page by itself; the style is there for whoever edits the file.',
        'paragraph' => 'Body text, and everything without a style of its own (table cells, header and footer blocks). Its size is the document\'s defaultSize.',
        'list' => 'List items. They touch, and the space after the last is the paragraph\'s, until spaceBefore or spaceAfter is more than 0. indentLeft is the first level\'s; each level below adds as much again.',
        'quote' => 'Paragraphs in a quote. What is left out is the paragraph\'s (its size, defaultSize).',
        'codeBlock' => 'Code blocks. The space is before and after the block, not each line.',
        'inlineCode' => 'Runs with code: true.',
        'footnote' => 'The text of footnotes.',
    ];

    /**
     * What a document's `styles` say that can be used: known names, in range.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, array<string, int|float>>
     */
    public static function given(array $doc): array
    {
        $out = [];
        foreach (self::DEFAULTS as $style => $properties) {
            $entry = is_array($doc['styles'] ?? null) ? ($doc['styles'][$style] ?? null) : null;
            foreach (is_array($entry) ? array_keys($properties) : [] as $property) {
                if (self::allowed($property, $entry[$property] ?? null)) {
                    $out[$style][$property] = $entry[$property];
                }
            }
        }

        return $out;
    }

    /**
     * Every size and space a document is written with: its own `styles` over the
     * defaults. Given back as `styles`, it changes nothing.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, array<string, int|float>>
     */
    public static function effective(array $doc): array
    {
        $given = self::given($doc);
        $size = $doc['defaultSize'] ?? null;
        $size = Schema::isFiniteNumber($size) && $size > 0 ? $size : self::DEFAULT_SIZE;
        $paragraph = array_replace(self::DEFAULTS['paragraph'], $given['paragraph'] ?? []);
        $out = [];
        foreach (self::DEFAULTS as $style => $properties) {
            foreach ($properties as $property => $default) {
                $out[$style][$property] = $given[$style][$property] ?? $default ?? ($property === 'size' ? $size : $paragraph[$property]);
            }
        }

        return $out;
    }

    /** A value in the units the file holds it in: half-points for a size, 240ths for a line, else twips. */
    public static function units(string $property, int|float $value): int
    {
        return self::whole($value * self::UNITS[$property]);
    }

    /** A whole number of the file's units, held to what a 32-bit field takes: a size in points has no upper limit. */
    public static function whole(float $units): int
    {
        return (int) round(max(-2147483647.0, min(2147483647.0, $units)));
    }

    /** Whether a property may have this value. */
    public static function allowed(string $property, mixed $value): bool
    {
        [$least, $most] = self::LIMITS[$property];

        return Schema::isFiniteNumber($value) && $value >= $least && $value <= $most;
    }

    /** @return list<array{path: string, message: string}> */
    public static function validate(mixed $styles): array
    {
        return array_map(static fn (array $e): array => ['path' => implode('.', ['styles', ...$e['at']]), 'message' => $e['message']], self::problems($styles));
    }

    /**
     * `styles` without what validation refuses, and a note for each. Null when
     * nothing is left of it.
     *
     * @param  list<array{path: string, message: string}>  $notes
     * @return array<string, mixed>|null
     */
    public static function repair(mixed $styles, array &$notes): ?array
    {
        foreach (self::problems($styles) as ['at' => $at, 'message' => $message]) {
            $notes[] = ['path' => implode('.', ['styles', ...$at]), 'message' => 'dropped: ' . $message];
            if ($at === []) {
                return null;
            }
            if (count($at) === 1) {
                unset($styles[$at[0]]);
            } else {
                unset($styles[$at[0]][$at[1]]);
            }
        }

        return $styles;
    }

    /** One line for describe(), or null when the document sets none. */
    public static function describe(array $doc): ?string
    {
        $parts = [];
        foreach (self::given($doc) as $style => $values) {
            $parts[] = $style . ' (' . implode(', ', array_map(static fn (string $k, int|float $v): string => "{$k} {$v}", array_keys($values), $values)) . ')';
        }

        return $parts === [] ? null : 'Styles: ' . implode(', ', $parts);
    }

    /** @return array<string, mixed> */
    public static function jsonSchema(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $style => $properties) {
            $shape = [];
            foreach ($properties as $property => $default) {
                [$least, $most] = self::LIMITS[$property];
                $shape[$property] = [
                    'type' => 'number',
                    'minimum' => $least,
                    'maximum' => $most,
                    'description' => ($default ?? ($property === 'size' ? 'defaultSize' : 'The paragraph\'s')) . ' by default.',
                ];
            }
            $out[$style] = ['type' => 'object', 'additionalProperties' => false]
                + (isset(self::DESCRIPTIONS[$style]) ? ['description' => self::DESCRIPTIONS[$style]] : [])
                + ['properties' => $shape];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'description' => 'The document\'s own sizes and spacing, set once for each kind of text instead of on every block: {"heading1": {"size": 20, "spaceAfter": 10}, "paragraph": {"spaceAfter": 6, "lineHeight": 1.15}, "list": {"spaceAfter": 3}}. In points; lineHeight is a multiple. Leave out what you do not want to change. What a block or a run says itself wins over this.',
            'properties' => $out,
        ];
    }

    /** @return list<array{at: list<string>, message: string}> */
    private static function problems(mixed $styles): array
    {
        if (!self::isObject($styles)) {
            return [['at' => [], 'message' => 'styles must be an object ({heading1?, paragraph?, list?, ...})']];
        }
        $out = [];
        foreach ($styles as $style => $entry) {
            $style = (string) $style;
            if (!isset(self::DEFAULTS[$style])) {
                $out[] = ['at' => [$style], 'message' => 'there is no such style; use ' . implode(', ', array_keys(self::DEFAULTS))];

                continue;
            }
            $names = array_keys(self::DEFAULTS[$style]);
            if (!self::isObject($entry)) {
                $out[] = ['at' => [$style], 'message' => "{$style} must be an object with any of " . implode(', ', $names)];

                continue;
            }
            foreach ($entry as $property => $value) {
                $property = (string) $property;
                if (!in_array($property, $names, true)) {
                    $hint = $style === 'paragraph' && $property === 'size' ? 'the size of body text is the document\'s defaultSize' : "{$style} takes " . implode(', ', $names);
                    $out[] = ['at' => [$style, $property], 'message' => $hint];
                } elseif (!self::allowed($property, $value)) {
                    [$least, $most] = self::LIMITS[$property];
                    $out[] = ['at' => [$style, $property], 'message' => "{$property} must be a number from {$least} to {$most}"];
                }
            }
        }

        return $out;
    }

    /** A JSON object, as PHP decodes it: `[]` is the empty one. */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
