<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Exchange\ExportPolicy;
use LastWord\Writer\DocxTemplate;

function sourceDocument(): string
{
    return Agent::toBytes(['title' => 'Owned fixture', 'blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Made-up data']]]]]);
}

function sourceRead(string $api, string $input, array $options): mixed
{
    return match ($api) {
        'read' => Agent::read($input, $options),
        'fromBytes' => Agent::fromBytes($input, $options),
        'catalog' => Agent::catalog($input, $options),
        'extract' => Agent::extract($input, null, $options),
        'export' => Agent::export($input, 'text', $options, new ExportPolicy(['allow' => ['text']])),
        'template' => Agent::convertTemplate($input, 'template', $options),
        'template styles' => DocxTemplate::open($input, DocxTemplate::DEFAULT_PARTS, false, $options),
        'writer template' => Agent::toBytes(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Output']]]]], ['template' => $input] + $options),
    };
}

function sourceAccepted(mixed $result): void
{
    if ($result instanceof DocxTemplate) {
        expect($result->hasStyles())->toBeTrue();
    } elseif (is_string($result)) {
        expect(str_starts_with($result, 'PK'))->toBeTrue();
    } elseif (isset($result['ok'])) {
        expect($result['ok'])->toBeTrue();
    } else {
        expect($result['blocks'])->not->toBeEmpty();
    }
}

function sourceRefused(callable $read): void
{
    try {
        $result = $read();
    } catch (RuntimeException|\LastWord\Exceptions\UnsupportedFormatException) {
        expect(true)->toBeTrue();

        return;
    }
    expect(is_array($result) && (($result['ok'] ?? null) === false || isset($result['error'])))->toBeTrue();
}

function withSourceFiles(callable $test): void
{
    $dir = sys_get_temp_dir().'/source-input-'.bin2hex(random_bytes(8));
    mkdir($dir);
    mkdir($dir.'/nested');
    foreach ([$dir, $dir.'/nested'] as $folder) {
        file_put_contents($folder.'/owned.docx', sourceDocument());
    }
    $cwd = getcwd();
    try {
        chdir($dir.'/nested');
        $test($dir, ['absolute' => $dir.'/owned.docx', 'relative' => 'owned.docx', 'parent relative' => '../owned.docx']);
    } finally {
        chdir($cwd);
        foreach ([$dir, $dir.'/nested'] as $folder) {
            unlink($folder.'/owned.docx');
        }
        rmdir($dir.'/nested');
        rmdir($dir);
    }
}

dataset('source document APIs', ['read', 'fromBytes', 'catalog', 'extract', 'export', 'template', 'template styles', 'writer template']);

it('reads contents and explicit paths without changing legacy local guessing', function (string $api): void {
    withSourceFiles(function (string $dir, array $paths) use ($api): void {
        sourceAccepted(sourceRead($api, sourceDocument(), ['source' => 'bytes']));
        foreach ($paths as $path) {
            sourceAccepted(sourceRead($api, $path, ['source' => 'path']));
            sourceAccepted(sourceRead($api, $path, []));
        }
    });
})->with('source document APIs');

it('never opens a filename passed as contents', function (string $api): void {
    withSourceFiles(function (string $dir, array $paths) use ($api): void {
        foreach ($paths as $path) {
            sourceRefused(fn () => sourceRead($api, $path, ['source' => 'bytes']));
        }
    });
})->with('source document APIs');

it('does not parse contents when an explicit path was requested', function (string $api): void {
    sourceRefused(fn () => sourceRead($api, sourceDocument(), ['source' => 'path']));
})->with('source document APIs');

it('refuses a missing explicit path', function (): void {
    $missing = sys_get_temp_dir().'/absent-'.bin2hex(random_bytes(8)).'.docx';
    expect(fn () => Agent::read($missing, ['source' => 'path']))->toThrow(RuntimeException::class);
    expect(Agent::catalog($missing, ['source' => 'path'])['ok'])->toBeFalse();
});

final class SourceFtpProbe
{
    public mixed $context;
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): false
    {
        self::$calls++;

        return false;
    }
}

it('does not probe scheme URLs in any source mode', function (string $api): void {
    $hadFtp = in_array('ftp', stream_get_wrappers(), true);
    if ($hadFtp) stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', SourceFtpProbe::class);
    try {
        foreach ([[], ['source' => 'bytes'], ['source' => 'path']] as $options) {
            clearstatcache();
            SourceFtpProbe::$calls = 0;
            sourceRefused(fn () => sourceRead($api, 'ftp://example.com/owned.docx', $options));
            expect(SourceFtpProbe::$calls)->toBe(0);
        }
    } finally {
        stream_wrapper_unregister('ftp');
        if ($hadFtp) stream_wrapper_restore('ftp');
    }
})->with('source document APIs');

it('refuses an invalid source option before reading', function (mixed $mode): void {
    expect(fn () => Agent::read(sourceDocument(), ['source' => $mode]))->toThrow(InvalidArgumentException::class);
    expect(fn () => Agent::catalog(sourceDocument(), ['source' => $mode]))->toThrow(InvalidArgumentException::class);
})->with(['auto' => ['auto'], 'null' => [null], 'false' => [false], 'number' => [7]]);
