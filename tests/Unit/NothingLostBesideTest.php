<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\RawDocx;

/*
 * What shares a paragraph with something that becomes a block of its own -- a table of
 * contents, a picture, a page break -- stays in the document.
 */

const NL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

const NL_PICTURE = '<w:r><w:drawing><wp:inline><wp:extent cx="95250" cy="95250"/><a:graphic><a:graphicData><a:blip r:embed="i"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';

const NL_MARK = '<w:r><w:footnoteReference w:id="2"/></w:r>';

function nlField(string $type): string
{
    return '<w:fldChar w:fldCharType="' . $type . '"/>';
}

/** A table of contents as Word nests it in runs, `$close` ending it. */
function nlToc(bool $close = true): string
{
    return '<w:r>' . nlField('begin') . '</w:r><w:r><w:instrText>TOC \o "1-3"</w:instrText></w:r><w:r>' . nlField('separate') . '</w:r>' . RawDocx::r('entry') . ($close ? '<w:r>' . nlField('end') . '</w:r>' : '');
}

function nlRead(string $body, string $note = '', array $options = []): array
{
    $doc = Agent::read(RawDocx::bytes(
        $body,
        ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . ($note !== '' ? $note : RawDocx::p(RawDocx::r('note'))) . '</w:footnote>'), 'word/media/i.png' => base64_decode(NL_PNG)],
        ['f' => ['footnotes', 'footnotes.xml'], 'i' => ['image', 'media/i.png']],
    ), $options);
    expect(Agent::validate($doc))->toBe([]);

    return $doc;
}

/** Each block as its type, or its text when it has runs ("^" for a footnote mark). */
function nlOutline(array $blocks): array
{
    return array_map(static fn (array $b): string => isset($b['runs'])
        ? implode('', array_map(static fn (array $r): string => isset($r['footnote']) ? '^' : $r['text'], $b['runs']))
        : $b['type'], $blocks);
}

it('keeps the text around a table of contents, whatever holds both', function (string $body): void {
    foreach ([[], ['preserveTrackedChanges' => true]] as $options) {
        expect(nlOutline(nlRead($body, '', $options)['blocks']))->toBe(['BEFORE', 'toc', 'AFTER']);
    }
})->with(function (): array {
    $ins = static fn (string $inner): string => '<w:ins w:id="1" w:author="A">' . $inner . '</w:ins>';
    $all = RawDocx::r('BEFORE') . nlToc() . RawDocx::r('AFTER');

    return [
        'the paragraph alone' => [RawDocx::p($all)],
        'an insertion' => [RawDocx::p($ins($all))],
        'an insertion in a tag' => [RawDocx::p('<w:smartTag>' . $ins($all) . '</w:smartTag>')],
        'one run' => [RawDocx::p('<w:r><w:rPr><w:b/></w:rPr><w:t>BEFORE</w:t>' . nlField('begin') . '<w:instrText>TOC</w:instrText>' . nlField('separate') . '<w:t>entry</w:t>' . nlField('end') . '<w:t>AFTER</w:t></w:r>')],
        'a simple field in an insertion' => [RawDocx::p($ins(RawDocx::r('BEFORE') . '<w:fldSimple w:instr="TOC">' . RawDocx::r('entry') . '</w:fldSimple>' . RawDocx::r('AFTER')))],
        'one that ends in another paragraph' => [RawDocx::p($ins(RawDocx::r('BEFORE') . nlToc(false))) . RawDocx::p($ins(RawDocx::r('entry') . '<w:r>' . nlField('end') . '</w:r>' . RawDocx::r('AFTER')))],
    ];
});

it('keeps the formatting of a run cut in two by a table of contents', function (): void {
    $run = '<w:r><w:rPr><w:b/></w:rPr><w:t>BEFORE</w:t>' . nlField('begin') . '<w:instrText>TOC</w:instrText>' . nlField('separate') . nlField('end') . '<w:t>AFTER</w:t></w:r>';
    $doc = nlRead(RawDocx::p($run));

    expect([$doc['blocks'][0]['runs'][0]['bold'], $doc['blocks'][2]['runs'][0]['bold']])->toBe([true, true]);
});

