<?php

declare(strict_types=1);

use LastWord\Archive\XmlBudget;
use LastWord\Exceptions\ArchiveRefused;

function shape_budget(): XmlBudget
{
    return new XmlBudget(array_fill_keys(['maxModelElements', 'maxStructureElements', 'maxStyles', 'maxTotalAttributes'], 10000000));
}

function shape_clock(): float
{
    if (function_exists('getrusage') && is_array($usage = getrusage())) {
        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'])
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000000;
    }

    return hrtime(true) / 1000000000;
}

it('keeps all 32 supplied malformed shapes', function (): void {
    expect(json_decode((string) file_get_contents(__DIR__.'/../fixtures/reader-word-shapes.json'), true, 512, JSON_THROW_ON_ERROR))->toHaveCount(32);
});

it('keeps malformed resource scans linear for every shape and encoding', function (string $unit, string $prefix, string $encoding): void {
    $elapsed = static function (int $size) use ($unit, $prefix, $encoding): float {
        $xml = '<w:document>'.$prefix.str_repeat($unit, $size);
        if ($encoding !== 'UTF-8') {
            $xml = ($encoding === 'UTF-16LE' ? "\xFF\xFE" : "\xFE\xFF").mb_convert_encoding($xml, $encoding, 'UTF-8');
        }
        $samples = [];
        for ($i = 0; $i < 2; $i++) {
            $budget = shape_budget();
            $start = shape_clock();
            $budget->check($xml, 'part.xml');
            $samples[] = shape_clock() - $start;
        }

        return min($samples);
    };
    $small = $elapsed(5000);
    $large = $elapsed(20000);
    expect($large)->toBeLessThan(max(0.15, $small * 8));
})->with(function (): array {
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/reader-word-shapes.json'), true, 512, JSON_THROW_ON_ERROR);
    $rows = [];
    foreach ($cases as $name => [$unit, $prefix]) {
        foreach (['UTF-8', 'UTF-16LE', 'UTF-16BE'] as $encoding) {
            $rows[$name.' '.$encoding] = [$unit, $prefix, $encoding];
        }
    }

    return $rows;
});

it('counts an element immediately after broken closing tags', function (): void {
    $budget = new XmlBudget(['maxModelElements' => 100, 'maxStructureElements' => 1, 'maxStyles' => 100, 'maxTotalAttributes' => 100]);
    expect(fn () => $budget->check('<root>'.str_repeat('</a', 21).'<p/>', 'part.xml'))
        ->toThrow(ArchiveRefused::class, 'maxStructureElements');
});

it('does not end a style scope at a matched name with no closing delimiter', function (): void {
    $budget = new XmlBudget(['maxModelElements' => 100, 'maxStructureElements' => 100, 'maxStyles' => 2, 'maxTotalAttributes' => 100]);
    expect(fn () => $budget->check('<styles></styles<p/><p/>', 'part.xml'))
        ->toThrow(ArchiveRefused::class, 'maxStyles');
});
