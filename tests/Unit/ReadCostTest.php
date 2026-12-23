<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Schema\Comments;
use LastWord\Schema\Revisions;
use LastWord\Tests\Support\RawDocx;

/*
 * A small file cannot ask for much time or memory. Memory is measured against a
 * figure far above what the read needs and far below what it once took; time is
 * compared with itself at four times the size, so a busy machine does not matter much.
 */

const RC_MB = 1048576;

/** @return array{0: array<string, mixed>, 1: float, 2: float} the document, seconds and peak MB */
function rcRead(string $bytes, array $options = []): array
{
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = hrtime(true);
    $doc = Agent::read($bytes, $options);

    return [$doc, (hrtime(true) - $start) / 1e9, (memory_get_peak_usage() - $before) / RC_MB];
}

/** The body, `$n` sections that alternate two headers of `$n` paragraphs. */
function rcHeaders(int $n): string
{
    $parts = $rels = [];
    foreach ([1, 2] as $h) {
        $parts["word/header{$h}.xml"] = RawDocx::part('hdr', str_repeat(RawDocx::p(RawDocx::r("h{$h}")), $n));
        $rels["h{$h}"] = ['header', "header{$h}.xml"];
    }
    $body = '';
    for ($i = 0; $i < $n; $i++) {
        $body .= '<w:p><w:pPr><w:sectPr><w:headerReference w:type="default" r:id="h' . ($i % 2 + 1) . '"/><w:pgSz w:w="12240" w:h="15840"/></w:sectPr></w:pPr></w:p>';
    }

    return RawDocx::bytes($body, $parts, $rels);
}

function rcFootnotes(int $n): string
{
    return RawDocx::bytes(
        RawDocx::p(str_repeat('<w:r><w:footnoteReference w:id="2"/></w:r>', $n)),
        ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . str_repeat(RawDocx::p(RawDocx::r('n')), $n) . '</w:footnote>')],
        ['f' => ['footnotes', 'footnotes.xml']],
    );
}

/** `$n` characters under 240 elements of one kind, each in the next. */
function rcNested(string $element, int $n): string
{
    return str_repeat("<w:{$element}>", 240) . str_repeat('a', $n) . str_repeat("</w:{$element}>", 240);
}

it('reads text under nested elements once, not once a level', function (string $bytes, int $characters): void {
    [$doc, , $mb] = rcRead($bytes);

    expect($mb)->toBeLessThan(30)
        ->and(max(array_map(strlen(...), preg_split('/[^a]+/', (string) json_encode($doc)))))->toBe($characters);
})->with([
    'paragraphs in a comment' => [fn () => RawDocx::bytes(
        RawDocx::p('<w:commentRangeStart w:id="0"/>' . RawDocx::r('x') . '<w:commentRangeEnd w:id="0"/><w:r><w:commentReference w:id="0"/></w:r>'),
        ['word/comments.xml' => RawDocx::part('comments', '<w:comment w:id="0" w:author="A">' . str_repeat('<w:p>', 240) . RawDocx::r(str_repeat('a', 500000)) . str_repeat('</w:p>', 240) . '</w:comment>')],
        ['c' => ['comments', 'comments.xml']],
    ), Comments::MAX_TEXT - 239], // an empty line for each outer paragraph
    'instructions' => [fn () => RawDocx::bytes(RawDocx::p('<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r>' . rcNested('instrText', 500000) . '</w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>')), 0],
    'text' => [fn () => RawDocx::bytes(RawDocx::p('<w:r>' . rcNested('t', 500000) . '</w:r>')), 500000],
]);

it('reads a paragraph inside another in a comment as a line of its own', function (): void {
    $doc = Agent::read(RawDocx::bytes(
        RawDocx::p(RawDocx::r('x') . '<w:r><w:commentReference w:id="0"/></w:r>'),
        ['word/comments.xml' => RawDocx::part('comments', '<w:comment w:id="0" w:author="A"><w:p>' . RawDocx::r('out') . RawDocx::p(RawDocx::r('in')) . RawDocx::r('er') . '</w:p></w:comment>')],
        ['c' => ['comments', 'comments.xml']],
    ));

    expect($doc['comments'][0]['text'])->toBe("outer\nin");
});

it('holds a header many sections show, or a footnote many marks name, once in memory', function (string $bytes): void {
    [$doc, , $mb] = rcRead($bytes);

    expect($mb)->toBeLessThan(40)->and($doc)->not->toHaveKey('unrepresented');
})->with([
    'headers' => [fn () => rcHeaders(400)],
    'footnotes' => [fn () => rcFootnotes(400)],
]);

