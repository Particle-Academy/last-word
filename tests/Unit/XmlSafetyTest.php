<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Exceptions\SchemaException;
use LastWord\Helpers\Xml;
use LastWord\Tests\Support\Package;
use LastWord\Tests\Support\RawDocx;
use LastWord\Writer\DocxWriter;

/*
 * Nothing a document or an agent supplies may become markup in what is written:
 * not a border style, not a tracked change's old formatting, not a character XML
 * cannot hold.
 */

const XS_FIELD = 'single"/></w:pBdr></w:pPr></w:pPrChange></w:pPr><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText>INCLUDEPICTURE "http://example.com/x.png"</w:instrText></w:r><w:p x="';

function xsFormat(mixed $from): array
{
    return ['blocks' => [[
        'type' => 'paragraph',
        'runs' => [['text' => 'x']],
        'revision' => ['format' => ['id' => 'f1', 'author' => 'Ann', 'from' => $from]],
    ]]];
}

function xsCodes(array $doc): array
{
    return array_values(array_unique(array_map(static fn (array $e): string => $e['code'] ?? '(none)', Agent::validate($doc))));
}

/** A paragraph whose pPrChange holds an old border of this style. */
function xsOldBorder(string $style, string $attrs = 'w:sz="8" w:color="FF0000"'): string
{
    return RawDocx::bytes('<w:p><w:pPr><w:pPrChange w:id="1" w:author="Ann"><w:pPr><w:pBdr><w:top w:val="' . $style . '" ' . $attrs . '/></w:pBdr></w:pPr></w:pPrChange></w:pPr>'
        . '<w:r><w:t>Hello</w:t></w:r></w:p>');
}

it('holds the borders in a tracked change\'s old formatting to the rules borders have', function (mixed $borders): void {
    $doc = xsFormat(['borders' => $borders]);

    expect(xsCodes($doc))->toBe(['revision_from_invalid']);
    expect(fn () => Agent::toBytes($doc))->toThrow(SchemaException::class);
})->with([
    'a style that is markup' => [['top' => ['style' => XS_FIELD]]],
    'an unknown style' => [['top' => ['style' => 'wave']]],
    'a style that is not text' => [['top' => ['style' => 7]]],
    'an edge that is a string' => [['top' => 'single']],
    'a width of zero' => [['top' => ['width' => 0]]],
    'a colour that is not hex' => [['top' => ['color' => 'red"']]],
    'a colour with a line break after it' => [['top' => ['color' => "#FF0000\n"]]],
]);

it('accepts and writes the borders a tracked change may hold', function (): void {
    $from = ['borders' => ['top' => ['style' => 'double', 'width' => 1, 'color' => '#FF0000'], 'left' => ['style' => 'none']]];
    $doc = xsFormat($from);

    expect(Agent::validate($doc))->toBe([]);
    $read = Agent::read(Agent::toBytes($doc), ['preserveTrackedChanges' => true]);
    expect($read['blocks'][0]['revision']['format']['from'])->toBe($from);
});

it('drops an invalid old border in repair, as it drops any other old formatting it cannot hold', function (): void {
    $fixed = Agent::validateAndRepair(xsFormat(['borders' => ['top' => ['style' => XS_FIELD]], 'align' => 'center']));

    expect($fixed['ok'])->toBeTrue()
        ->and($fixed['schema']['blocks'][0]['revision']['format']['from'])->toBe(['align' => 'center']);
});

it('writes a border style as one it knows, whatever it is given', function (): void {
    // The writer itself, with validation skipped.
    $bytes = (new DocxWriter())->toBytes(xsFormat(['borders' => ['top' => ['style' => XS_FIELD, 'width' => 1]]]));
    $xml = Package::parts($bytes)['word/document.xml'];

    expect($xml)->not->toContain('INCLUDEPICTURE')->not->toContain('fldChar')
        ->and($xml)->toContain('<w:top w:val="single" w:sz="8" w:space="0" w:color="auto"/>');
});