it('keeps a picture and a footnote mark beside a table of contents', function (): void {
    expect(nlOutline(nlRead(RawDocx::p(NL_PICTURE . nlToc() . NL_MARK))['blocks']))->toBe(['image', 'toc', '^']);
});

it('keeps a footnote mark that has only a picture or a break beside it', function (string $inner, array $outline): void {
    $doc = nlRead(RawDocx::p($inner));

    expect(nlOutline($doc['blocks']))->toBe($outline)
        ->and((string) json_encode($doc))->toContain('"note"');
})->with([
    'mark, picture' => [NL_MARK . NL_PICTURE, ['^', 'image']],
    'picture, mark' => [NL_PICTURE . NL_MARK, ['^', 'image']],
    'mark, page break' => [NL_MARK . '<w:r><w:br w:type="page"/></w:r>', ['^', 'pageBreak']],
]);

it('keeps a comment beside a table of contents', function (string $body, array $commented): void {
    foreach ([[], ['preserveTrackedChanges' => true]] as $options) {
        $doc = Agent::read(RawDocx::bytes(
            strtr($body, ['[' => '<w:commentRangeStart w:id="1"/>', ']' => '<w:commentRangeEnd w:id="1"/>', '!' => '<w:r><w:commentReference w:id="1"/></w:r>']),
            ['word/comments.xml' => RawDocx::part('comments', '<w:comment w:id="1" w:author="Ann">' . RawDocx::p(RawDocx::r('note')) . '</w:comment>')],
            ['c' => ['comments', 'comments.xml']],
        ), $options);
        $on = [];
        foreach ($doc['blocks'] as $block) {
            foreach ($block['runs'] ?? [] as $run) {
                if (isset($run['comments'])) {
                    $on[] = $run['text'];
                }
            }
        }

        expect($on)->toBe($commented)
            ->and(array_column($doc['blocks'], 'type'))->toContain('toc')
            ->and($doc['comments'][0]['text'])->toBe('note')
            ->and($doc)->not->toHaveKey('unrepresented')
            ->and(Agent::validate($doc))->toBe([]);
    }
})->with([
    'on the text before' => [RawDocx::p('[' . RawDocx::r('before') . ']!' . nlToc()), ['before']],
    'on the text after' => [RawDocx::p(nlToc() . '[' . RawDocx::r('after') . ']!'), ['after']],
    'on the text both sides' => [RawDocx::p('[' . RawDocx::r('before') . nlToc() . RawDocx::r('after') . ']!'), ['before', 'after']],
    'a point after it' => [RawDocx::p(nlToc() . '!'), ['']],
    'a point before it' => [RawDocx::p('!' . nlToc()), ['']],
    'after one that ends in another paragraph' => [RawDocx::p('[' . RawDocx::r('before') . ']!' . nlToc(false)) . RawDocx::p(RawDocx::r('entry') . '<w:r>' . nlField('end') . '</w:r>' . RawDocx::r('after')), ['before']],
]);

it('drops and counts a page break inside a footnote', function (string $note): void {
    $doc = nlRead(RawDocx::p(RawDocx::r('x') . NL_MARK), $note);

    expect((string) json_encode($doc['blocks']))->not->toContain('pageBreak')->toContain('kept')
        ->and($doc['unrepresented'])->toBe([['where' => '/blocks', 'kind' => 'layout-not-preserved', 'count' => 1]]);
})->with([
    'alone in its paragraph' => [RawDocx::p(RawDocx::r('kept')) . RawDocx::p('<w:r><w:br w:type="page"/></w:r>')],
    'after text' => [RawDocx::p(RawDocx::r('kept') . '<w:r><w:br w:type="page"/></w:r>')],
    'in a table' => ['<w:tbl><w:tr><w:tc>' . RawDocx::p(RawDocx::r('kept')) . RawDocx::p('<w:r><w:br w:type="page"/></w:r>') . '</w:tc></w:tr></w:tbl>'],
]);
