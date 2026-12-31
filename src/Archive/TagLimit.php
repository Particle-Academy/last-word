<?php

declare(strict_types=1);

namespace LastWord\Archive;

use LastWord\Exceptions\ArchiveRefused;

/**
 * Refuses a part with too many attributes on one element, BEFORE libxml sees it:
 * libxml compares each attribute of an element with all the others, so the time
 * grows with the square of their number.
 *
 * What counts is what the parser does, on malformed parts too, because it goes on
 * after most errors. So this does not follow the markup from tag to tag, where one
 * thing read differently hides all that comes after. Every `<` is taken by itself:
 * an attribute cannot hold a `<`, so a tag with too many is a long run without one,
 * and what the parser takes from it is one well-formed attribute after another.
 * Only a tag found that way is looked at in its place, and it is let through when it
 * is certainly text: in a comment, a CDATA section or a processing instruction, with
 * nothing malformed before it.
 *
 * Dark Slide and Last Word carry the same class; the two are meant to stay the same.
 *
 * @internal
 */
final class TagLimit
{
    private const NAME = '[^ \t\r\n=<>"\'\/]++';

    private const ATTRIBUTE = '[ \t\r\n]++' . self::NAME . '[ \t\r\n]*+=[ \t\r\n]*+(?:"[^"<]*+"|\'[^\'<]*+\')';

    /** An attribute with the blank before it takes this many characters at least: ` a=""`. */
    private const SHORTEST = 5;

    /** libxml gives up on a longer comment, CDATA section or instruction, and reads on inside it. */
    private const LONGEST_TEXT = 10_000_000;

    /** Encodings whose bytes below 64 are the characters they are in ASCII, wherever they stand. */
    private const ASCII_BASED = '/^(?:utf-?8|utf-?16|us-ascii|ascii|iso-?8859-[0-9]+|latin[0-9]|(?:windows-|cp)125[0-9]|koi8-[a-z]+|shift_jis|sjis|gbk|gb2312|gb18030|big5|euc-[a-z]+)$/iD';

    private const DECLARATION = '/\G<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"[0-9.]+"|\'[0-9.]+\')'
        . '(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(["\'])([A-Za-z0-9._:-]+)\1)?'
        . '(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(["\'])(?:yes|no)\3)?[ \t\r\n]*\?>/';

    /**
     * @throws ArchiveRefused `archive_limit` past `$max` attributes, `archive_unsupported` for a
     *   part that could hold as many in an encoding this cannot read
     */
    public static function check(string $xml, int $max): void
    {
        if (strlen($xml) <= self::SHORTEST * $max) {
            return;
        }
        $text = self::asciiText($xml)
            ?? throw new ArchiveRefused('archive_unsupported', detail: 'a part is in an encoding that these files do not use');
        $count = self::attributesPast($text, $max);
        if ($count !== null) {
            throw ArchiveRefused::overLimit('maxAttributes', $max, $count);
        }
    }

    /** The attributes of the first tag with more than `$max`, or null. */
    private static function attributesPast(string $text, int $max): ?int
    {
        $length = strlen($text);
        $long = self::SHORTEST * $max;
        $at = 0;
        $read = 0; // how far the markup was followed
        while (($at = strpos($text, '<', $at)) !== false && $length - $at > $long) {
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
            [$open, $close] = match (true) {
                substr_compare($text, '<!--', $at, 4) === 0 => [4, '-->'],
                substr_compare($text, '<![CDATA[', $at, 9) === 0 => [9, ']]>'],
                preg_match('/\G<\?[A-Za-z_]/', $text, $m, 0, $at) === 1 => [2, '?>'],
                default => [0, ''],
            };
            if ($open > 0) {
                $end = strpos($text, $close, $at + $open);
                if ($end === false || $end - $at > self::LONGEST_TEXT) {
                    return null;
                }
                $at = $end + strlen($close);
                if ($at > $tag) {
                    return $at;
                }
            } elseif (preg_match('/\G<(?:\/' . self::NAME . '|(?![!?])' . self::NAME . '(?:' . self::ATTRIBUTE . ')*+(?:[ \t\r\n]*+\/)?)[ \t\r\n]*+>/', $text, $m, 0, $at) === 1) {
                $at += strlen($m[0]);
            } else {
                return null;
            }
        }

        return null;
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
