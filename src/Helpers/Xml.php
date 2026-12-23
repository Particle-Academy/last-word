<?php

declare(strict_types=1);

namespace LastWord\Helpers;

/**
 * XML escaping, and the only place it is done. The DOCX writer builds XML by string
 * concatenation rather than DOMDocument — WordprocessingML output is verbose
 * and mostly literal, so string templates are much clearer than a tree of
 * `createElementNS` calls. These helpers cover the few places we
 * interpolate user-supplied content.
 *
 * Both also drop the characters XML 1.0 cannot hold, escaped or not (its `Char`
 * production: U+0000-U+001F but for tab, line feed and carriage return, the
 * surrogates, U+FFFE and U+FFFF). One of them anywhere makes a whole part
 * unreadable. A vertical tab or form feed between two words becomes a space, so the
 * words stay two. Bytes that are not UTF-8 become U+FFFD.
 */
final class Xml
{
    private const FORBIDDEN = '/[^\x{0009}-\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    /** Escape for XML text content. */
    public static function text(string $s): string
    {
        return self::allowed(htmlspecialchars($s, ENT_XML1 | ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** Escape for XML attribute values (also escapes quotes). */
    public static function attr(string $s): string
    {
        return self::allowed(htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private static function allowed(string $escaped): string
    {
        $escaped = (string) preg_replace(self::FORBIDDEN, '', $escaped);
        if (strpbrk($escaped, "\v\f") === false) {
            return $escaped;
        }

        return strtr((string) preg_replace('/(?<=\S)[\v\f]++(?=\S)/', ' ', $escaped), ["\v" => '', "\f" => '']);
    }

    /** Produce the standard XML declaration used at the top of every DOCX part. */
    public static function declaration(bool $standalone = true): string
    {
        $sa = $standalone ? ' standalone="yes"' : '';

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"{$sa}?>" . "\n";
    }
}
