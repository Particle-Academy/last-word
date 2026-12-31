<?php

declare(strict_types=1);

namespace LastWord\Archive;

use LastWord\Exceptions\ArchiveRefused;

/**
 * Refuses a part that would keep libxml busy, BEFORE libxml sees it. Two things take time
 * out of proportion to a part's length:
 *
 * - the attributes of ONE element, each of which is compared with all the others;
 * - names times namespace declarations: for the name of each element and of each prefixed
 *   attribute the declarations in scope are looked through, those of the element and of
 *   everything around it. So what is limited is that work, the declarations in scope added
 *   up over the elements and attributes, and not their number alone: a hundred of them cost
 *   nothing in a small part, and forty are a lot in one of 64 MB. It takes about 6 ns each.
 *
 * What counts is what the parser does, on malformed parts too, because it goes on after
 * most errors. The attribute count therefore does not follow the markup from tag to tag,
 * where one thing read differently hides all that comes after. Every `<` is taken by itself:
 * an attribute cannot hold a `<`, so a tag with too many is a long run without one, and what
 * the parser takes from it is one well-formed attribute after another. Only a tag found that
 * way is looked at in its place, and it is let through when it is certainly text: in a
 * comment, a CDATA section or a processing instruction, with nothing malformed before it.
 * The namespace count does follow the markup, to the last declaration: the rest is counted at
 * once, as if those in scope there stayed so to the end. From the first thing that is not
 * certain it takes every declaration as in scope everywhere.
 *
 * Dark Slide and Last Word carry the same class; the two are meant to stay the same. Only the
 * namespace and {@see refuse()} belong to the package.
 *
 * @internal
 */
final class TagLimit
{
    private const NAME = '[^ \t\r\n=<>"\'\/]++';

    private const TEXT_ENDS = ['<!--' => '-->', '<![CDATA[' => ']]>', '<?' => '?>'];

    private const ATTRIBUTE = '[ \t\r\n]++' . self::NAME . '[ \t\r\n]*+=[ \t\r\n]*+(?:"[^"<]*+"|\'[^\'<]*+\')';

    /** An attribute with the blank before it takes this many characters at least: ` a=""`. */
    private const SHORTEST = 5;

    /** libxml gives up on a longer comment, CDATA section or instruction, and reads on inside it. */
    private const LONGEST_TEXT = 10_000_000;

    /** Text, or a whole element that declares no namespace, with all it holds: the scope after it is the one before. */
    private const PLAIN = '(?<plain>[^<]++|<!--(?:[^-]++|-(?!->))*+-->|<!\[CDATA\[(?:[^\]]++|\](?!\]>))*+\]\]>|<\?[A-Za-z_](?:[^?]++|\?(?!>))*+\?>'
        . '|<(?![!?\/])' . self::NAME . '(?:(?![ \t\r\n]++xmlns)' . self::ATTRIBUTE . ')*+[ \t\r\n]*+(?:\/[ \t\r\n]*+>|>(?&plain)*+<\/' . self::NAME . '[ \t\r\n]*+>))';

    private const PLAIN_RUN = '/\G' . self::PLAIN . '++/';

    /** A tag: the slash of an end tag, the attributes, the slash of an empty element, and the text after it. */
    private const TAG = '/\G<(?:(\/)' . self::NAME . '|(?![!?])' . self::NAME . '((?:' . self::ATTRIBUTE . ')*+)(?:[ \t\r\n]*+(\/))?)[ \t\r\n]*+>([^<]*+)/';

    /** One match for each attribute that declares a namespace, with the others before it. */
    private const DECLARATIONS = '/\G(?:(?![ \t\r\n]++xmlns)' . self::ATTRIBUTE . ')*+' . self::ATTRIBUTE . '/';

    /** Deeper than libxml goes; elements in elements are not followed further. */
    private const DEEPEST = 300;

    /** A shorter part is not worth a look. */
    private const SHORT = 1280;

    /** A part whose names times declarations are fewer than this is not followed; that product is its count. */
    private const FEW = 100_000;

    /** Encodings whose bytes below 64 are the characters they are in ASCII, wherever they stand. */
    private const ASCII_BASED = '/^(?:utf-?8|utf-?16|us-ascii|ascii|iso-?8859-[0-9]+|latin[0-9]|(?:windows-|cp)125[0-9]|koi8-[a-z]+|shift_jis|sjis|gbk|gb2312|gb18030|big5|euc-[a-z]+)$/iD';

    private const DECLARATION = '/\G<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"[0-9.]+"|\'[0-9.]+\')'
        . '(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(["\'])([A-Za-z0-9._:-]+)\1)?'
        . '(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(["\'])(?:yes|no)\3)?[ \t\r\n]*\?>/';

