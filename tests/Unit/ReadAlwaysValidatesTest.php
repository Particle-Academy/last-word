<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\RawDocx;

/*
 * Whatever a .docx holds, what read() returns passes validate() and can be written.
 */

const RAV_BY = ' w:id="9" w:author="Ann"';

/** `#1[` opens comment 1, `#1]` closes it, `#1!` is its reference; the rest is body XML. */
function ravComments(string $body, int $comments, array $options = [], string $extended = ''): array
{
    $xml = (string) preg_replace_callback('/#(\d)([\[\]!])/', static fn (array $m): string => match ($m[2]) {
        '[' => '<w:commentRangeStart w:id="' . $m[1] . '"/>',
        ']' => '<w:commentRangeEnd w:id="' . $m[1] . '"/>',
        '!' => '<w:r><w:commentReference w:id="' . $m[1] . '"/></w:r>',
    }, $body);
    $list = '';
    for ($i = 1; $i <= $comments; $i++) {
        $list .= '<w:comment w:id="' . $i . '" w:author="Ann"><w:p w14:paraId="0000000' . $i . '" xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml">' . RawDocx::r('note ' . $i) . '</w:p></w:comment>';
    }
    $parts = ['word/comments.xml' => RawDocx::part('comments', $list)];
    $rels = ['rIdC' => ['comments', 'comments.xml']];
    if ($extended !== '') {
        $parts['word/commentsExtended.xml'] = '<w15:commentsEx xmlns:w15="http://schemas.microsoft.com/office/word/2012/wordml">' . $extended . '</w15:commentsEx>';
        $rels['rIdX'] = ['commentsExtended', 'commentsExtended.xml'];
    }

    return Agent::read(RawDocx::bytes($xml, $parts, $rels), $options);
}

/** Valid, and still valid once written and read back. */
function ravSound(array $doc): void
{
    expect(Agent::validate($doc))->toBe([]);
    expect(Agent::validate(Agent::read(Agent::toBytes($doc), ['preserveTrackedChanges' => true])))->toBe([]);
}

function ravMark(string $id, string $name, string $inner): string
{
    return '<w:bookmarkStart w:id="' . $id . '" w:name="' . $name . '"/>' . $inner . '<w:bookmarkEnd w:id="' . $id . '"/>';
}

// ─── Comments ────────────────────────────────────────────────────────────

it('keeps a comment whole over a bookmark inside it', function (): void {
    $r = RawDocx::r(...);
    $doc = ravComments(RawDocx::p('#1[' . $r('one ') . ravMark('5', 'here', $r('two ', '<w:b/>') . $r('three ')) . $r('four') . '#1]#1!'), 1);

    ravSound($doc);
    expect(array_column($doc['blocks'][0]['runs'], 'text'))->toBe(['one ', '', 'two ', 'three four'])
        ->and(array_column($doc['blocks'][0]['runs'], 'comments'))->toBe([['c1'], ['c1'], ['c1'], ['c1']])
        ->and($doc['blocks'][0]['runs'][1]['bookmark'])->toBe('here');
});

it('keeps a comment whole over another comment\'s point inside it', function (): void {
    $doc = ravComments(RawDocx::p('#1[' . RawDocx::r('one ') . '#2!' . RawDocx::r('two') . '#1]#1!'), 2);

    ravSound($doc);
    expect($doc['blocks'][0]['runs'])->toBe([
        ['text' => 'one ', 'comments' => ['c1']],
        ['text' => '', 'comments' => ['c1', 'c2']],
        ['text' => 'two', 'comments' => ['c1']],
    ])->and($doc)->not->toHaveKey('unrepresented');
});

