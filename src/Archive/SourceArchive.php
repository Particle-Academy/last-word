<?php

declare(strict_types=1);

namespace LastWord\Archive;

use LastWord\Exceptions\ArchiveRefused;
use ZipArchive;

/** @internal Immutable, bounded reader input; retains opaque bytes and never extracts files. */
final class SourceArchive
{
    private const DEFAULTS = [
        'maxArchiveBytes' => 67108864, 'maxEntries' => 16384, 'maxPartBytes' => 67108864,
        'maxExpandedBytes' => 268435456, 'maxCompressionRatio' => 1000,
        // On one XML element, namespace declarations included.
        'maxAttributes' => 256,
        // The namespace declarations in scope, added up over the elements and attributes of a file.
        'maxNamespaceLookups' => 250_000_000,
        'maxStructureElements' => 2_000_000,
        'maxStyles' => 100_000,
        'maxTotalAttributes' => 2_500_000,
        'maxModelElements' => 400_000,
    ];

    private function __construct(
        private readonly string $original,
        private readonly array $parts,
        private readonly array $records = [],
        private readonly string $comment = '',
        private readonly array $limits = self::DEFAULTS,
    ) {}

    /** @var array<string, true> the parts {@see read()} has checked */
    private array $checked = [];

    /** Their namespace lookups together. */
    private int $lookups = 0;

    private ?XmlBudget $budget = null;

