<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\LegacyFiles;
use LastWord\Tests\Support\RawDocx;

/*
 * A long run of one character costs its length. The ones that ended in seconds or in a crash
 * are held to a limit that leaves room for a busy machine; the whole files were always fast
 * here and stay so.
 */

function ltWithin(callable $work, float $seconds = 3.0): mixed
{
    $start = hrtime(true);
    $result = $work();
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan($seconds);

    return $result;
}

it('reads brackets that open no link in the time their length takes', function (string $markdown): void {
    $doc = ltWithin(fn () => Agent::fromMarkdown($markdown));

    expect($doc['blocks'])->toBe([['type' => 'paragraph', 'runs' => [['text' => $markdown]]]]);
})->with(['links' => [str_repeat('[', 400000)], 'images' => [str_repeat('![', 200000)]]);

it('ends quotes in quotes at half the depth a document may nest', function (): void {
    $doc = ltWithin(fn () => Agent::fromMarkdown(str_repeat('>', 20000) . ' deep'));

    expect(Agent::validate($doc))->toBe([])
        ->and(json_encode($doc, JSON_THROW_ON_ERROR))->toContain('"text":"deep"')
        ->and(Agent::read(Agent::toBytes($doc))['blocks'])->not->toBe([]);
});

it('reads a .doc in the time its length takes', function (string $text, array $runs): void {
    $doc = ltWithin(fn () => Agent::read(LegacyFiles::cfb(LegacyFiles::word($text))));

    expect($doc['blocks'])->toBe([['type' => 'paragraph', 'runs' => $runs]]);
})->with([
    'fields in fields' => [str_repeat("\x13\x14", 14500) . str_repeat('a', 29000) . "\r", [['text' => str_repeat('a', 29000)]]],
    'spaces' => ['a' . str_repeat(' ', 58000) . "b\r", [['text' => 'a' . str_repeat(' ', 58000) . 'b']]],
    'a field in a link' => [
        "\x13HYPERLINK \"https://a.example/\" \x14one \x13PAGE\x142\x15 three\x15 four\r",
        [['text' => 'one 2 three', 'link' => 'https://a.example/'], ['text' => ' four']],
    ],
]);

it('reads the other formats in the time their length takes', function (string $bytes): void {
    $doc = ltWithin(fn () => Agent::read($bytes));

    expect(Agent::validate($doc))->toBe([]);
})->with([
    'docx' => [fn () => RawDocx::bytes(RawDocx::p(RawDocx::r('a' . str_repeat(' ', 100000) . 'b')))],
    'odt' => [fn () => LegacyFiles::odt('<text:p>a' . str_repeat('<text:s text:c="1000"/>', 100) . 'b</text:p>')],
    'rtf' => [fn () => '{\rtf1\ansi {\stylesheet{\s1 a' . str_repeat(';', 100000) . 'b;}}\s1 a' . str_repeat(' ', 100000) . 'b\par}'],
]);