    /**
     * @param  int  $lookups  of the parts of this file checked before
     * @return int the namespace lookups of the file with this part
     *
     * @throws ArchiveRefused `archive_limit` past `$maxAttributes` on one element or `$maxLookups`
     *   in the file, `archive_unsupported` for a part in an encoding this cannot read
     */
    public static function check(string $xml, int $maxAttributes, int $maxLookups, int $lookups = 0): int
    {
        if (strlen($xml) <= min(self::SHORT, self::SHORTEST * $maxAttributes)) {
            return $lookups;
        }
        $text = self::asciiText($xml) ?? self::refuse();
        $count = self::attributesPast($text, $maxAttributes);
        if ($count !== null) {
            self::refuse('maxAttributes', $maxAttributes, $count);
        }
        $lookups += self::lookups($text);

        return $lookups > $maxLookups ? self::refuse('maxNamespaceLookups', $maxLookups, $lookups) : $lookups;
    }

    /** One limit exceeded, or without one an encoding this cannot read. */
    private static function refuse(?string $limit = null, int $max = 0, int $actual = 0): never
    {
        throw $limit === null
            ? new ArchiveRefused('archive_unsupported', detail: 'a part is in an encoding that these files do not use')
            : ArchiveRefused::overLimit($limit, $max, $actual);
    }

    /**
     * The namespace declarations in scope, added up over the elements and attributes: at every
     * `<` that begins no end tag and every `=`, wherever it stands. Never fewer than there are.
     */
    private static function lookups(string $text): int
    {
        $length = strlen($text);
        $declared = substr_count($text, 'xmlns');
        if ($declared * self::names($text, 0, $length) <= self::FEW) {
            return $declared * self::names($text, 0, $length);
        }
        $lookups = 0;
        $last = (int) strrpos($text, 'xmlns'); // past it the scope only shrinks
        $scope = 0; // the declarations in scope
        $around = []; // the same for each element around this place
        $at = 0;
        $stride = 256;
        while ($at < $length) {
            if ($at > $last) {
                return $lookups + self::lookupsAnywhere($text, $at, $scope);
            }
            if ($text[$at] !== '<' || ($text[$at + 1] ?? '') !== '/') {
                $plain = $stride > 0 ? preg_match(self::PLAIN_RUN, substr($text, $at, $stride), $m) : 0;
                if ($plain === 1) {
                    $lookups += $scope === 0 ? 0 : $scope * self::names($m[0], 0, strlen($m[0]));
                    $at += strlen($m[0]);
                    $stride = min(65536, max(256, 2 * strlen($m[0]))); // a copy each time, so no longer than of use

                    continue;
                }
                $stride = $plain === false || $stride === 0 ? 0 : 256; // false is past pcre.backtrack_limit
            }
            // The tags of the next few KB, or one that is longer than that.
            if (! preg_match_all(self::TAG, substr($text, $at, 4096), $tags, PREG_SET_ORDER) && preg_match(self::TAG, $text, $tag, 0, $at) === 1) {
                $tags = [$tag];
            }
            foreach ($tags as [$tag, $end, $own, $empty, $after]) {
                if ($end !== '' ? $around === [] : count($around) >= self::DEEPEST) {
                    return $lookups + self::lookupsAnywhere($text, $at, $scope);
                }
                if ($end !== '') {
                    $scope = array_pop($around);
                } else {
                    $inside = $scope + self::declarations($own);
                    $lookups += $inside * (1 + substr_count($own, '='));
                    if ($empty === '') {
                        $around[] = $scope;
                        $scope = $inside;
                    }
                }
                $lookups += $after === '' ? 0 : $scope * substr_count($after, '=');
                $at += strlen($tag);
                if ($at > $last) {
                    break;
                }
            }
            if ($tags === []) {
                $end = $text[$at] === '<' ? self::textEnd($text, $at) : (strpos($text, '<', $at) ?: $length);
                if ($end === null) {
                    return $lookups + self::lookupsAnywhere($text, $at, $scope);
                }
                $lookups += $scope * self::names($text, $at, $end);
                $at = $end;
            }
        }

        return $lookups;
    }

    /** The lookups from a place on where the markup is not certain: as if every declaration to come were in scope from there. */
    private static function lookupsAnywhere(string $text, int $at, int $scope): int
    {
        return ($scope + substr_count($text, 'xmlns', $at)) * self::names($text, $at, strlen($text));
    }

    /** How many of a tag's attributes declare a namespace. */
    private static function declarations(string $attributes): int
    {
        if (! str_contains($attributes, 'xmlns')) {
            return 0;
        }

        return substr_count($attributes, '=') === 1 && str_starts_with(ltrim($attributes), 'xmlns') ? 1 : (int) preg_match_all(self::DECLARATIONS, $attributes);
    }

