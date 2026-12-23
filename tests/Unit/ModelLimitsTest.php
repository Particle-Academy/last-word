<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Archive\PartXml;
use LastWord\Schema\Nesting;
use LastWord\Tests\Support\Package;
use LastWord\Tests\Support\RawDocx;

/*
 * What validates can be written and opened again: blocks nest no deeper than a part's
 * elements may, and every number is a finite one.
 */

const ML_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

/** The deepest things a block can be, side by side. */
function mlLeaves(): array
{
    return [
        ['type' => 'paragraph', 'borders' => ['top' => ['style' => 'single']], 'runs' => [['text' => 'leaf', 'bold' => true, 'link' => 'https://example.com/']]],
        ['type' => 'image', 'src' => ML_PNG, 'widthPx' => 1, 'heightPx' => 1],
        ['type' => 'code', 'language' => 'php', 'text' => 'x'],
        ['type' => 'list', 'items' => [['runs' => [['text' => 'item']]]]],
        ['type' => 'chart', 'option' => ['xAxis' => ['type' => 'category', 'data' => ['a']], 'yAxis' => ['type' => 'value'], 'series' => [['type' => 'bar', 'data' => [1]]]]],
        ['type' => 'shape', 'widthPx' => 50, 'heightPx' => 50, 'outline' => ['color' => '#FF0000', 'width' => 2]],
    ];
}

function mlQuotes(int $n, array $blocks): array
{
    for ($i = 0; $i < $n; $i++) {
        $blocks = [['type' => 'quote', 'blocks' => $blocks]];
    }

    return $blocks;
}

function mlTables(int $n, array $blocks): array
{
    for ($i = 0; $i < $n; $i++) {
        $blocks = [['type' => 'table', 'rows' => [['cells' => [['blocks' => $blocks]]]]]];
    }

    return $blocks;
}

it('writes the deepest document it accepts as one that opens', function (array $blocks): void {
    $doc = ['blocks' => $blocks];
    expect(Agent::validate($doc))->toBe([]);
    $bytes = Agent::toBytes($doc);
    foreach (Package::parts($bytes) as $name => $xml) {
        if (str_ends_with($name, '.xml')) {
            expect(PartXml::nestingDepth($xml))->toBeLessThanOrEqual(PartXml::MAX_DEPTH);
        }
    }
    expect((string) json_encode(Agent::read($bytes), depth: 4096))->toContain('leaf');
})->with([
    'quotes' => [fn () => mlQuotes(120, mlLeaves())],
    'tables' => [fn () => mlTables(80, mlLeaves())],
    'a text box' => [fn () => mlQuotes(115, [['type' => 'shape', 'widthPx' => 50, 'heightPx' => 50, 'blocks' => [mlLeaves()[0], mlLeaves()[1]]]])],
    'a footnote' => [fn () => [['type' => 'paragraph', 'runs' => [['text' => 'leaf', ], ['text' => '', 'footnote' => ['blocks' => mlQuotes(120, [mlLeaves()[0], mlLeaves()[1]])]]]]]],
]);

it('refuses blocks nested past what can be opened, and repairs them to what they hold', function (array $blocks, string $path): void {
    $doc = ['blocks' => $blocks];
    $errors = Agent::validate($doc);
    expect(array_column($errors, 'code'))->toBe(['nesting_too_deep'])
        ->and($errors[0]['path'])->toStartWith($path);

    $fixed = Agent::validateAndRepair($doc)['schema'];
    expect(Agent::validate($fixed))->toBe([])
        ->and((string) json_encode($fixed, depth: 4096))->toContain('leaf')
        ->and((string) json_encode(Agent::read(Agent::toBytes($fixed)), depth: 4096))->toContain('leaf');
})->with([
    'quotes' => [fn () => mlQuotes(130, [mlLeaves()[0]]), 'blocks[0].blocks[0]'],
    'tables' => [fn () => mlTables(81, [mlLeaves()[0]]), 'blocks[0].rows[0].cells[0]'],
    'a footnote' => [fn () => [['type' => 'paragraph', 'runs' => [['text' => 'x'], ['text' => '', 'footnote' => ['blocks' => mlQuotes(121, [mlLeaves()[0]])]]]]], 'blocks[0].runs[1].footnote.blocks[0]'],
]);