it('drops and counts a comment on what the model holds as plain text, with its replies', function (string $body): void {
    $reply = '<w15:commentEx w15:paraId="00000002" w15:paraIdParent="00000001" w15:done="0"/>';
    $doc = ravComments($body . RawDocx::p(RawDocx::r('after')), 2, extended: $reply);

    ravSound($doc);
    expect($doc)->not->toHaveKey('comments')
        ->and($doc['unrepresented'])->toBe([['where' => '/comments', 'kind' => 'comment', 'count' => 2]]);
})->with([
    'a code paragraph' => [RawDocx::p('#1[' . RawDocx::r('code') . '#1]#1!', '<w:pStyle w:val="CodeBlock"/>')],
    'our own code block' => ['<w:sdt><w:sdtPr><w:tag w:val="lastword:code:php"/></w:sdtPr><w:sdtContent>' . RawDocx::p('#1[' . RawDocx::r('code') . '#1]#1!') . '</w:sdtContent></w:sdt>'],
    'the title' => [RawDocx::p('#1[' . RawDocx::r('A title') . '#1]#1!', '<w:pStyle w:val="Title"/>')],
    'a page break alone' => [RawDocx::p('#1[<w:r><w:br w:type="page"/></w:r>#1]#1!')],
]);

it('keeps the part of a comment the model can hold when the range runs into code', function (): void {
    $doc = ravComments(RawDocx::p('#1[' . RawDocx::r('text'))
        . RawDocx::p(RawDocx::r('code') . '#1]#1!', '<w:pStyle w:val="CodeBlock"/>') . RawDocx::p(RawDocx::r('after')), 1);

    ravSound($doc);
    expect($doc['blocks'][0]['runs'])->toBe([['text' => 'text', 'comments' => ['c1']]])
        ->and($doc['blocks'][2]['runs'])->toBe([['text' => 'after']])
        ->and($doc)->not->toHaveKey('unrepresented');
});

it('takes the comments of every run in a w:fldSimple', function (): void {
    $doc = ravComments(RawDocx::p('<w:fldSimple w:instr=" AUTHOR ">' . RawDocx::r('Ann ') . '#1[' . RawDocx::r('Lee') . '#1]#1!' . '</w:fldSimple>'), 1);

    ravSound($doc);
    expect($doc['blocks'][0]['runs'])->toBe([['text' => 'Ann Lee', 'comments' => ['c1'], 'field' => '{author}']]);
});

it('keeps a comment more than 64 levels deep', function (): void {
    $open = str_repeat('<w:sdt><w:sdtPr><w:tag w:val="lastword:quote"/></w:sdtPr><w:sdtContent>', 80);
    ravSound(ravComments($open . RawDocx::p('#1[' . RawDocx::r('deep') . '#1]#1!') . str_repeat('</w:sdtContent></w:sdt>', 80), 1));
});

// ─── Tracked changes ─────────────────────────────────────────────────────

