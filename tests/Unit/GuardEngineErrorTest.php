<?php

declare(strict_types=1);

function guardCleaningProcess(bool $forceFailure): array
{
    $process = proc_open([PHP_BINARY, '-d', 'pcre.jit='.($forceFailure ? '0' : '1'), '-d', 'pcre.recursion_limit='.($forceFailure ? '1' : '100000'), __DIR__.'/../fixtures/guard-engine-error.php'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $errors);

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function guardCleaningExpected(): array
{
    $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/guard-fallback.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($cases)->toHaveCount(171);

    return array_map(static fn (array $case): array => ['name' => $case['name'], 'text' => $case['expected'], 'count' => $case['count']], $cases);
}

it('still cleans every invisible code point and maximal run when the engine fails', function (): void {
    $result = guardCleaningProcess(true);
    expect($result['hadEngineError'])->toBeTrue()
        ->and($result['rows'])->toBe(guardCleaningExpected());
});

it('keeps pattern and fallback text and counts identical on ordinary samples', function (): void {
    $pattern = guardCleaningProcess(false);
    $fallback = guardCleaningProcess(true);
    expect($pattern['hadEngineError'])->toBeFalse()
        ->and($pattern['rows'])->toBe(guardCleaningExpected())
        ->and($fallback['rows'])->toBe($pattern['rows']);
});
