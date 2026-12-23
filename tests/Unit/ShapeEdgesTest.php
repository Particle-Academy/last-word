<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Schema\Shapes;
use LastWord\Tests\Support\RawDocx;

/*
 * Shapes at the edge of what the model holds: no size, no outline to speak of, and
 * the footnotes a text box refers to when the box is not a shape in the model.
 */

/** @param string|null $content the text box's blocks, as XML */
function seShape(?string $content, string $extent = 'cx="952500" cy="952500"', string $geometry = 'rect'): string
{
    return '<w:r><w:drawing><wp:inline><wp:extent ' . $extent . '/><a:graphic>'
        . '<a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:spPr><a:prstGeom prst="' . $geometry . '"/></wps:spPr>'
        . ($content !== null ? '<wps:txbx><w:txbxContent>' . $content . '</w:txbxContent></wps:txbx>' : '')
        . '</wps:wsp></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}

/** @param array<int, string> $notes footnote id => its blocks, as XML */
function seRead(string $body, array $notes = []): array
{
    $xml = '';
    foreach ($notes as $id => $blocks) {
        $xml .= '<w:footnote w:id="' . $id . '">' . $blocks . '</w:footnote>';
    }
    $doc = Agent::read(RawDocx::bytes($body, ['word/footnotes.xml' => RawDocx::part('footnotes', $xml)], ['rIdF' => ['footnotes', 'footnotes.xml']]));
    expect(Agent::validate($doc))->toBe([]);

    return $doc;
}

function seNote(int $id): string
{
    return '<w:r><w:footnoteReference w:id="' . $id . '"/></w:r>';
}

function seText(string $text): string
{
    return RawDocx::p(RawDocx::r($text));
}

it('gives a flat line that holds text a height, as a box', function (string $extent, array $size): void {
    $doc = seRead(RawDocx::p(seShape(seText('in the line'), $extent, 'line')));

    expect([$doc['blocks'][0]['widthPx'], $doc['blocks'][0]['heightPx']])->toBe($size)
        ->and($doc['blocks'][0])->not->toHaveKey('geometry')
        ->and($doc['unrepresented'])->toBe([
            ['where' => '/blocks', 'kind' => 'format-approximated', 'count' => 1],
            ['where' => '/blocks', 'kind' => 'layout-not-preserved', 'count' => 1],
        ]);
})->with([
    'no height' => ['cx="952500" cy="0"', [100, 1]],
    'no width' => ['cx="0" cy="952500"', [1, 100]],
]);

it('keeps a flat line without text as it is', function (): void {
    $doc = seRead(RawDocx::p(seShape(null, 'cx="952500" cy="0"', 'line')));

    expect($doc['blocks'][0]['heightPx'])->toBe(0)->and($doc)->not->toHaveKey('unrepresented');
});

it('gives a flat VML line that holds text a height', function (): void {
    $doc = seRead('<w:p><w:r><w:pict><v:line from="0,0" to="75pt,0"><v:textbox><w:txbxContent>' . seText('x') . '</w:txbxContent></v:textbox></v:line></w:pict></w:r></w:p>');

    expect([$doc['blocks'][0]['widthPx'], $doc['blocks'][0]['heightPx']])->toBe([100, 1]);
});

it('reads a VML outline too thin to measure as the default one', function (): void {
    $doc = seRead('<w:p><w:r><w:pict><v:rect style="width:75pt;height:75pt" strokeweight="0.004pt"/></w:pict></w:r></w:p>');

    expect($doc['blocks'][0])->not->toHaveKey('outline');
});

// ─── Footnotes from text boxes ───────────────────────────────────────────

it('keeps the footnote of a text box past the last shape the model holds', function (): void {
    $doc = seRead(str_repeat(RawDocx::p(seShape(null)), Shapes::MAX_SHAPES) . RawDocx::p(seShape(RawDocx::p(RawDocx::r('box') . seNote(2)))), [2 => seText('the note')]);

    expect(array_slice($doc['blocks'], Shapes::MAX_SHAPES))->toBe([
        ['type' => 'paragraph', 'runs' => [['text' => 'box']]],
        ['type' => 'paragraph', 'runs' => [['text' => 'the note']]],
    ]);
});

it('keeps the footnote of a text box inside another, after the outer one', function (): void {
    $doc = seRead(RawDocx::p(seShape(seText('outer') . RawDocx::p(seShape(RawDocx::p(RawDocx::r('inner') . seNote(2)))))), [2 => seText('the note')]);

    expect(array_column($doc['blocks'], 'type'))->toBe(['shape', 'paragraph'])
        ->and($doc['blocks'][1]['runs'][0]['text'])->toBe('the note')
        ->and(json_encode($doc['blocks'][0]))->toContain('inner');
});

it('keeps the footnote a text box in a footnote refers to, in that footnote', function (): void {
    $doc = seRead(RawDocx::p(RawDocx::r('body') . seNote(2)), [
        2 => RawDocx::p(RawDocx::r('first') . seShape(RawDocx::p(RawDocx::r('box') . seNote(3)))),
        3 => seText('second'),
    ]);

    expect(array_map(static fn (array $b): string => $b['runs'][0]['text'], $doc['blocks'][0]['runs'][1]['footnote']['blocks']))->toBe(['first', 'box', 'second']);
});

it('reads footnotes whose text boxes refer to each other once each', function (): void {
    $boxed = static fn (string $text, int ...$ids): string => RawDocx::p(RawDocx::r($text) . seShape(RawDocx::p(RawDocx::r('box') . implode('', array_map(seNote(...), $ids)))));
    $notes = [];
    for ($i = 2; $i < 40; $i++) {
        $notes[$i] = $boxed("note{$i}.", 2, $i, $i + 1, $i + 1, $i + 2);
    }
    $doc = seRead(RawDocx::p(RawDocx::r('body') . implode('', array_map(seNote(...), array_keys($notes)))), $notes);

    // Once as itself, and at most once more after a box in another footnote.
    foreach (array_keys($notes) as $i) {
        expect(substr_count((string) json_encode($doc), "note{$i}."))->toBeGreaterThan(0)->toBeLessThanOrEqual(2);
    }
});
