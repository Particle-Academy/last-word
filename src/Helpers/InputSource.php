<?php

declare(strict_types=1);

namespace LastWord\Helpers;

/** @internal An explicit source never falls back to the other interpretation. */
final class InputSource
{
    public static function mode(array $options): ?string
    {
        if (! array_key_exists('source', $options)) {
            return null;
        }
        if (! in_array($options['source'], ['bytes', 'path'], true)) {
            throw new \InvalidArgumentException('source must be "bytes" or "path".');
        }

        return $options['source'];
    }

    public static function isScheme(string $input): bool
    {
        return preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://~', $input) === 1;
    }

    public static function isPath(string $input, array $options = [], bool $guess = true): bool
    {
        $mode = self::mode($options);
        if ($mode === 'bytes') {
            return false;
        }
        if (self::isScheme($input) || str_contains($input, "\0") || strlen($input) > 4096) {
            if ($mode === 'path') {
                throw new \RuntimeException('The source path is not a readable local file.');
            }

            return false;
        }
        if ($mode === null && ! $guess) {
            return false;
        }
        $exists = is_file($input);
        if ($mode === 'path' && ! $exists) {
            throw new \RuntimeException('The source path is not a readable local file.');
        }

        return $exists;
    }

    public static function without(array $options): array
    {
        self::mode($options);
        unset($options['source']);

        return $options;
    }
}