    public static function fromPath(string $path, array $limits = []): self
    {
        $limits = self::limits($limits);
        $windowsDrive = strlen($path) >= 3 && preg_match('/^[a-zA-Z]$/', $path[0]) === 1 && $path[1] === ':' && in_array($path[2], ['/', chr(92)], true);
        if (str_contains($path, "\0") || (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $path) === 1 && ! $windowsDrive)) {
            throw new ArchiveRefused('archive_path');
        }
        if (! is_file($path)) {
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
            if ($stat['size'] > $limits['maxArchiveBytes']) {
                throw ArchiveRefused::overLimit('maxArchiveBytes', $limits['maxArchiveBytes'], $stat['size']);
            }
            $bytes = stream_get_contents($stream, $limits['maxArchiveBytes'] + 1);
            if (! is_string($bytes)) {
                throw new ArchiveRefused('archive_io');
            }

            return self::open($bytes, $limits);
        } finally {
            fclose($stream);
        }
    }

    public static function open(string $bytes, array $limits = [], ?string $tempDir = null): self
    {
        $limits = self::limits($limits);
        if (strlen($bytes) > $limits['maxArchiveBytes']) {
            throw ArchiveRefused::overLimit('maxArchiveBytes', $limits['maxArchiveBytes'], strlen($bytes));
        }
        [$records, $comment] = self::index($bytes, $limits);

        return self::decode($bytes, $records, $comment, $tempDir, $limits);
    }

    private static function limits(array $limits): array
    {
        foreach ($limits as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS) || ! is_int($value) || $value < 1) {
                throw new ArchiveRefused('archive_limits');
            }
        }

        return $limits + self::DEFAULTS;
    }

    private static function decode(string $bytes, array $records, string $comment, ?string $tempDir, array $limits): self
    {
        $directory = $tempDir ?? sys_get_temp_dir();
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new ArchiveRefused('archive_io');
        }
        $path = tempnam($directory, 'office_source_');
        if ($path === false) {
            throw new ArchiveRefused('archive_io');
        }
        $zip = new ZipArchive;
        $opened = false;
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new ArchiveRefused('archive_io');
            }
            if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $opened = true;
            if ($zip->numFiles !== count($records)) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $parts = [];
            foreach ($records as $i => $record) {
                // The extra byte detects forged sizes without an unbounded native allocation.
                $part = self::readEntry($zip, $i, $record['size'] + 1);
                if (! is_string($part) || strlen($part) !== $record['size'] || crc32($part) !== $record['crc']) {
                    throw new ArchiveRefused('archive_corrupt');
                }
                $parts[$record['name']] = $part;
            }

            return new self($bytes, $parts, $records, $comment, $limits);
        } finally {
            if ($opened) {
                $zip->close();
            }
            unlink($path);
        }
    }

    /** False for an unreadable entry. PHP's own CRC warning is dropped here: the caller refuses the archive. */
    private static function readEntry(ZipArchive $zip, int $index, int $limit): string|false
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $zip->getFromIndex($index, $limit);
        } finally {
            restore_error_handler();
        }
    }

    public function names(): array
    {
        return array_map(static fn ($name): string => (string) $name, array_keys($this->parts));
    }

    /**
     * A part to be parsed as XML, or null when there is none.
     *
     * @throws ArchiveRefused when an element of it has more attributes than `maxAttributes`, or
     *                        it takes the file past `maxNamespaceLookups`: {@see TagLimit}
     */
    public function read(string $name): ?string
    {
        $part = $this->parts[$name] ?? null;
        if ($part !== null && ! isset($this->checked[$name])) {
            $this->lookups = TagLimit::check($part, $this->limits['maxAttributes'], $this->limits['maxNamespaceLookups'], $this->lookups);
            ($this->budget ??= new XmlBudget($this->limits))->check($part, $name);
            $this->checked[$name] = true;
        }

        return $part;
    }

    /** A part that nothing parses, such as a picture. */
    public function raw(string $name): ?string
    {
        return $this->parts[$name] ?? null;
    }

    public function toBytes(): string
    {
        return $this->original;
    }

    /**
     * Verified member records in central-directory order: where each local
     * record starts and ends in {@see toBytes()} (data descriptor included),
     * and where its central record sits. Lets a caller copy a member as raw
     * bytes, which is what keeps a part byte-identical without re-encoding it.
     *
     * @return list<array{name: string, size: int, crc: int, local: int, finish: int, central: int, centralLength: int, flags: int, method: int, localExtra: int}>
     */
    public function entries(): array
    {
        return $this->records;
    }

    /** The archive comment, verbatim. */
    public function comment(): string
    {
        return $this->comment;
    }

    private static function index(string $bytes, array $limits): array
    {
        $length = strlen($bytes);
        $end = null;
        for ($at = $length - 22; $at >= max(0, $length - 65557); $at--) {
            if (substr($bytes, $at, 4) === "PK\x05\x06" && $at + 22 + self::u16($bytes, $at + 20) === $length
                && (self::u32($bytes, $at + 16) + self::u32($bytes, $at + 12) === $at
                    || ($at >= 20 && self::u32($bytes, $at - 20) === 0x07064B50))) {
                $end = $at;
                break;
            }
        }
        if ($end === null) {
            throw new ArchiveRefused('archive_corrupt');
        }
        [$count, $directory, $directoryEnd] = self::directory($bytes, $end);
        if ($count > $limits['maxEntries']) {
            throw ArchiveRefused::overLimit('maxEntries', $limits['maxEntries'], $count);
        }
        if ($directoryEnd - $directory < $count * 46) {
            throw new ArchiveRefused('archive_corrupt');
        }
        $records = $seen = $regions = [];
        $expanded = 0;
        $at = $directory;
        for ($i = 0; $i < $count; $i++) {
            self::bounds($bytes, $at, 46, $directoryEnd);
            if (self::u32($bytes, $at) !== 0x02014B50) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $version = self::u16($bytes, $at + 6);
            $flags = self::u16($bytes, $at + 8);
            $method = self::u16($bytes, $at + 10);
            $crc = self::u32($bytes, $at + 16);
            $nameLength = self::u16($bytes, $at + 28);
            $extraLength = self::u16($bytes, $at + 30);
            $commentLength = self::u16($bytes, $at + 32);
            if (($flags & ~0x080E) !== 0 || ! in_array($method, [0, 8], true)
                || ($method === 0 && ($flags & 6) !== 0) || $version > 45) {
                throw new ArchiveRefused('archive_unsupported');
            }
            self::bounds($bytes, $at + 46, $nameLength + $extraLength + $commentLength, $directoryEnd);
            $name = substr($bytes, $at + 46, $nameLength);
            self::name($name, $flags);
            if (isset($seen[$name])) {
                throw new ArchiveRefused('archive_duplicate');
            }
            $seen[$name] = true;
            $central64 = self::extra($bytes, $at + 46 + $nameLength, $extraLength);
            $values = [self::u32($bytes, $at + 24), self::u32($bytes, $at + 20), self::u32($bytes, $at + 42), self::u16($bytes, $at + 34)];
            $offset = 0;
            foreach ($values as $key => $value) {
                if ($value === ($key === 3 ? 0xFFFF : 0xFFFFFFFF)) {
                    if ($central64 === null || $version < 45) {
                        throw new ArchiveRefused('archive_corrupt');
                    }
                    $width = $key === 3 ? 4 : 8;
                    self::bounds($central64, $offset, $width);
                    $values[$key] = $width === 4 ? self::u32($central64, $offset) : self::u64($central64, $offset);
                    $offset += $width;
                }
            }
            if ($central64 !== null && $offset !== strlen($central64)) {
                throw new ArchiveRefused('archive_corrupt');
            }
            [$size, $compressed, $local, $disk] = $values;
            if ($disk !== 0) {
                throw new ArchiveRefused('archive_unsupported');
            }
            $expanded += $size;
            if ($expanded > 9007199254740991) {
                throw new ArchiveRefused('archive_corrupt');
            }
            if ($size > $limits['maxPartBytes']) {
                throw ArchiveRefused::overLimit('maxPartBytes', $limits['maxPartBytes'], $size);
            }
            if ($expanded > $limits['maxExpandedBytes']) {
                throw ArchiveRefused::overLimit('maxExpandedBytes', $limits['maxExpandedBytes'], $expanded);
            }
            if ($size > max(1, $compressed) * $limits['maxCompressionRatio']) {
                throw ArchiveRefused::overLimit('maxCompressionRatio', $limits['maxCompressionRatio'], intdiv($size + max(1, $compressed) - 1, max(1, $compressed)));
            }
            if ($method === 0 && $compressed !== $size) {
                throw new ArchiveRefused('archive_corrupt');
            }
            self::bounds($bytes, $local, 30, $directory);
            if (self::u32($bytes, $local) !== 0x04034B50 || self::u16($bytes, $local + 4) !== $version
                || self::u16($bytes, $local + 6) !== $flags || self::u16($bytes, $local + 8) !== $method) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $localName = self::u16($bytes, $local + 26);
            $localExtra = self::u16($bytes, $local + 28);
            $start = $local + 30 + $localName + $localExtra;
            self::bounds($bytes, $local + 30, $localName + $localExtra + $compressed, $directory);
            if (substr($bytes, $local + 30, $localName) !== $name) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $local64 = self::extra($bytes, $local + 30 + $localName, $localExtra);
            if ($local64 !== null && (strlen($local64) !== 16 || $version < 45)) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $streamed = ($flags & 8) !== 0;
            foreach ([14 => $crc, 18 => $compressed, 22 => $size] as $field => $expected) {
                $value = self::u32($bytes, $local + $field);
                if ($field !== 14 && $value === 0xFFFFFFFF) {
                    if ($local64 === null) {
                        throw new ArchiveRefused('archive_corrupt');
                    }
                    $value = self::u64($local64, $field === 22 ? 0 : 8);
                }
                if ($value !== $expected && ! ($streamed && $value === 0)) {
                    throw new ArchiveRefused('archive_corrupt');
                }
            }
            if ($local64 !== null) {
                foreach ([0 => $size, 8 => $compressed] as $field => $expected) {
                    $value = self::u64($local64, $field);
                    if ($value !== $expected && ! ($streamed && $value === 0)) {
                        throw new ArchiveRefused('archive_corrupt');
                    }
                }
            }
            $finish = $start + $compressed;
            if ($streamed) {
                $finish = self::descriptor($bytes, $finish, $directory, $crc, $compressed, $size, $local64 !== null || $central64 !== null);
            }
            $records[] = ['name' => $name, 'size' => $size, 'crc' => $crc, 'local' => $local, 'finish' => $finish,
                'central' => $at, 'centralLength' => 46 + $nameLength + $extraLength + $commentLength,
                'flags' => $flags, 'method' => $method, 'localExtra' => $localExtra];
            $regions[] = [$local, $finish];
            $at += 46 + $nameLength + $extraLength + $commentLength;
        }
        if ($at !== $directoryEnd) {
            throw new ArchiveRefused('archive_corrupt');
        }
        usort($regions, static fn ($a, $b): int => $a[0] <=> $b[0]);
        $previous = 0;
        foreach ($regions as [$start, $finish]) {
            if ($start < $previous) {
                throw new ArchiveRefused('archive_corrupt');
            }
            $previous = $finish;
        }

        return [$records, substr($bytes, $end + 22, self::u16($bytes, $end + 20))];
    }

    /** ZIP64 replaces sentinel fields, never a conflicting ordinary value. */
    private static function directory(string $bytes, int $end): array
    {
        $count = self::u16($bytes, $end + 10);
        $size = self::u32($bytes, $end + 12);
        $directory = self::u32($bytes, $end + 16);
        if (self::u16($bytes, $end + 4) !== 0 || self::u16($bytes, $end + 6) !== 0) {
            throw new ArchiveRefused('archive_unsupported');
        }
        if ($end >= 20 && self::u32($bytes, $end - 20) === 0x07064B50) {
            $locator = $end - 20;
            if (self::u32($bytes, $locator + 4) !== 0 || self::u32($bytes, $locator + 16) !== 1) {
                throw new ArchiveRefused('archive_unsupported');
            }
            $record = self::u64($bytes, $locator + 8);
            self::bounds($bytes, $record, 56, $locator);
            $length = self::u64($bytes, $record + 4);
            if (self::u32($bytes, $record) !== 0x06064B50 || $length < 44 || $record + 12 + $length !== $locator) {
                throw new ArchiveRefused('archive_corrupt');
            }
            if (self::u16($bytes, $record + 14) > 45 || self::u32($bytes, $record + 16) !== 0 || self::u32($bytes, $record + 20) !== 0) {
                throw new ArchiveRefused('archive_unsupported');
            }
            $actual = [self::u64($bytes, $record + 24), self::u64($bytes, $record + 32), self::u64($bytes, $record + 40), self::u64($bytes, $record + 48)];
            foreach ([self::u16($bytes, $end + 8), $count, $size, $directory] as $i => $value) {
                if ($value !== ($i < 2 ? 0xFFFF : 0xFFFFFFFF) && $value !== $actual[$i]) {
                    throw new ArchiveRefused('archive_corrupt');
                }
            }
            if ($actual[0] !== $actual[1] || $actual[3] + $actual[2] !== $record) {
                throw new ArchiveRefused('archive_corrupt');
            }

            return [$actual[1], $actual[3], $record];
        }
        if (self::u16($bytes, $end + 8) !== $count || $count === 0xFFFF || $size === 0xFFFFFFFF
            || $directory === 0xFFFFFFFF || $directory + $size !== $end) {
            throw new ArchiveRefused('archive_corrupt');
        }

        return [$count, $directory, $end];
    }

    private static function name(string $name, int $flags): void
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, chr(92)) || str_contains($name, ':') || preg_match('//u', $name) !== 1) {
            throw new ArchiveRefused('archive_path');
        }
        for ($i = 0; $i < strlen($name); $i++) {
            $byte = ord($name[$i]);
            if ($byte < 32 || $byte === 127) {
                throw new ArchiveRefused('archive_path');
            }
            if ($byte > 127 && ($flags & 0x0800) === 0) {
                throw new ArchiveRefused('archive_unsupported');
            }
        }
        $parts = explode('/', str_ends_with($name, '/') ? substr($name, 0, -1) : $name);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new ArchiveRefused('archive_path');
            }
        }
    }

    /** The single ZIP64 payload, if present. Other opaque extra fields stay opaque. */
    private static function extra(string $bytes, int $start, int $length): ?string
    {
        $end = $start + $length;
        $zip64 = null;
        while ($start < $end) {
            self::bounds($bytes, $start, 4, $end);
            $id = self::u16($bytes, $start);
            $size = self::u16($bytes, $start + 2);
            self::bounds($bytes, $start + 4, $size, $end);
            if ($id === 0x9901) {
                throw new ArchiveRefused('archive_unsupported');
            }
            if ($id === 1) {
                if ($zip64 !== null) {
                    throw new ArchiveRefused('archive_corrupt');
                }
                $zip64 = substr($bytes, $start + 4, $size);
            }
            $start += 4 + $size;
        }

        return $zip64;
    }

    private static function descriptor(string $bytes, int $at, int $end, int $crc, int $compressed, int $size, bool $zip64): int
    {
        $length = $zip64 ? 20 : 12;
        foreach ([0, 4] as $prefix) {
            if ($at + $prefix + $length <= $end && ($prefix === 0 || self::u32($bytes, $at) === 0x08074B50)
                && self::u32($bytes, $at + $prefix) === $crc
                && ($zip64 ? self::same64($bytes, $at + $prefix + 4, $compressed) : self::u32($bytes, $at + $prefix + 4) === $compressed)
                && ($zip64 ? self::same64($bytes, $at + $prefix + 12, $size) : self::u32($bytes, $at + $prefix + 8) === $size)) {
                return $at + $prefix + $length;
            }
        }
        throw new ArchiveRefused('archive_corrupt');
    }

    /** Compare a descriptor candidate without interpreting a signature as a wide size. */
    private static function same64(string $bytes, int $at, int $value): bool
    {
        return self::u32($bytes, $at) === $value % 4294967296
            && self::u32($bytes, $at + 4) === intdiv($value, 4294967296);
    }

    /** Never round a wide integer into an apparently small offset or size. */
    private static function u64(string $bytes, int $at): int
    {
        $low = self::u32($bytes, $at);
        $high = self::u32($bytes, $at + 4);
        if ($high > 0x1FFFFF) {
            throw new ArchiveRefused('archive_corrupt');
        }

        return $low + $high * 4294967296;
    }

    private static function bounds(string $bytes, int $at, int $size, ?int $end = null): void
    {
        if ($at < 0 || $size < 0 || $at + $size > ($end ?? strlen($bytes)) || $at + $size > strlen($bytes)) {
            throw new ArchiveRefused('archive_corrupt');
        }
    }

    private static function u16(string $bytes, int $at): int
    {
        self::bounds($bytes, $at, 2);

        return unpack('v', substr($bytes, $at, 2))[1];
    }

    private static function u32(string $bytes, int $at): int
    {
        self::bounds($bytes, $at, 4);

        return unpack('V', substr($bytes, $at, 4))[1];
    }
}
