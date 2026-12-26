<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\RawDocx;

/*
 * The default read accepts tracked changes. A deleted (or moved away) paragraph mark
 * joins its paragraph to the one after it, and nothing of how the reader carries
 * that mark may reach the model.
 */

const APM_BY = ' w:id="9" w:author="Ann" w:date="2026-11-20T10:00:00Z"';

function apmMark(string $kind): string
{
    return '<w:rPr><w:' . $kind . APM_BY . '/></w:rPr>';
}

/** Each paragraph's text, a heading as `#text`, any other block by its type. */
function apmTexts(array $doc): array
{
    return array_map(static fn (array $b): string => isset($b['runs'])
        ? ($b['type'] === 'heading' ? '#' : '') . implode('', array_column($b['runs'], 'text'))
        : $b['type'], $doc['blocks']);
}

/** @param list<string> $blocks nested inside this many quotes */
function apmQuoted(string $inner, int $levels): string
{
    return str_repeat('<w:sdt><w:sdtPr><w:tag w:val="lastword:quote"/></w:sdtPr><w:sdtContent>', $levels)
        . $inner . str_repeat('</w:sdtContent></w:sdt>', $levels);
}

it('joins a paragraph whose mark was moved away, and invents no deletion', function (): void {
    $read = Agent::read(RawDocx::bytes(RawDocx::p(RawDocx::r('one '), apmMark('moveFrom')) . RawDocx::p(RawDocx::r('two'))));

    expect($read['blocks'])->toBe([['type' => 'paragraph', 'runs' => [['text' => 'one two']]]])
        ->and(json_encode($read))->not->toContain('accepted')
        ->and(Agent::read(Agent::toBytes($read)))->not->toHaveKey('trackedChanges');
});

it('joins a deleted mark at any depth a file can nest', function (string $kind): void {
    $read = Agent::read(RawDocx::bytes(apmQuoted(RawDocx::p(RawDocx::r('one '), apmMark($kind)) . RawDocx::p(RawDocx::r('two')), 80)));

    $inner = $read['blocks'];
    for ($i = 0; $i < 80; $i++) {
        $inner = $inner[0]['blocks'];
    }
    expect($inner)->toBe([['type' => 'paragraph', 'runs' => [['text' => 'one two']]]])
        ->and(json_encode($read, depth: 1024))->not->toContain('revision');
})->with(['del', 'moveFrom']);

it('never shows deleted text in markdown, however deep it is', function (): void {
    $by = ['id' => 'd', 'author' => 'Ann'];
    $gone = ['runs' => [['text' => 'keep'], ['text' => 'SECRET', 'revision' => ['delete' => $by]]]];
    $quotes = ['type' => 'paragraph'] + $gone;
    $item = $gone;
    for ($i = 0; $i < 100; $i++) {
        $quotes = ['type' => 'quote', 'blocks' => [$quotes]];
        $item = ['runs' => [['text' => 'x']], 'children' => [$item]];
    }
    $doc = ['blocks' => [$quotes, ['type' => 'list', 'items' => [$item]]]];

    expect(Agent::toMarkdown($doc))->toContain('keep')->not->toContain('SECRET')
        ->and(json_encode(Agent::toPortable($doc), depth: 2048))->not->toContain('SECRET')
        ->and(Agent::describe($doc))->toContain('Words: 102')->toContain('Tracked changes: ');
});

it('checks a tracked change, a comment and a link at any depth', function (array $run): void {
    $block = ['type' => 'paragraph', 'runs' => [$run]];
    for ($i = 0; $i < 70; $i++) {
        $block = ['type' => 'quote', 'blocks' => [$block]];
    }
    expect(Agent::validate(['blocks' => [$block]]))->not->toBe([]);
})->with([
    'a revision without an author' => [['text' => 'x', 'revision' => ['insert' => ['id' => 'a']]]],
    'a comment that is not there' => [['text' => 'x', 'comments' => ['c1']]],
    'a link to nothing' => [['text' => 'x', 'link' => '#nowhere']],
]);

// ─── An empty paragraph after the deleted mark ───────────────────────────

it('joins into the empty paragraph that follows, not past it', function (string $empty, array $expected): void {
    $body = RawDocx::p(RawDocx::r('one'), apmMark('del')) . $empty . RawDocx::p(RawDocx::r('two'));
    $read = Agent::read(RawDocx::bytes($body));

    expect(apmTexts($read))->toBe($expected)
        ->and(json_encode($read))->not->toContain('revision')
        ->and(Agent::validate($read))->toBe([]);
})->with([
    'an empty paragraph' => ['<w:p/>', ['one', 'two']],
    'two empty paragraphs' => ['<w:p/><w:p/>', ['one', 'two']],
    'an empty paragraph whose own mark is deleted' => [RawDocx::p('', apmMark('del')), ['onetwo']],
    'a deleted empty one, then a live one' => [RawDocx::p('', apmMark('del')) . '<w:p/>', ['one', 'two']],
    'a paragraph whose whole text is deleted' => [RawDocx::p('<w:del' . APM_BY . '><w:r><w:delText>x</w:delText></w:r></w:del>'), ['one', 'two']],
    'an empty heading, whose properties the text takes' => [RawDocx::p('', '<w:pStyle w:val="Heading2"/>'), ['#one', 'two']],
]);

