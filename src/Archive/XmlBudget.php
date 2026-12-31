<?php

declare(strict_types=1);

namespace LastWord\Archive;

use LastWord\Exceptions\ArchiveRefused;

/** @internal Bounds retained XML work before any tree is built. */
final class XmlBudget
{
    private int $structure = 0;

    private int $styles = 0;

    private int $attributes = 0;

    private int $models = 0;

    public function __construct(private readonly array $limits) {}

    public function check(string $xml, string $part): void
    {
        $styleFile = preg_match('~(?:^|/)(?:(?:styles|fontTable|numbering|theme[^/]*)\.xml$|theme/[^/]+\.xml$)~i', $part) === 1;
        $odfPart = basename($part) === 'content.xml';
        $text = self::markup($xml);
        if ($text === null) {
            // TagLimit already refuses large inputs in an unknown encoding.
            // For a short opaque input, every three bytes can begin at most
            // one element. Never turn an unreadable encoding into a bypass.
            $count = intdiv(strlen($xml) + 2, 3);
            for ($i = 0; $i < $count; $i++) {
                $this->element($styleFile);
            }

            return;
        }
        $length = strlen($text);
        $at = 0;
        $stack = [];
        $overflow = 0;
        $styleDepth = null;
        $certain = true;
        while (($open = strpos($text, '<', $at)) !== false) {
            $close = match (true) {
                substr_compare($text, '<!--', $open, 4) === 0 => ['-->', 4],
                substr_compare($text, '<![CDATA[', $open, 9) === 0 => [']]>', 9],
                substr_compare($text, '<?', $open, 2) === 0 => ['?>', 2],
                default => null,
            };
            if ($close !== null && $certain) {
                $end = strpos($text, $close[0], $open + $close[1]);
                // Beyond the strict parser's text ceiling, or after malformed
                // markup, count conservatively instead of hiding the tail.
                if ($end !== false && $end - $open <= 10000000) {
                    $at = $end + strlen($close[0]);

                    continue;
                }
                $certain = false;
            }
            $kind = $text[$open + 1] ?? '';
            if ($kind === '/') {
                $from = $open + 2;
                $end = $from + strcspn($text, " \t\r\n><", $from);
                $name = substr($text, $from, $end - $from);
                if ($end >= $length || $text[$end] === '<') {
                    $certain = false;
                }
                if ($overflow > 0) {
                    $overflow--;
                    $certain = false;
                } elseif (array_pop($stack) !== $name) {
                    $certain = false;
                }
                if ($styleDepth !== null && count($stack) + $overflow <= $styleDepth && $certain) {
                    $styleDepth = null;
                }
                $at = $end;

                continue;
            }
            if ($kind === '' || str_contains('!?', $kind)) {
                $at = $open + 1;

                continue;
            }
            $from = $open + 1;
            $size = strcspn($text, " \t\r\n/<>\"'", $from);
            if ($size === 0) {
                $certain = false;
                $at = $from;

                continue;
            }
            $name = substr($text, $from, $size);
            $local = substr($name, (int) (strrpos($name, ':') === false ? 0 : strrpos($name, ':') + 1));
            $ownStyle = in_array($local, ['styles', 'automatic-styles'], true);
            $model = in_array($local, ['p', 'r', 'tc'], true)
                || ($odfPart && in_array($local, ['h', 'span', 'table-cell', 'a'], true));
            $this->element($styleFile || $styleDepth !== null || $ownStyle, $model);
            $cursor = $from + $size;
            $closed = $empty = false;
            while ($cursor < $length) {
                $cursor += strspn($text, " \t\r\n", $cursor);
                if ($cursor >= $length || $text[$cursor] === '<') {
                    break;
                }
                if ($text[$cursor] === '>' || ($text[$cursor] === '/' && ($text[$cursor + 1] ?? '') === '>')) {
                    $empty = $text[$cursor] === '/';
                    $cursor += $empty ? 2 : 1;
                    $closed = true;

                    break;
                }
                $size = strcspn($text, " \t\r\n=/<>'\"", $cursor);
                if ($size === 0) {
                    $certain = false;
                    $cursor++;

                    continue;
                }
                $cursor += $size;
                $cursor += strspn($text, " \t\r\n", $cursor);
                if (($text[$cursor] ?? '') !== '=') {
                    $certain = false;

                    continue;
                }
                $this->attributes++;
                $this->over('maxTotalAttributes', $this->attributes);
                $cursor++;
                $cursor += strspn($text, " \t\r\n", $cursor);
                $quote = $text[$cursor] ?? '';
                if ($quote === '"' || $quote === "'") {
                    $cursor++;
                    $cursor += strcspn($text, $quote.'<', $cursor);
                    if (($text[$cursor] ?? '') === $quote) {
                        $cursor++;
                    } else {
                        $certain = false;

                        break;
                    }
                } else {
                    $certain = false;
                    $cursor += strcspn($text, " \t\r\n<>", $cursor);
                }
            }
            if ($closed && ! $empty) {
                if ($ownStyle && $styleDepth === null) {
                    $styleDepth = count($stack) + $overflow;
                }
                // Uncertain markup can look deeper than the actual XML. Bound
                // the stack, but keep counting the rest of the part.
                if ($overflow > 0 || count($stack) >= PartXml::MAX_DEPTH) {
                    $overflow++;
                    $certain = false;
                } else {
                    $stack[] = $name;
                }
            }
            $at = max($open + 1, $cursor);
        }
    }

    private function element(bool $style, bool $model = true): void
    {
        if ($style) {
            $this->over('maxStyles', ++$this->styles);
        } else {
            $this->over('maxStructureElements', ++$this->structure);
            if ($model) {
                $this->over('maxModelElements', ++$this->models);
            }
        }
    }

    private function over(string $name, int $actual): void
    {
        if ($actual > $this->limits[$name]) {
            throw ArchiveRefused::overLimit($name, $this->limits[$name], $actual);
        }
    }

    /** The same ASCII-markup view used by TagLimit, without decoding values. */
    private static function markup(string $xml): ?string
    {
        $little = str_starts_with($xml, "\xFF\xFE") || preg_match('/^<\x00[^\x00]\x00/', $xml) === 1;
        $big = str_starts_with($xml, "\xFE\xFF") || preg_match('/^\x00<\x00[^\x00]/', $xml) === 1;
        if ($little || $big) {
            $bom = str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF") ? 2 : 0;
            $ascii = $little ? '[\x00-\x7F]\x00' : '\x00[\x00-\x7F]';

            return preg_replace_callback(
                '/\G(?:((?:'.$ascii.')++)|(?:(?!'.$ascii.')[\x00-\xFF]{2})++)/',
                static fn (array $m): string => isset($m[1]) ? str_replace("\0", '', $m[1]) : str_repeat("\x80", intdiv(strlen($m[0]), 2)),
                substr($xml, $bom),
            );
        }
        if (str_contains(substr($xml, 0, 4), "\0") || str_starts_with($xml, "\x4C\x6F\xA7\x94")) {
            return null;
        }

        return $xml;
    }
}
