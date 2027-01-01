<?php

declare(strict_types=1);

namespace LastWord\Reader {
    function json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
    {
        if (\ReaderWeightProbe::$active && is_array($value)) {
            $count = static function (array $one) use (&$count): int {
                $nodes = 1;
                foreach ($one as $child) if (is_array($child)) $nodes += $count($child);

                return $nodes;
            };
            \ReaderWeightProbe::$largest = max(\ReaderWeightProbe::$largest, $count($value));
        }

        return \json_encode($value, $flags, $depth);
    }
}

namespace {
    final class ReaderWeightProbe
    {
        public static bool $active = false;

        public static int $largest = 0;
    }

    require __DIR__ . '/../../vendor/autoload.php';
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
    $bare = static function (array $node) use (&$bare): array {
        if (($node['type'] ?? null) === 'image') unset($node['src']);
        foreach ($node as $key => $value) if (is_array($value)) $node[$key] = $bare($value);

        return $node;
    };
    $cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/reader-weight.json'), true, 512, JSON_THROW_ON_ERROR);
    $method = new ReflectionMethod(\LastWord\Reader\DocxReader::class, 'weight');
    $equal = true;
    foreach ($cases as $case) {
        $expected = strlen((string) \json_encode($bare($case), $flags, 4096));
        ReaderWeightProbe::$active = true;
        $actual = $method->invoke(null, $case);
        ReaderWeightProbe::$active = false;
        $equal = $equal && $actual === $expected;
    }
    echo \json_encode(['equal' => $equal, 'largestContainer' => ReaderWeightProbe::$largest], JSON_THROW_ON_ERROR), "\n";
}