it('keeps no tracked change on what has no text, and counts it', function (string $body, array $runs, int $count): void {
    $doc = Agent::read(RawDocx::bytes($body . RawDocx::p(RawDocx::r('after'))), ['preserveTrackedChanges' => true]);

    ravSound($doc);
    expect($doc['blocks'][0])->toBe(['type' => 'paragraph', 'runs' => $runs])
        ->and($doc['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'tracked-change', 'count' => $count]]);
})->with([
    'an inserted paragraph holding only a bookmark' => [
        RawDocx::p(ravMark('5', 'here', ''), '<w:rPr><w:ins' . RAV_BY . '/></w:rPr>'),
        [['text' => '', 'bookmark' => 'here']], 1,
    ],
    'an inserted field with an empty result' => [
        RawDocx::p(RawDocx::r('x') . '<w:ins' . RAV_BY . '><w:fldSimple w:instr=" AUTHOR "/></w:ins>'
            . '<w:ins' . RAV_BY . '><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> PAGE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:ins>'),
        [['text' => 'x'], ['text' => '', 'field' => '{author}'], ['text' => '', 'field' => '{page}']], 2,
    ],
]);

it('drops an empty list item whose mark is deleted, as accepting it does', function (): void {
    $item = static fn (string $inner, string $mark = ''): string => RawDocx::p($inner, '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' . $mark);
    $doc = Agent::read(RawDocx::bytes($item(RawDocx::r('a')) . $item('', '<w:rPr><w:del' . RAV_BY . '/></w:rPr>') . $item(RawDocx::r('b')) . $item('', '<w:rPr><w:ins' . RAV_BY . '/></w:rPr>')), ['preserveTrackedChanges' => true]);

    ravSound($doc);
    expect($doc['blocks'][0]['items'])->toBe([['runs' => [['text' => 'a']]], ['runs' => [['text' => 'b']]], ['runs' => []]])
        ->and($doc['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'tracked-change', 'count' => 2]]);
});

it('never shows a field\'s deleted text as live', function (string $field): void {
    $doc = Agent::read(RawDocx::bytes(RawDocx::p($field)), ['preserveTrackedChanges' => true]);

    ravSound($doc);
    expect(json_encode($doc['blocks']))->not->toContain('GONE')->toContain('Ann');
})->with([
    'a simple field' => ['<w:fldSimple w:instr=" AUTHOR ">' . RawDocx::r('Ann') . '<w:del' . RAV_BY . '><w:r><w:delText>GONE</w:delText></w:r></w:del></w:fldSimple>'],
    'a complex field' => ['<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> AUTHOR </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>'
        . '<w:del' . RAV_BY . '><w:r><w:delText>GONE</w:delText></w:r></w:del>' . RawDocx::r('Ann') . '<w:r><w:fldChar w:fldCharType="end"/></w:r>'],
]);

it('reads text inserted, then moved away, as inserted then deleted', function (): void {
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p('<w:moveFromRangeStart w:id="1" w:name="m" w:author="Ann"/><w:ins' . RAV_BY . '><w:moveFrom' . RAV_BY . '>' . RawDocx::r('x') . '</w:moveFrom></w:ins><w:moveFromRangeEnd w:id="1"/>')
        . RawDocx::p('<w:moveToRangeStart w:id="2" w:name="m" w:author="Ann"/><w:moveTo' . RAV_BY . '>' . RawDocx::r('x') . '</w:moveTo><w:moveToRangeEnd w:id="2"/>'),
    ), ['preserveTrackedChanges' => true]);

    ravSound($doc);
    expect(array_keys($doc['blocks'][0]['runs'][0]['revision']))->toBe(['insert', 'delete'])
        ->and(array_keys($doc['blocks'][1]['runs'][0]['revision']))->toBe(['insert']);
});

// ─── Numbers no document should hold ─────────────────────────────────────

it('leaves out a number outside the model\'s range', function (string $body, string $sectPr = '', array $parts = []): void {
    foreach ([false, true] as $preserve) {
        $doc = Agent::read(RawDocx::bytes($body, $parts, $parts === [] ? [] : ['rIdH' => ['header', 'header1.xml']], $sectPr), ['preserveTrackedChanges' => $preserve]);
        ravSound($doc);
        expect(json_encode($doc))->toBeString(); // no infinite number
    }
})->with(function (): iterable {
    $r = RawDocx::r('x');
    $change = static fn (string $old): string => RawDocx::p(RawDocx::r('x', '<w:rPrChange' . RAV_BY . '><w:rPr>' . $old . '</w:rPr></w:rPrChange>'));
    $paraChange = static fn (string $old): string => RawDocx::p(RawDocx::r('x'), '<w:pPrChange' . RAV_BY . '><w:pPr>' . $old . '</w:pPr></w:pPrChange>');
    yield 'a font size of 0' => [RawDocx::p(RawDocx::r('x', '<w:sz w:val="0"/>'))];
    yield 'an old font size of 0' => [$change('<w:sz w:val="0"/>')];
    yield 'a negative old font size' => [$change('<w:sz w:val="-4"/>')];
    yield 'an infinite font size' => [RawDocx::p(RawDocx::r('x', '<w:sz w:val="1e999"/>'))];
    yield 'an infinite letter spacing' => [RawDocx::p(RawDocx::r('x', '<w:spacing w:val="1e999"/>'))];
    yield 'a line height of 0' => [RawDocx::p($r, '<w:spacing w:line="0" w:lineRule="auto"/>')];
    yield 'an old line height of 0' => [$paraChange('<w:spacing w:line="0" w:lineRule="auto"/>')];
    yield 'an old negative space before' => [$paraChange('<w:spacing w:before="-20"/>')];
    yield 'an old negative indent' => [$paraChange('<w:ind w:left="-20" w:right="-20"/>')];
    yield 'an infinite space' => [RawDocx::p($r, '<w:spacing w:before="1e999" w:after="1e999"/><w:ind w:left="1e999"/>')];
    yield 'an old font with a control character' => [$change('<w:rFonts w:ascii="A&#x85;B"/>')];
    yield 'an old font of 300 characters' => [$change('<w:rFonts w:ascii="' . str_repeat('f', 300) . '"/>')];
    yield 'an outline level of -5' => [RawDocx::p($r, '<w:outlineLvl w:val="-5"/>')];
    yield 'a table 0 wide' => ['<w:tbl><w:tblPr><w:tblW w:w="0" w:type="pct"/></w:tblPr><w:tr><w:tc>' . RawDocx::p($r) . '</w:tc></w:tr></w:tbl>'];
    yield 'a table 200% wide' => ['<w:tbl><w:tblPr><w:tblW w:w="10000" w:type="pct"/></w:tblPr><w:tr><w:tc>' . RawDocx::p($r) . '</w:tc></w:tr></w:tbl>'];
    yield 'a column of negative width' => ['<w:tbl><w:tblGrid><w:gridCol w:w="-100"/><w:gridCol w:w="500"/></w:tblGrid><w:tr><w:tc>' . RawDocx::p($r) . '</w:tc><w:tc>' . RawDocx::p($r) . '</w:tc></w:tr></w:tbl>'];
    yield 'an infinite cell margin' => ['<w:tbl><w:tblPr><w:tblCellMar><w:left w:w="1e999"/></w:tblCellMar></w:tblPr><w:tr><w:tc>' . RawDocx::p($r) . '</w:tc></w:tr></w:tbl>'];
    yield 'negative header and footer distances' => [RawDocx::p($r), '<w:pgMar w:top="1e999" w:left="-5" w:header="-20" w:footer="-20"/>'];
    yield 'a page frame wider than the page' => [RawDocx::p($r), '<w:pgBorders w:offsetFrom="page">' . implode('', array_map(static fn (string $e): string => '<w:' . $e . ' w:val="single" w:sz="8" w:space="9000" w:color="auto"/>', ['top', 'left', 'bottom', 'right'])) . '</w:pgBorders>'];
    yield 'a default font size of 0' => [RawDocx::p($r), '', ['word/styles.xml' => RawDocx::part('styles', '<w:docDefaults><w:rPrDefault><w:rPr><w:sz w:val="0"/></w:rPr></w:rPrDefault></w:docDefaults>')]];
    yield 'a header font size of 0' => [RawDocx::p($r), '<w:headerReference w:type="default" r:id="rIdH"/>', ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('h', '<w:sz w:val="0"/>')))]];
});