it('reads a file nested deeper than it can be written back as one that can', function (): void {
    $body = str_repeat('<w:tbl><w:tr><w:tc>', 83) . RawDocx::p(RawDocx::r('leaf')) . str_repeat('</w:tc></w:tr></w:tbl>', 83);
    $doc = Agent::read(RawDocx::bytes($body));

    expect(Agent::validate($doc))->toBe([])
        ->and((string) json_encode($doc, depth: 4096))->toContain('leaf')
        ->and($doc['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'nested-block', 'count' => 1]])
        ->and(Agent::toBytes($doc))->toBeString();
});

it('refuses what a header, a footnote or a text box cannot hold, at every depth', function (string $where, array $block, int $depth): void {
    $in = static fn (array $blocks): array => match ($where) {
        'header', 'firstFooter' => ['page' => [$where => ['blocks' => $blocks]], 'blocks' => []],
        'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x'], ['text' => '', 'footnote' => ['blocks' => $blocks]]]]]],
        'text box' => ['blocks' => [['type' => 'shape', 'widthPx' => 90, 'heightPx' => 90, 'blocks' => $blocks]]],
    };
    $doc = $in(mlQuotes($depth, [$block]));
    expect(Agent::validate($in(mlQuotes($depth, [mlLeaves()[0]]))))->toBe([])
        ->and(Agent::validate($doc))->not->toBe([]);

    $fixed = Agent::validateAndRepair($doc);
    expect($fixed['ok'])->toBeTrue()
        ->and(Agent::validate($fixed['schema']))->toBe([])
        ->and(Agent::toBytes($fixed['schema']))->toBeString();
})->with(['header', 'firstFooter', 'footnote', 'text box'])->with([
    'a chart' => [fn () => mlLeaves()[4]],
    'a page break' => [['type' => 'pageBreak']],
    'a table of contents' => [['type' => 'toc']],
    'a shape' => [fn () => mlLeaves()[5]],
])->with([2, 70, 110]);

it('checks the bytes of a header picture at every depth', function (int $depth): void {
    $picture = ['type' => 'image', 'src' => 'data:image/png;base64,bm90IGEgcG5n'];

    expect(Agent::validate(['page' => ['header' => ['blocks' => mlQuotes($depth, [$picture])]], 'blocks' => []]))->not->toBe([]);
})->with([2, 70, 110]);

it('leaves a document that nests less exactly as it is', function (): void {
    $doc = ['blocks' => [...mlQuotes(120, mlLeaves()), ...mlTables(5, mlLeaves())]];

    expect(Nesting::fit($doc))->toBe($doc);
});

// ─── Numbers ─────────────────────────────────────────────────────────────

it('refuses a number that is not finite, wherever a document holds one', function (float $bad): void {
    $doc = [
        'defaultSize' => 11.0,
        'page' => ['margins' => ['top' => 72.0, 'header' => 36.0], 'border' => ['style' => 'single', 'width' => 1.0, 'inset' => 24.0], 'columns' => ['count' => 2, 'space' => 20.0], 'footer' => ['left' => 'x', 'size' => 9.0]],
        'blocks' => [
            ['type' => 'paragraph', 'spaceBefore' => 1.0, 'spaceAfter' => 1.0, 'lineHeight' => 1.5, 'indentLeft' => 1.0, 'indentRight' => 1.0, 'borders' => ['top' => ['style' => 'single', 'width' => 1.0]], 'runs' => [['text' => 'a', 'size' => 12.0]]],
            ['type' => 'heading', 'level' => 1.0, 'runs' => [['text' => 'h']]],
            ['type' => 'image', 'src' => ML_PNG, 'widthPx' => 5.0, 'heightPx' => 5.0],
            ['type' => 'shape', 'widthPx' => 5.0, 'heightPx' => 5.0, 'outline' => ['color' => '#FF0000', 'width' => 2.0]],
            ['type' => 'chart', 'widthPx' => 200.0, 'heightPx' => 100.0, 'option' => ['xAxis' => ['type' => 'category', 'data' => ['a', 2.0]], 'yAxis' => ['type' => 'value'], 'series' => [['type' => 'bar', 'name' => 3.0, 'data' => [1.0, ['value' => 2.0]]]]]],
            ['type' => 'chart', 'width' => 50.0, 'option' => ['series' => [['type' => 'pie', 'data' => [['name' => 'a', 'value' => 2.0]]]]]],
            ['type' => 'table', 'width' => 50.0, 'widths' => [1.0, 2.0], 'cellPadding' => ['top' => 1.0], 'rows' => [['cells' => [['padding' => ['left' => 1.0], 'blocks' => []], ['blocks' => []]]]]],
        ],
    ];
    expect(Agent::validate($doc))->toBe([]);

    $tried = 0;
    $each = function (array $node, array $path) use (&$each, &$tried, $doc, $bad): void {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $each($value, [...$path, $key]);
            } elseif (is_float($value)) {
                $copy = $doc;
                $at = &$copy;
                foreach ([...$path, $key] as $step) {
                    $at = &$at[$step];
                }
                $at = $bad;
                unset($at);
                $where = implode('.', [...$path, $key]);
                expect(Agent::validate($copy))->not->toBe([], "{$where} takes {$bad}");
                if (preg_match('/^blocks[.][245][.](?:width|height)/', $where) === 1) {
                    expect(Agent::validateAndRepair($copy)['ok'])->toBeTrue("{$where} is not repaired");
                }
                $tried++;
            }
        }
    };
    $each($doc, []);

    expect($tried)->toBe(33);
})->with(['infinity' => [INF], 'minus infinity' => [-INF], 'not a number' => [NAN]]);