it('does the same after the last item of a list, and in a cell, a quote and a footnote', function (): void {
    $pair = RawDocx::p(RawDocx::r('one'), apmMark('del')) . '<w:p/>' . RawDocx::p(RawDocx::r('two'));
    $cell = Agent::read(RawDocx::bytes('<w:tbl><w:tr><w:tc>' . $pair . '</w:tc></w:tr></w:tbl>'));
    expect(apmTexts($cell['blocks'][0]['rows'][0]['cells'][0]))->toBe(['one', 'two']);

    $quote = Agent::read(RawDocx::bytes(apmQuoted($pair, 1)));
    expect(apmTexts($quote['blocks'][0]))->toBe(['one', 'two']);

    $note = Agent::read(RawDocx::bytes(
        RawDocx::p(RawDocx::r('x') . '<w:r><w:footnoteReference w:id="2"/></w:r>'),
        ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . $pair . '</w:footnote>')],
        ['rId2' => ['footnotes', 'footnotes.xml']],
    ));
    expect(apmTexts($note['blocks'][0]['runs'][1]['footnote']))->toBe(['one', 'two']);

    $item = static fn (string $text, string $mark = ''): string => RawDocx::p($text === '' ? '' : RawDocx::r($text), '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' . $mark);
    $list = Agent::read(RawDocx::bytes($item('a') . $item('one', apmMark('del')) . '<w:p/>' . RawDocx::p(RawDocx::r('two'))));
    expect($list['blocks'][0]['items'])->toBe([['runs' => [['text' => 'a']]]])
        ->and(apmTexts(['blocks' => array_slice($list['blocks'], 1)]))->toBe(['one', 'two']);
});

it('leaves no empty paragraph behind when nothing joined into it', function (): void {
    $item = RawDocx::p('', '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' . apmMark('del'));

    expect(Agent::read(RawDocx::bytes($item . '<w:p/>' . RawDocx::p(RawDocx::r('two'))))['blocks'])
        ->toBe([['type' => 'paragraph', 'runs' => [['text' => 'two']]]]);
});

it('keeps the empty paragraph when tracked changes are kept, so accepting them later gives the same', function (): void {
    $body = RawDocx::p(RawDocx::r('one'), apmMark('del')) . '<w:p/><w:p/>' . RawDocx::p(RawDocx::r('two'));
    $read = Agent::read(RawDocx::bytes($body), ['preserveTrackedChanges' => true]);

    expect(apmTexts($read))->toBe(['one', '', 'two'])
        ->and($read['blocks'][1])->toBe(['type' => 'paragraph', 'runs' => []])
        ->and(Agent::validate($read))->toBe([])
        ->and(Agent::toMarkdown($read))->toBe("one\n\ntwo\n");
    $bytes = Agent::toBytes($read);
    expect(Agent::read($bytes, ['preserveTrackedChanges' => true]))->toBe($read)
        ->and(apmTexts(Agent::read($bytes)))->toBe(['one', 'two']);
});

it('keeps no empty paragraph anywhere else', function (): void {
    $body = '<w:p/>' . RawDocx::p(RawDocx::r('one')) . '<w:p/>' . RawDocx::p(RawDocx::r('two'));

    expect(apmTexts(Agent::read(RawDocx::bytes($body))))->toBe(['one', 'two'])
        ->and(apmTexts(Agent::read(RawDocx::bytes($body), ['preserveTrackedChanges' => true])))->toBe(['one', 'two']);
});

it('describes the blocks and the words of the same view (#11)', function () {
    $mark = ['delete' => ['id' => 'r1', 'author' => 'A']];
    $doc = ['title' => 'T', 'blocks' => [
        ['type' => 'paragraph', 'runs' => [['text' => 'one ']], 'revision' => $mark],
        ['type' => 'paragraph', 'runs' => [['text' => 'two']]],
        ['type' => 'heading', 'level' => 1, 'runs' => [['text' => 'three']]],
    ]];

    expect(Agent::validate($doc))->toBe([]);
    $text = Agent::describe($doc);

    // Accepting joins the first two paragraphs into one.
    expect($text)->toContain('Blocks: 2'."\n")->toContain('Block types: 1 paragraph, 1 heading')->toContain('Words: 4')->toContain('Tracked changes: 1');

    unset($doc['blocks'][0]['revision']);
    expect(Agent::describe($doc))->toContain('Blocks: 3'."\n")->toContain('Block types: 2 paragraph, 1 heading');
});

it('keeps a bookmark whose text was deleted, as a point (#10)', function (string $kind) {
    $by = ['id' => 'r1', 'author' => 'A'];
    $gone = ['text' => 'gone', 'bookmark' => 'results', 'revision' => ['delete' => $by]];
    $blocks = match ($kind) {
        'beside text' => [['type' => 'paragraph', 'runs' => [['text' => 'keep '], $gone]]],
        'alone' => [['type' => 'paragraph', 'runs' => [$gone]]],
        'with its paragraph mark' => [['type' => 'paragraph', 'runs' => [$gone], 'revision' => ['delete' => ['id' => 'r2'] + $by]]],
        'in a list' => [['type' => 'list', 'items' => [['runs' => [$gone]], ['runs' => [['text' => 'item']]]]]],
    };
    $doc = ['title' => 'T', 'blocks' => [...$blocks, ['type' => 'paragraph', 'runs' => [['text' => 'see', 'link' => '#results']]]]];
    expect(Agent::validate($doc))->toBe([]);

    $read = Agent::read(Agent::toBytes($doc));
    $json = json_encode($read['blocks'], JSON_THROW_ON_ERROR);

    expect($json)->toContain('{"text":"","bookmark":"results"}')->toContain('"link":"#results"')->not->toContain('gone')
        ->and($read)->not->toHaveKey('unrepresented')
        ->and(Agent::validate($read))->toBe([]);

    // The bridges carry no bookmark and must say so, deleted text or not.
    foreach ([Agent::toMarkdownWithReport($doc), Agent::toPortable($doc)['content']] as $out) {
        expect(json_encode($out))->not->toContain('gone')
            ->and(array_column($out['report']['dropped'], 'kind'))->toContain('link');
    }
})->with(['beside text', 'alone', 'with its paragraph mark', 'in a list']);
