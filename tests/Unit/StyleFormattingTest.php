<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\RawDocx;

/*
 * A document's look comes from its styles as much as from its paragraphs. read()
 * resolves them, says what differs from what this package writes unasked, and
 * reports what the model cannot hold. tests/fixtures/style-formatting.json is
 * shared with the Node and Python packages, byte for byte; each pins its sha256.
 */

const SF_SHA256 = '3de11b1f84428d6b8caf3b7b496e46985a3244631a72efe1b5329e079c6e61f4';

function sfFixture(): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../fixtures/style-formatting.json'));
}

/** @param  array<string, string>  $case */
function sfBytes(array $case): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?>';
    $parts = ['word/styles.xml' => $xml . '<w:styles' . RawDocx::NAMESPACES . '>' . $case['styles'] . '</w:styles>'];
    $rels = ['rIdL' => ['hyperlink', 'https://example.com/']];
    if (isset($case['numbering'])) {
        $parts['word/numbering.xml'] = $xml . '<w:numbering' . RawDocx::NAMESPACES . '>' . $case['numbering'] . '</w:numbering>';
    }
    if (isset($case['theme'])) {
        $parts['word/theme/theme1.xml'] = $xml . $case['theme'];
        $rels['rIdT'] = ['theme', 'theme/theme1.xml'];
    }
    if (isset($case['header'])) {
        $parts['word/header1.xml'] = $xml . '<w:hdr' . RawDocx::NAMESPACES . '>' . $case['header'] . '</w:hdr>';
        $rels['rIdH'] = ['header', 'header1.xml'];
    }

    return RawDocx::bytes($case['body'], $parts, $rels, isset($case['header']) ? '<w:headerReference w:type="default" r:id="rIdH"/>' : '');
}