// ─── Footnotes and sections ──────────────────────────────────────────────

/** @param array<string, mixed> $options */
function ravNote(string $note, array $options = []): array
{
    return Agent::read(RawDocx::bytes(
        RawDocx::p(RawDocx::r('body') . '<w:r><w:footnoteReference w:id="2"/></w:r>'),
        ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . $note . '</w:footnote>')],
        ['rIdF' => ['footnotes', 'footnotes.xml']],
    ), $options);
}

it('leaves a page break out of a footnote, at any depth, and counts it', function (): void {
    $break = RawDocx::p(RawDocx::r('note') . '<w:r><w:br w:type="page"/></w:r>');
    $doc = ravNote($break . '<w:tbl><w:tr><w:tc>' . $break . '</w:tc></w:tr></w:tbl>');

    ravSound($doc);
    expect(json_encode($doc))->not->toContain('pageBreak')
        ->and($doc['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'layout-not-preserved', 'count' => 2]]);
});

it('drops the mark of a footnote whose text is all deleted', function (): void {
    $doc = ravNote('<w:p><w:pPr><w:rPr><w:del' . RAV_BY . '/></w:rPr></w:pPr><w:del' . RAV_BY . '><w:r><w:delText>gone</w:delText></w:r></w:del>' . ravMark('5', 'x', '') . '</w:p>');

    ravSound($doc);
    expect($doc['blocks'])->toBe([['type' => 'paragraph', 'runs' => [['text' => 'body']]]]);
});

it('fits a continuous section\'s columns to the page the model keeps', function (): void {
    // The section's own margins leave room for 20 columns; the page it shares does not.
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p(RawDocx::r('a'), '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:left="5000" w:right="5000"/></w:sectPr>')
        . RawDocx::p(RawDocx::r('b')),
        [], [], '<w:type w:val="continuous"/><w:pgMar w:left="0" w:right="0"/><w:cols w:num="20" w:space="0"/>',
    ));

    ravSound($doc);
    expect($doc['blocks'][1]['page']['start'])->toBe('continuous')
        ->and($doc['blocks'][1]['page']['columns']['count'])->toBeLessThan(20);
});

