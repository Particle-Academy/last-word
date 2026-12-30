<?php

declare(strict_types=1);

use LastWord\Agent;

/*
 * Nothing a table cell holds may end its cell or its row. tests/fixtures/markdown-cells.json
 * is shared with the Node and Python packages, byte for byte; each pins its sha256.
 */

const MC_SHA256 = 'fe97527084a708f0b637cc746ed4f298a7d69857fe33484930ff93d9c908b32e';

function mcFixture(): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../fixtures/markdown-cells.json'));
}

/** The cells of a row as GFM splits it: a backslash and the character after it are a pair. */
function mcGfmCells(string $row): int
{
    return substr_count((string) preg_replace('/\\\\./s', '', $row), '|') - 1;
}

it('shares its cases with the other packages', function (): void {
    expect(hash('sha256', mcFixture()))->toBe(MC_SHA256);
});

it('keeps a cell in its column', function (array $case): void {
    $cell = static fn (string $text): array => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $text]]]]];
    $markdown = Agent::toMarkdown(['blocks' => [
        ['type' => 'table', 'rows' => [
            ['header' => true, 'cells' => [$cell('one'), $cell('two')]],
            ['cells' => [['blocks' => $case['blocks']], $cell('next')]],
        ]],
        ['type' => 'paragraph', 'runs' => [['text' => 'after']]],
    ]]);
    $lines = preg_split('/\r\n|\r|\n/', $markdown);
    expect($lines)->toHaveCount(6)->and(mcGfmCells($lines[2]))->toBe(2);

    $blocks = Agent::fromMarkdown($markdown)['blocks'];
    expect(array_column($blocks, 'type'))->toBe(['table', 'paragraph'])
        ->and($blocks[0]['rows'][1]['cells'])->toHaveCount(2)
        ->and($blocks[0]['rows'][1]['cells'][1]['blocks'][0]['runs'])->toBe([['text' => 'next']]);
    $runs = $blocks[0]['rows'][1]['cells'][0]['blocks'][0]['runs'];
    expect(implode('', array_column($runs, 'text')))->toBe($case['text'])
        ->and(array_column($runs, 'link'))->toBe(isset($case['link']) ? [$case['link']] : []);
})->with(static fn (): array => array_map(
    static fn (array $case): array => [$case],
    array_column(json_decode(mcFixture(), true, 512, JSON_THROW_ON_ERROR)['cases'], null, 'name'),
));
