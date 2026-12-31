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

/** @param  callable(int): string  $each */
function ltEach(int $n, callable $each): string
{
    return implode('', array_map($each, range(0, $n - 1)));
}

/** A .docx whose tables or paragraphs are set in these styles. */
function ltStyled(string $styles, string $body, string $theme = ''): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?>';
    $parts = ['word/styles.xml' => $xml . '<w:styles' . RawDocx::NAMESPACES . '>' . $styles . '</w:styles>'];

    return $theme === '' ? RawDocx::bytes($body, $parts) : RawDocx::bytes($body, $parts + ['word/theme/theme1.xml' => $xml . $theme], ['t' => ['theme', 'theme/theme1.xml']]);
}

function ltTable(string $style): string
{
    return '<w:tbl><w:tblPr><w:tblStyle w:val="' . $style . '"/></w:tblPr><w:tr><w:tc>' . RawDocx::p(RawDocx::r('x')) . '</w:tc></w:tr></w:tbl>';
}

/** Table styles, each based on the one before, the first on `$first`; `$part` names what each sets. */
function ltTableStyles(int $n, callable $part, string $first = ''): string
{
    return ltEach($n, static fn (int $i): string => '<w:style w:type="table" w:styleId="S' . $i . '"><w:basedOn w:val="' . ($i > 0 ? 'S' . ($i - 1) : $first) . '"/>'
        . '<w:tblStylePr w:type="' . $part($i) . '"><w:rPr><w:b/></w:rPr></w:tblStylePr></w:style>');
}

it('reads a document in the time its length takes, whatever its styles are', function (string $bytes): void {
    // Deliberately large style controls opt into a larger trusted-input budget.
    $doc = ltWithin(fn () => Agent::read($bytes, ['maxAttributes' => 5000, 'maxStyles' => 100_000]));

    expect(Agent::validate($doc))->toBe([])->and($doc['blocks'])->not->toBe([]);
})->with([
    'table styles on table styles' => [fn () => ltStyled(ltTableStyles(1500, fn () => 'firstRow'), ltEach(1500, fn (int $i) => ltTable('S' . $i)))],
    'a part of the table each' => [fn () => ltStyled(ltTableStyles(1500, fn (int $i) => 'part' . $i), ltEach(1500, fn (int $i) => ltTable('S' . $i)))],
    'table styles in a loop' => [fn () => ltStyled(ltTableStyles(1500, fn () => 'firstRow', 'S1499'), ltEach(1500, fn (int $i) => ltTable('S' . $i)))],
    'one border of many attributes' => [fn () => ltStyled(
        '<w:style w:type="paragraph" w:styleId="S"><w:pPr><w:pBdr><w:top ' . ltEach(4000, fn (int $i) => 'w:z' . $i . '="1" ') . 'w:val="single"/></w:pBdr></w:pPr></w:style>',
        str_repeat(RawDocx::p(RawDocx::r('x'), '<w:pStyle w:val="S"/>'), 4000),
    )],
    'one long colour' => [fn () => ltStyled(
        '<w:style w:type="paragraph" w:styleId="S"><w:pPr><w:pBdr><w:top w:val="single" w:color="' . str_repeat('k', 4000000) . '"/></w:pBdr></w:pPr></w:style>',
        str_repeat(RawDocx::p(RawDocx::r('x'), '<w:pStyle w:val="S"/>'), 5000),
    )],
    'one long font name' => [fn () => ltStyled(
        '<w:style w:type="paragraph" w:styleId="S"/>',
        RawDocx::p(str_repeat(RawDocx::r('x', '<w:rFonts w:asciiTheme="minorHAnsi"/>'), 10000)),
        '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:themeElements><a:fontScheme><a:minorFont><a:latin typeface="' . str_repeat('k', 1500000) . '"/></a:minorFont></a:fontScheme></a:themeElements></a:theme>',
    )],
]);

it('writes onto a template in the time the two take together', function (): void {
    $template = ltStyled(ltEach(20000, static fn (int $i): string => '<w:style w:type="paragraph" w:styleId="S' . $i . '"/>') . '<w:style w:type="paragraph" w:styleId="Heading1"/>', '<w:p/>');
    $doc = ['styles' => ['heading1' => ['size' => 20]], 'blocks' => array_fill(0, 30000, ['type' => 'heading', 'level' => 1, 'runs' => [['text' => 'x']]])];

    expect(ltWithin(fn () => Agent::toBytes($doc, ['template' => $template, 'maxStyles' => 100_000])))->not->toBe('');
});