it('repeats a header or footnote only so often, and counts the rest', function (string $bytes, string $where, string $kind): void {
    [$doc, , $mb] = rcRead($bytes);

    expect($mb)->toBeLessThan(60)
        ->and(strlen((string) json_encode($doc)))->toBeLessThan(80 * RC_MB)
        ->and(array_column($doc['unrepresented'], 'kind'))->toContain($kind)
        ->and(array_column($doc['unrepresented'], 'where'))->toContain($where);
})->with([
    'headers' => [fn () => rcHeaders(1500), '/blocks/237/page/header', 'layout-not-preserved'],
    'footnotes' => [fn () => rcFootnotes(1500), '/blocks', 'structure-not-recovered'],
]);

it('holds a picture shown many times once in memory', function (): void {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==') . str_repeat("\0", RC_MB);
    $drawing = '<w:r><w:drawing><wp:inline><wp:extent cx="95250" cy="95250"/><a:graphic><a:graphicData><a:blip r:embed="i"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    [$doc, , $mb] = rcRead(RawDocx::bytes(str_repeat(RawDocx::p($drawing), 100), ['word/media/i.png' => $png], ['i' => ['image', 'media/i.png']]));

    expect($doc['blocks'])->toHaveCount(100)->and($mb)->toBeLessThan(20);
});

it('takes time in proportion to the file', function (callable $file, int $n, array $options = []): void {
    $cost = static function (int $n) use ($file, $options): float {
        $bytes = $file($n);

        return min(rcRead($bytes, $options)[1], rcRead($bytes, $options)[1]);
    };
    // Four times the size: 4 when linear, 16 when quadratic.
    $ratio = $cost($n * 4) / max($cost($n), 0.001);

    expect($ratio)->toBeLessThan(10);
})->with([
    'cells merged down a wide table' => [fn (int $n) => RawDocx::bytes('<w:tbl>' . str_repeat('<w:tr>' . str_repeat('<w:tc><w:tcPr><w:vMerge w:val="restart"/></w:tcPr><w:p/></w:tc>', $n) . '</w:tr>', 2) . '</w:tbl>'), 3000],
    'spaces in a table of contents instruction' => [fn (int $n) => RawDocx::bytes(RawDocx::p('<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText>TOC \o' . str_repeat(' ', $n) . 'x-</w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>' . RawDocx::r('a') . '<w:r><w:fldChar w:fldCharType="end"/></w:r>')), 20000],
    'open move ranges' => [function (int $n): string {
        $starts = $moves = '';
        for ($i = 0; $i < $n; $i++) {
            $starts .= '<w:moveFromRangeStart w:id="' . $i . '" w:name="m' . $i . '" w:author="A"/>';
            $moves .= '<w:moveFrom w:id="x' . $i . '" w:author="A">' . RawDocx::r('a', $i % 2 === 1 ? '<w:b/>' : '') . '</w:moveFrom>';
        }

        return RawDocx::bytes(RawDocx::p($starts . $moves));
    }, 5000, ['preserveTrackedChanges' => true]],
]);

it('counts merged rows down every column', function (): void {
    $cell = static fn (string $merge, int $span = 1): string => '<w:tc><w:tcPr>' . ($span > 1 ? '<w:gridSpan w:val="' . $span . '"/>' : '') . $merge . '</w:tcPr>' . RawDocx::p(RawDocx::r('c')) . '</w:tc>';
    $start = '<w:vMerge w:val="restart"/>';
    $more = '<w:vMerge/>';
    $row = static fn (string ...$cells): string => '<w:tr>' . implode('', $cells) . '</w:tr>';
    $doc = Agent::read(RawDocx::bytes('<w:tbl>'
        . $row($cell($start), $cell($start, 2), $cell(''))
        . $row($cell($more), $cell($more, 2), $cell($start))
        . $row($cell($more), $cell($start, 2), $cell($more))
        . $row($cell(''), $cell($more, 2), $cell($start)) . '</w:tbl>'));

    expect(array_map(static fn (array $r): array => array_map(static fn (array $c): int => $c['rowSpan'] ?? 1, $r['cells']), $doc['blocks'][0]['rows']))
        ->toBe([[3, 2, 1], [2], [2], [1, 1]]);
});

it('cleans a name as before, whatever its length', function (string $name, string $clean): void {
    expect(Revisions::cleanAuthor($name))->toBe($clean)->and(Comments::cleanName($name, Revisions::MAX_AUTHOR))->toBe($clean);
})->with([
    ['  Ann  Lee  ', 'Ann  Lee'],
    ['   ', ''],
    ['A' . str_repeat(' ', 100000) . 'B', 'A'],
    [str_repeat(' ', 100000) . 'B', 'B'],
]);