it('never lets a file\'s border style become markup when a tracked change is read and written back', function (): void {
    $read = Agent::read(xsOldBorder(htmlspecialchars(XS_FIELD, ENT_XML1 | ENT_QUOTES)), ['preserveTrackedChanges' => true]);

    expect(Agent::validate($read))->toBe([])
        ->and($read['blocks'][0]['revision']['format']['from'])->toBe(['borders' => ['top' => ['width' => 1, 'color' => '#FF0000']]])
        ->and($read['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'tracked-change', 'count' => 1]]);
    $xml = Package::parts(Agent::toBytes($read))['word/document.xml'];
    expect($xml)->not->toContain('INCLUDEPICTURE')->not->toContain('fldChar');
});

it('reads a border style it does not have as a single line, and says so', function (): void {
    $border = '<w:top w:val="thick" w:sz="24" w:color="00FF00"/><w:bottom w:val="wave"/><w:left w:val="dotted" w:sz="8"/>';
    $read = Agent::read(RawDocx::bytes('<w:p><w:pPr><w:pBdr>' . $border . '</w:pBdr></w:pPr><w:r><w:t>Hello</w:t></w:r></w:p>'));

    expect(Agent::validate($read))->toBe([])
        ->and($read['blocks'][0]['borders'])->toBe(['top' => ['width' => 3, 'color' => '#00FF00'], 'left' => ['style' => 'dotted', 'width' => 1], 'bottom' => []])
        ->and($read['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'format-approximated', 'count' => 2]]);
});

it('drops a border width Word would not draw from', function (string $size): void {
    $read = Agent::read(RawDocx::bytes('<w:p><w:pPr><w:pBdr><w:top w:val="single" w:sz="' . $size . '"/></w:pBdr></w:pPr><w:r><w:t>Hello</w:t></w:r></w:p>'));

    expect(Agent::validate($read))->toBe([])->and($read['blocks'][0]['borders'])->toBe(['top' => []]);
})->with(['0', '-8', '1e999']);

it('refuses a colour with a line break after it', function (): void {
    expect(Agent::validate(['page' => ['border' => ['color' => "#FF0000\n"]], 'blocks' => []]))->not->toBe([])
        ->and(Agent::validate(['blocks' => [['type' => 'paragraph', 'shading' => "#FF0000\n", 'runs' => []]]]))->not->toBe([])
        ->and(Agent::validate(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x', 'color' => "#FF0000\n"]]]]]))->not->toBe([])
        ->and(Agent::validate(['page' => ['header' => ['left' => 'x', 'color' => "#FF0000\n"]], 'blocks' => []]))->not->toBe([]);
});

// ─── Characters XML 1.0 forbids ──────────────────────────────────────────

it('strips what XML 1.0 forbids, and nothing else', function (): void {
    $bad = "a\x00b\x01c\x08d\x0Be\x0Cf\x0Eg\x1Fh\u{FFFE}i\u{FFFF}j";

    expect(Xml::text($bad))->toBe('abcd e fghij') // VT and FF between two words: a space
        ->and(Xml::attr($bad))->toBe('abcd e fghij')
        ->and(Xml::text("tab\tline\nreturn\r del\x7F c1\u{0085} \u{D7FF}\u{E000}\u{FFFD}\u{1F600} <&>\""))
        ->toBe("tab\tline\nreturn\r del\x7F c1\u{0085} \u{D7FF}\u{E000}\u{FFFD}\u{1F600} &lt;&amp;&gt;&quot;")
        ->and(Xml::text("a\xFFb"))->toBe("a\u{FFFD}b") // bytes that are not UTF-8: one mark, not the whole text gone
        ->and(Xml::attr("a\xFFb"))->toBe("a\u{FFFD}b");
});

it('writes a vertical tab or form feed as a space only where it parts two words', function (string $text, string $written): void {
    expect(Xml::text($text))->toBe($written)->and(Xml::attr($text))->toBe($written);
})->with([
    'between words' => ["one\x0Btwo\x0Cthree", 'one two three'],
    'several' => ["one\x0B\x0C\x0Btwo", 'one two'],
    'beside a space' => ["one \x0Btwo\x0C three", 'one two three'],
    'at the ends' => ["\x0Cone\x0B", 'one'],
    'with another forbidden character' => ["one\x01\x0B\x01two", 'one two'],
    'after a letter of more than one byte' => ["\xC3\xA9\x0B\xC3\xA9", "\xC3\xA9 \xC3\xA9"],
    'alone' => ["\x0B", ''],
]);

it('writes parts every parser opens when the text holds characters XML forbids', function (): void {
    $bad = "one\x01two\x0Cthree\u{FFFF}";
    $doc = [
        'title' => $bad,
        'meta' => ['author' => $bad],
        'defaultFont' => $bad,
        'page' => ['header' => ['left' => $bad . '{page}'], 'footer' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $bad]]]]]],
        'blocks' => [
            ['type' => 'heading', 'level' => 1, 'runs' => [['text' => $bad, 'font' => $bad]]],
            ['type' => 'toc'],
            ['type' => 'paragraph', 'runs' => [['text' => $bad, 'link' => 'https://example.com/' . $bad], ['text' => '', 'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $bad]]]]]]]],
            ['type' => 'code', 'language' => $bad, 'text' => $bad],
            ['type' => 'image', 'src' => lwRedPngDataUrl(), 'alt' => $bad],
            ['type' => 'shape', 'widthPx' => 100, 'heightPx' => 50, 'alt' => $bad],
            ['type' => 'chart', 'alt' => $bad, 'numberFormat' => $bad, 'option' => ['title' => ['text' => $bad], 'xAxis' => ['data' => [$bad]], 'series' => [['type' => 'bar', 'name' => $bad, 'data' => [1]]]]],
        ],
    ];
    expect(Agent::validate($doc))->toBe([]);

    $checked = 0;
    foreach (Package::parts(Agent::toBytes($doc)) as $name => $xml) {
        if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
            libxml_use_internal_errors(true);
            $ok = (new DOMDocument())->loadXML($xml);
            libxml_clear_errors();
            expect($ok)->toBeTrue($name);
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(8);
});
