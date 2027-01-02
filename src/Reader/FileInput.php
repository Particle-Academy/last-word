<?php

declare(strict_types=1);

namespace LastWord\Reader;

use LastWord\Exceptions\ArchiveRefused;

/** @internal Bounded local input for ZIP and legacy document formats. */
final class FileInput
{
    private const MAX_BYTES = 67108864;

    public static function read(string $path, ?int $maxBytes = null): string
    {
        $maxBytes ??= self::MAX_BYTES;
        if ($maxBytes < 1) {
            throw new ArchiveRefused('archive_limits');
        }
        $windowsDrive = strlen($path) >= 3 && preg_match('/^[a-zA-Z]$/', $path[0]) === 1 && $path[1] === ':' && in_array($path[2], ['/', chr(92)], true);
        if (str_contains($path, "\0") || (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $path) === 1 && ! $windowsDrive) || ! is_file($path)) {
            throw new ArchiveRefused('archive_path');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new ArchiveRefused('archive_io');
        }
        try {
            $stat = fstat($stream);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new ArchiveRefused('archive_path');
            }
            if ($stat['size'] > $maxBytes) {
                throw ArchiveRefused::overLimit('maxArchiveBytes', $maxBytes, $stat['size']);
            }
            $bytes = '';
            while (! feof($stream)) {
                $chunk = fread($stream, min(65536, $maxBytes - strlen($bytes)) + 1);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new ArchiveRefused('archive_io');
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $maxBytes) {
                    throw ArchiveRefused::overLimit('maxArchiveBytes', $maxBytes, strlen($bytes));
                }
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}
