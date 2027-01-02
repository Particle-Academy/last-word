<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Archive\SourceArchive;
use LastWord\Exceptions\ArchiveRefused;
use LastWord\Reader\FileInput;

function readArchiveOptionCases(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/archive-options.json'), true, flags: JSON_THROW_ON_ERROR);
}

function expectReadArchiveLimit(callable $read, string $name, int $max): void
{
    try {
        $read();
    } catch (ArchiveRefused $error) {
        expect($error->reason)->toBe('archive_limit')
            ->and($error->limit)->toBe($name)->and($error->max)->toBe($max)
            ->and($error->actual)->toBeGreaterThan($max)
            ->and($error->getMessage())->toContain($name)->toContain((string) $max);

        return;
    }
    throw new RuntimeException('The selected read limit was ignored.');
}

it('has all five shared archive settings', function (): void {
    expect(readArchiveOptionCases())->toHaveCount(5);
});

foreach (readArchiveOptionCases() as $case) {
    foreach (['docx', 'odt'] as $format) {
        it('forwards '.$case['key'].' through the '.$format.' read and alias', function () use ($case, $format): void {
            $bytes = file_get_contents(__DIR__.'/../fixtures/formats/report.'.$format);
            $normal = Agent::read($bytes);
            foreach (['read', 'fromBytes'] as $method) {
                expectReadArchiveLimit(fn () => Agent::$method($bytes, [$case['key'] => 1]), $case['key'], 1);
                expect(Agent::$method($bytes, [$case['key'] => $case['default']]))->toBe($normal);
            }
        });
    }
    it('names the low-level '.$case['key'].' budget', function () use ($case): void {
        $bytes = file_get_contents(__DIR__.'/../fixtures/formats/report.docx');
        expectReadArchiveLimit(fn () => SourceArchive::open($bytes, [$case['key'] => 1]), $case['key'], 1);
    });
    foreach ([0, -1, true, 1.5, '1'] as $index => $bad) {
        it('refuses invalid '.$case['key'].' value '.$index, function () use ($case, $bad): void {
            $bytes = file_get_contents(__DIR__.'/../fixtures/formats/report.docx');
            expect(fn () => Agent::read($bytes, [$case['key'] => $bad]))
                ->toThrow(InvalidArgumentException::class, $case['key']);
        });
    }
}

it('bounds paths with the selected archive byte limit and reports it', function (): void {
    $path = __DIR__.'/../fixtures/formats/report.docx';
    expectReadArchiveLimit(fn () => Agent::read($path, ['source' => 'path', 'maxArchiveBytes' => 1]), 'maxArchiveBytes', 1);
    expect(Agent::read($path, ['source' => 'path', 'maxArchiveBytes' => filesize($path)]))->toBe(Agent::read(file_get_contents($path)));
});

it('does not allocate a configured large path budget for a small file', function (): void {
    $path = __DIR__.'/../fixtures/formats/report.docx';
    expect(FileInput::read($path, 4_294_967_296))->toBe(file_get_contents($path));
});

it('names a low-level path byte refusal too', function (): void {
    $path = __DIR__.'/../fixtures/formats/report.docx';
    expectReadArchiveLimit(fn () => SourceArchive::fromPath($path, ['maxArchiveBytes' => 1]), 'maxArchiveBytes', 1);
});