    /** At least the elements and attributes that begin between two places. */
    private static function names(string $text, int $from, int $to): int
    {
        return substr_count($text, '<', $from, $to - $from) - substr_count($text, '</', $from, $to - $from) + substr_count($text, '=', $from, $to - $from);
    }

    /** The attributes of the first tag with more than `$max`, or null. */
    private static function attributesPast(string $text, int $max): ?int
    {
        $length = strlen($text);
        $long = self::SHORTEST * $max;
        $at = 0;
        $read = 0; // how far the markup was followed
        $run = '/<[^!?\/<][^<]{' . min($long - 1, 65000) . '}/';
        while (preg_match($run, $text, $m, PREG_OFFSET_CAPTURE, $at) !== 0 && ($at = $m[0][1] ?? strpos($text, '<', $at)) !== false && $length - $at > $long) {
            $tag = $at++;
            $end = strpos($text, '<', $at);
            if (($end === false ? $length : $end) - $at < $long || str_contains('!?/', $text[$at]) || $tag < $read) {
                continue;
            }
            $name = strcspn($text, " \t\r\n>", $at, ($end === false ? $length : $end) - $at);
            $count = preg_match_all('/\G' . self::ATTRIBUTE . '/', substr($text, $at + $name, ($end === false ? $length : $end) - $at - $name));
            if ($count === false || $count > $max) {
                $read = self::textAround($text, $read, $tag);
                if ($read === null) {
                    return $count === false ? $max + 1 : $count;
                }
            }
        }

        return null;
    }

    /**
     * Where the comment, CDATA section or instruction that holds the `<` at `$tag` ends,
     * following the markup from `$at`; null when none does, or when that is not certain.
     */
    private static function textAround(string $text, int $at, int $tag): ?int
    {
        while (($at = strpos($text, '<', $at)) !== false && $at < $tag) {
            $end = self::textEnd($text, $at);
            if ($end !== null && $end > $tag) {
                return $end;
            }
            if ($end === null && preg_match(self::TAG, $text, $m, 0, $at) !== 1) {
                return null;
            }
            $at = $end ?? $at + strlen($m[0]);
        }

        return null;
    }

    /** Where the comment, CDATA section or instruction that begins at `$at` ends; null when none does, or when that is not certain. */
    private static function textEnd(string $text, int $at): ?int
    {
        if (preg_match('/\G(?:<!--|<!\[CDATA\[|<\?(?=[A-Za-z_]))/', $text, $m, 0, $at) !== 1) {
            return null;
        }
        $close = self::TEXT_ENDS[$m[0]];
        $end = strpos($text, $close, $at + strlen($m[0]));

        return $end === false || $end - $at > self::LONGEST_TEXT ? null : $end + strlen($close);
    }

    /** The part with its markup in ASCII bytes, or null when the parser may read it as something else than is seen here. */
    private static function asciiText(string $xml): ?string
    {
        $wide = match (true) {
            str_starts_with($xml, "\xFF\xFE"), preg_match('/^<\x00[^\x00]\x00/', $xml) === 1 => 'le',
            str_starts_with($xml, "\xFE\xFF"), preg_match('/^\x00<\x00[^\x00]/', $xml) === 1 => 'be',
            default => '',
        };
        if ($wide === '') {
            // A NUL here is UTF-32, and this is `<?xml` in EBCDIC, which libxml knows by sight.
            if (str_contains(substr($xml, 0, 4), "\0") || str_starts_with($xml, "\x4C\x6F\xA7\x94")) {
                return null;
            }
            $from = str_starts_with($xml, "\xEF\xBB\xBF") ? 3 : 0;
            $encodings = self::ASCII_BASED;
        } else {
            $xml = self::narrow($xml, $wide === 'le');
            $from = 0;
            $encodings = '/^utf-?(?:8|16(?:' . $wide . ')?)$/iD';
        }
        if ($xml === null || preg_match('/\G<\?xml[ \t\r\n]/', $xml, $m, 0, $from) !== 1) {
            return $xml;
        }
        if (preg_match(self::DECLARATION, $xml, $m, 0, $from) !== 1) {
            return null;
        }

        return ($m[2] ?? '') === '' || preg_match($encodings, $m[2]) === 1 ? $xml : null;
    }

    /** UTF-16 with one byte for a character: itself when it is ASCII, else one that is not. */
    private static function narrow(string $xml, bool $little): ?string
    {
        $bom = str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF") ? 2 : 0;
        $ascii = $little ? '[\x00-\x7F]\x00' : '\x00[\x00-\x7F]';

        return preg_replace_callback(
            '/\G(?:((?:' . $ascii . ')++)|(?:(?!' . $ascii . ')[\x00-\xFF]{2})++)/',
            static fn (array $m): string => isset($m[1]) ? str_replace("\0", '', $m[1]) : str_repeat("\x80", intdiv(strlen($m[0]), 2)),
            substr($xml, $bom),
        );
    }
}