$cases = [];
foreach (json_decode(sfFixture(), true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
    $cases[$case['name']] = [$case];
}

it('shares its cases with the other packages', function (): void {
    expect(hash('sha256', sfFixture()))->toBe(SF_SHA256);
});

it('reads what a document is set in', function (array $case): void {
    $read = Agent::read(sfBytes($case));

    expect($read)->toEqual($case['read'])->and(Agent::validate($read))->toBe([]);
})->with($cases);

it('writes it so that it reads the same again', function (array $case): void {
    $read = Agent::read(sfBytes($case));
    $bytes = Agent::toBytes($read);
    $again = Agent::read($bytes);
    unset($read['unrepresented'], $again['unrepresented']);

    expect($again)->toEqual($read)->and(Agent::toBytes($again))->toBe($bytes);
})->with($cases);

it('keeps styled text through a tracked change, and gives it back when the change is rejected', function (): void {
    $styles = '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:pPr><w:spacing w:before="200"/></w:pPr><w:rPr><w:color w:val="AA0000"/><w:sz w:val="50"/></w:rPr></w:style>';
    // These large controls keep testing the parser beyond its default style budget.
    $read = Agent::read(sfBytes(['styles' => $styles, 'body' => '<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:jc w:val="center"/>'
        . '<w:pPrChange w:id="1" w:author="A"><w:pPr><w:pStyle w:val="Heading1"/></w:pPr></w:pPrChange></w:pPr>'
        . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:rPrChange w:id="2" w:author="A"><w:rPr/></w:rPrChange></w:rPr><w:t>x</w:t></w:r></w:p>']), ['preserveTrackedChanges' => true]);
    $block = $read['blocks'][0];

    expect($block['runs'][0]['revision']['format']['from'])->toEqual(['bold' => false, 'color' => '#AA0000'])
        ->and($block['revision']['format']['from'])->toEqual(['keepNext' => false])
        ->and($read['styles']['heading1'])->toEqual(['size' => 25, 'spaceBefore' => 10, 'spaceAfter' => 0, 'lineHeight' => 1])
        ->and(Agent::validate($read))->toBe([]);
});

it('honours false where the style says true', function (): void {
    $doc = ['blocks' => [
        ['type' => 'heading', 'level' => 1, 'keepNext' => false, 'runs' => [['text' => 'light', 'bold' => false]]],
        ['type' => 'quote', 'blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'upright', 'italic' => false]]]]],
        ['type' => 'paragraph', 'runs' => [['text' => 'plain', 'underline' => false, 'link' => 'https://example.com/']]],
        ['type' => 'table', 'rows' => [['header' => true, 'cells' => [['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'light', 'bold' => false]]]]]]]]],
        ['type' => 'list', 'items' => [
            ['runs' => [['text' => 'a']], 'align' => 'center', 'spaceBefore' => 6, 'keepNext' => true, 'shading' => '#EEEEEE'],
            ['runs' => [['text' => 'b']], 'spaceAfter' => 0, 'indentLeft' => 20, 'children' => [['runs' => [['text' => 'c']], 'lineHeight' => 1.5]]],
        ]],
    ]];

    expect(Agent::validate($doc))->toBe([])->and(Agent::read(Agent::toBytes($doc))['blocks'])->toEqual($doc['blocks']);
});

it('keeps a document that states nothing terse', function (): void {
    $run = [['text' => 'x']];
    $doc = ['defaultFont' => 'Georgia', 'defaultSize' => 12, 'blocks' => [
        ['type' => 'heading', 'level' => 3, 'runs' => $run],
        ['type' => 'paragraph', 'runs' => [['text' => 'a '], ['text' => 'b', 'code' => true], ['text' => 'c', 'link' => 'https://example.com/']]],
        ['type' => 'list', 'items' => [['runs' => $run, 'children' => [['runs' => $run]]], ['runs' => $run]]],
        ['type' => 'quote', 'blocks' => [['type' => 'paragraph', 'runs' => $run], ['type' => 'list', 'items' => [['runs' => $run]]]]],
        ['type' => 'table', 'rows' => [['cells' => [['blocks' => [['type' => 'paragraph', 'runs' => $run]]]]]]],
        ['type' => 'paragraph', 'runs' => [['text' => '', 'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => $run]]]]]],
    ]];

    expect(Agent::read(Agent::toBytes($doc)))->toEqual($doc);
});

it('reads hostile styles in the time their length takes', function (string $styles): void {
    $body = '<w:p><w:pPr><w:pStyle w:val="S1"/></w:pPr><w:r><w:t>x</w:t></w:r></w:p>';
    $start = hrtime(true);
    // These large controls keep testing the parser beyond its default style budget.
    $read = Agent::read(sfBytes(['styles' => $styles, 'body' => str_repeat($body, 2000)]), ['maxStyles' => 100_000]);

    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(10.0)
        ->and(Agent::validate($read))->toBe([])->and(strlen((string) json_encode($read)))->toBeLessThan(2_000_000);
})->with([
    'a chain of 20,000' => fn (): string => implode('', array_map(static fn (int $i): string => '<w:style w:type="paragraph" w:styleId="S' . $i . '"><w:basedOn w:val="S' . ($i + 1) . '"/><w:rPr><w:b/></w:rPr></w:style>', range(1, 20000))),
    'a circle of 20,000' => fn (): string => implode('', array_map(static fn (int $i): string => '<w:style w:type="paragraph" w:styleId="S' . $i . '"><w:basedOn w:val="S' . ($i % 20000 + 1) . '"/></w:style>', range(1, 20000))),
    'a font name of 100,000 characters' => fn (): string => '<w:style w:type="paragraph" w:styleId="S1"><w:rPr><w:rFonts w:ascii="' . str_repeat('f', 100000) . '"/></w:rPr></w:style>',
    'numbers past every end' => fn (): string => '<w:style w:type="paragraph" w:styleId="S1"><w:pPr><w:spacing w:before="1e300" w:after="-1e300" w:line="1e999" w:lineRule="exact"/><w:ind w:left="nan" w:hanging="1e18"/></w:pPr><w:rPr><w:sz w:val="1e300"/><w:spacing w:val="-1e300"/></w:rPr></w:style>',
]);
