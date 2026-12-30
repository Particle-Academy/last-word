<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Schema\Schema;
use LastWord\Schema\Styles;
use LastWord\Tests\Support\Package;
use LastWord\Tests\Support\RawDocx;

/*
 * `styles`: a document's own sizes and spacing. tests/fixtures/doc-styles.json is
 * shared with the Node and Python packages, byte for byte; each pins its sha256,
 * so a default that moves in one fails in all three.
 */

const DS_SHA256 = 'd6e95f9373f309ed5bed3d4c1199e04b65c101b3c348050aca2db082bd125908';

function dsRaw(): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../fixtures/doc-styles.json'));
}

/** @return array<string, mixed> */
function dsFixture(): array
{
    static $fixture = null;

    return $fixture ??= json_decode(dsRaw(), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<string, array{0: array<string, mixed>}> */
function dsNamed(array $cases): array
{
    return array_map(static fn (array $case): array => [$case], array_column($cases, null, 'name'));
}

/** Each style's own paragraph and run properties, by id. @return array<string, string> */
function dsDefinitions(string $xml): array
{
    preg_match_all('#<w:style [^>]*w:styleId="([^"]+)">(.*?)</w:style>#s', $xml, $found, PREG_SET_ORDER);
    $out = [];
    foreach ($found as [, $id, $inner]) {
        $out[$id] = (preg_match('#<w:pPr>.*?</w:pPr>#s', $inner, $p) === 1 ? $p[0] : '') . (preg_match('#<w:rPr>.*?</w:rPr>#s', $inner, $r) === 1 ? $r[0] : '');
    }

    return $out;
}

function dsTemplate(): string
{
    $template = dsFixture()['template'];

    return RawDocx::bytes($template['body'], ['word/styles.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:styles' . RawDocx::NAMESPACES . '>' . $template['styles'] . '</w:styles>'], [], '');
}

it('shares its cases with the other packages', function (): void {
    expect(hash('sha256', dsRaw()))->toBe(DS_SHA256);
});

it('says what it writes with, and takes it back unchanged', function (): void {
    $fixture = dsFixture();
    $doc = $fixture['unchanged']['doc'];

    expect(Agent::styles())->toEqual($fixture['defaults'])
        ->and(Styles::LIMITS)->toEqual($fixture['limits'])
        ->and(Agent::validate(['styles' => Agent::styles($doc)] + $doc))->toBe([])
        ->and(Agent::toBytes(['styles' => Agent::styles($doc)] + $doc))->toBe(Agent::toBytes($doc))
        ->and(Agent::toBytes(['styles' => []] + $doc))->toBe(Agent::toBytes($doc));
});

it('writes a document without styles as it did before there were any', function (): void {
    ['doc' => $doc, 'parts' => $parts] = dsFixture()['unchanged'];

    foreach (Package::parts(Agent::toBytes($doc)) as $name => $content) {
        if (isset($parts['php'][$name])) {
            expect(hash('sha256', $content))->toBe($parts['php'][$name], $name);
            unset($parts['php'][$name]);
        }
    }
    expect($parts['php'])->toBe([]);
});

it('holds a size to what the file can', function (): void {
    $doc = ['defaultSize' => 1e300, 'blocks' => [['type' => 'paragraph', 'spaceAfter' => 1e300, 'lineHeight' => 1e300, 'runs' => [['text' => 'x', 'size' => 1e300]]]]];
    $parts = Package::parts(Agent::toBytes($doc));

    expect(Agent::validate($doc))->toBe([])
        ->and($parts['word/styles.xml'])->toContain('<w:sz w:val="2147483647"/><w:szCs w:val="2147483647"/></w:rPr></w:rPrDefault>')
        ->and(dsDefinitions($parts['word/styles.xml'])['Quote'])->not->toContain('w:sz')
        ->and($parts['word/document.xml'])->toContain('<w:sz w:val="2147483647"/>')
        ->and($parts['word/document.xml'])->toContain('<w:spacing w:after="2147483647" w:line="2147483647" w:lineRule="auto"/>');
});

it('writes styles into the definitions, and reads them back', function (array $case): void {
    $bytes = Agent::toBytes($case['doc']);
    $parts = Package::parts($bytes);
    preg_match('#<w:abstractNum w:abstractNumId="0">.*?</w:abstractNum>#s', $parts['word/numbering.xml'], $list);
    preg_match_all('#<w:ind [^>]*>#', $list[0], $indents);

    expect(Agent::styles($case['doc']))->toEqual($case['effective'])
        ->and(dsDefinitions($parts['word/styles.xml']))->toEqual($case['definitions'])
        ->and($indents[0])->toBe($case['listIndents'])
        ->and(Agent::read($bytes))->toEqual($case['doc'])
        ->and(Agent::describe($case['doc']))->toContain("\n" . $case['describe'] . "\n");
})->with(dsNamed(dsFixture()['cases']));

it('refuses what it does not know or Word does not take, and repairs it', function (): void {
    foreach (dsFixture()['refused'] as ['styles' => $styles, 'at' => $at]) {
        $doc = ['styles' => $styles, 'blocks' => []];
        $paths = array_map(static fn (array $keys): string => implode('.', ['styles', ...$keys]), $at);
        $repaired = Agent::validateAndRepair($doc);

        expect(array_column(Agent::validate($doc), 'path'))->toBe($paths, (string) json_encode($styles))
            ->and(array_column($repaired['errors'], 'path'))->toBe($paths)
            ->and(Agent::validate($repaired['schema']))->toBe([]);
    }
    $kept = Agent::validateAndRepair(['styles' => ['quote' => ['lineHeight' => 133, 'size' => 9], 'nope' => 1], 'blocks' => []])['schema'];
    expect($kept['styles'])->toBe(['quote' => ['size' => 9]]);
});

it('says them on the text when the template has its own', function (array $case): void {
    $bytes = Agent::toBytes($case['doc'], ['template' => dsTemplate()]);
    $parts = Package::parts($bytes);
    $xml = $parts['word/document.xml'];
    $from = strpos($xml, '<w:body>') + strlen('<w:body>');

    expect(substr($xml, $from, strpos($xml, '<w:sectPr') - $from))->toBe($case['body'])
        ->and(dsDefinitions($parts['word/styles.xml']))->toEqual($case['definitions'])
        ->and($parts['word/styles.xml'])->toContain(dsFixture()['template']['styles']) // every byte of its own
        ->and(Agent::validate(Agent::read($bytes)))->toBe([]);
})->with(dsNamed(dsFixture()['template']['cases']));

it('is a property of the schema and of doc.set, and a tracked change keeps its size', function (): void {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x', 'bold' => true, 'revision' => ['format' => ['id' => '1', 'author' => 'A', 'from' => []]]]]]]];
    $set = Agent::reduce($doc, [['op' => 'doc.set', 'key' => 'styles', 'value' => ['list' => ['spaceAfter' => 3]]]]);
    $schema = Schema::jsonSchema()['properties']['styles'];

    expect($set['styles'])->toBe(['list' => ['spaceAfter' => 3]])
        ->and(Agent::diff($doc, $set))->toHaveCount(1)
        ->and(array_keys($schema['properties']))->toBe(array_keys(Styles::DEFAULTS))
        ->and($schema['additionalProperties'])->toBeFalse();
});

it('lays a page out with them', function (): void {
    $text = [['text' => 'x']];
    $blocks = [
        ['type' => 'heading', 'level' => 1, 'runs' => $text],
        ['type' => 'paragraph', 'runs' => $text],
        ['type' => 'list', 'items' => [['runs' => $text]]],
        ['type' => 'quote', 'blocks' => [['type' => 'paragraph', 'runs' => $text]]],
        ['type' => 'code', 'text' => 'x'],
    ];
    $used = static fn (array $styles): float => Agent::layout(['styles' => $styles, 'blocks' => $blocks])['pageList'][0]['used'];
    $plain = $used([]);

    foreach (['heading1' => 12, 'paragraph' => 8, 'list' => 8, 'quote' => 8, 'codeBlock' => 0] as $style => $was) {
        $property = $style === 'heading1' ? 'spaceBefore' : 'spaceAfter';
        // The paragraph's space is also the quote's and the one after a list.
        expect(round($used([$style => [$property => $was + 30]]) - $plain, 1))->toBe($style === 'paragraph' ? 90.0 : 30.0, $style)
            ->and($used([$style => ['lineHeight' => 4]]))->toBeGreaterThan($plain);
    }
    expect($used(['heading1' => ['size' => 60]]))->toBeGreaterThan($plain)
        ->and($used(['quote' => ['size' => 60]]))->toBeGreaterThan($plain)
        ->and(Agent::layout(['styles' => ['paragraph' => ['spaceAfter' => 200]], 'blocks' => array_fill(0, 6, $blocks[1])])['pages'])->toBe(2);
});