// The same file, and the same counts, as the Node port's test of this.
it('counts each formatting value it leaves out', function (): void {
    $words = static fn (string $t): string => RawDocx::p(RawDocx::r($t));
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p(RawDocx::r('x', '<w:color w:val="red"/><w:sz w:val="0"/><w:shd w:fill="zz"/>'), '<w:shd w:fill="x"/><w:spacing w:line="-240" w:lineRule="auto"/>')
        . '<w:tbl><w:tblPr><w:tblW w:w="9000" w:type="pct"/><w:tblBorders><w:insideH w:val="wave" w:sz="0" w:color="red"/></w:tblBorders></w:tblPr><w:tblGrid><w:gridCol w:w="-5"/><w:gridCol w:w="50"/></w:tblGrid>'
        . '<w:tr><w:tc><w:tcPr><w:tcBorders><w:top w:val="wave"/></w:tcBorders><w:shd w:fill="none"/></w:tcPr>' . $words('c') . '</w:tc></w:tr></w:tbl>',
        [], [], '<w:pgMar w:top="1440" w:header="-20" w:footer="-1"/>',
    ));

    ravSound($doc);
    expect($doc['blocks'][0])->toBe(['type' => 'paragraph', 'runs' => [['text' => 'x']]])
        ->and($doc['blocks'][1])->not->toHaveKeys(['width', 'widths'])
        ->and($doc['unrepresented'])->toBe([
            ['where' => '/page', 'kind' => 'layout-not-preserved', 'count' => 2],
            ['where' => '/blocks', 'kind' => 'format-approximated', 'count' => 12],
        ]);
});

it('drops the comment that would be one too many on a run, and counts it', function (): void {
    $each = static fn (string $end): string => implode('', array_map(static fn (int $i): string => sprintf($end, $i), range(1, 32)));
    $list = implode('', array_map(static fn (int $i): string => '<w:comment w:id="' . $i . '" w:author="Ann">' . RawDocx::p(RawDocx::r('n')) . '</w:comment>', range(1, 33)));
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p($each('<w:commentRangeStart w:id="%d"/>') . RawDocx::r('a') . '<w:r><w:commentReference w:id="33"/></w:r>' . RawDocx::r('b') . $each('<w:commentRangeEnd w:id="%d"/>')),
        ['word/comments.xml' => RawDocx::part('comments', $list)], ['rIdC' => ['comments', 'comments.xml']],
    ));

    ravSound($doc);
    expect($doc['comments'])->toHaveCount(32)
        ->and($doc['unrepresented'])->toBe([['where' => '/comments', 'kind' => 'comment', 'count' => 1]]);
});

it('puts a footnote mark inside a w:fldSimple after the field', function (): void {
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p('<w:fldSimple w:instr=" AUTHOR ">' . RawDocx::r('An') . '<w:r><w:footnoteReference w:id="2"/></w:r>' . RawDocx::r('n') . '</w:fldSimple>'),
        ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . RawDocx::p(RawDocx::r('note')) . '</w:footnote>')], ['rIdF' => ['footnotes', 'footnotes.xml']],
    ));

    ravSound($doc);
    expect($doc['blocks'][0]['runs'][0])->toBe(['text' => 'Ann', 'field' => '{author}'])
        ->and($doc['blocks'][0]['runs'][1])->toHaveKey('footnote');
});
