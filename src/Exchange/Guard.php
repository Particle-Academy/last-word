<?php

declare(strict_types=1);

namespace LastWord\Exchange;

/**
 * Injection guard, v1 (exchange SPEC section 10): strip the characters
 * fine-print's `AgentReadGuard::INVISIBLE` matches from every string taken
 * from a document, and count one `invisible-chars` finding per maximal run
 * removed.
 *
 * The count is all that is kept. A report never carries the text.
 */
final class Guard
{
    /** Zero-width, bidi embeddings/overrides/isolates, word joiners, BOM, Mongolian vowel separator, Arabic letter mark, Unicode tags. */
    public const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{180E}\x{061C}\x{E0000}-\x{E007F}]+/u';

    public const RULE = 'invisible-chars';

    /** @var array<string, int> */
    private array $counts = [];

    public function strip(mixed $s): string
    {
        $s = is_string($s) ? $s : (is_scalar($s) ? (string) $s : '');
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_scrub($s, 'UTF-8');
        }
        $n = 0;
        $out = preg_replace(self::INVISIBLE, '', $s, -1, $n);
        if ($out === null) {
            $out = self::withoutInvisible($s, $n);
        }
        if ($n > 0) {
            $this->counts[self::RULE] = ($this->counts[self::RULE] ?? 0) + $n;
        }

        return $out;
    }

    /** @return array<string, int> rule => count */
    public function counts(): array
    {
        return $this->counts;
    }

    /** Copy the findings into a report. */
    public function into(Report $report): void
    {
        foreach ($this->counts as $rule => $n) {
            $report->finding($rule, $n);
        }
    }

    /** Same characters and maximal-run count, without the pattern engine. */
    private static function withoutInvisible(string $text, int &$count): string
    {
        $map = self::invisibleMap();
        $out = '';
        $inside = false;
        $count = 0;
        $length = strlen($text);
        for ($at = 0; $at < $length;) {
            // strip() has already replaced invalid UTF-8; each step is one character.
            $byte = ord($text[$at]);
            $width = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
            $character = substr($text, $at, $width);
            $at += $width;
            if (isset($map[$character])) {
                if (! $inside) {
                    $count++;
                }
                $inside = true;
            } else {
                $inside = false;
                $out .= $character;
            }
        }

        return $out;
    }

    /** Derive byte keys from INVISIBLE's fixed code-point atoms/ranges, without regex. */
    private static function invisibleMap(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        $atoms = explode('\\x{', substr(self::INVISIBLE, 2, -4));
        array_shift($atoms);
        for ($i = 0; $i < count($atoms); $i++) {
            [$hex, $after] = explode('}', $atoms[$i], 2);
            $first = $last = (int) hexdec($hex);
            if ($after === '-') {
                $last = (int) hexdec(explode('}', $atoms[++$i], 2)[0]);
            }
            for ($point = $first; $point <= $last; $point++) {
                $character = $point < 0x800
                    ? chr(0xC0 | ($point >> 6)).chr(0x80 | ($point & 63))
                    : ($point < 0x10000
                        ? chr(0xE0 | ($point >> 12)).chr(0x80 | (($point >> 6) & 63)).chr(0x80 | ($point & 63))
                        : chr(0xF0 | ($point >> 18)).chr(0x80 | (($point >> 12) & 63)).chr(0x80 | (($point >> 6) & 63)).chr(0x80 | ($point & 63)));
                $map[$character] = true;
            }
        }

        return $map;
    }

}
