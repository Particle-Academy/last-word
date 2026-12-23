<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Tests\Support\Package;
use LastWord\Tests\Support\RawDocx;

/*
 * What a document shows more than once: a header on many sections, a footnote with
 * several marks, a chart or a picture in several places.
 */

const RP_C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

/** `$n` sections, section i with the header references `$refs(i)`. */
function rpSections(int $n, callable $refs): string
{
    $body = '';
    for ($i = 0; $i < $n; $i++) {
        $body .= RawDocx::p(RawDocx::r('x'), '<w:sectPr>' . $refs($i) . '<w:pgSz w:w="12240" w:h="15840"/><w:titlePg/></w:sectPr>');
    }

    return $body;
}

/** A PNG of about `$size` bytes whose data URL is `$seed`'s own. */
function rpPng(int $size, string $seed = 'a'): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==') . str_repeat($seed, $size);
}

function rpPicture(string $rId): string
{
    return '<w:r><w:drawing><wp:inline><wp:extent cx="95250" cy="95250"/><a:graphic><a:graphicData><a:blip r:embed="' . $rId . '"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}

function rpImageRels(string $target): string
{
    return RawDocx::rels('<Relationship Id="i" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $target . '"/>');
}

function rpChartDrawing(): string
{
    return RawDocx::p('<w:r><w:drawing><wp:inline><wp:extent cx="952500" cy="952500"/><a:graphic><a:graphicData uri="' . RP_C . '"><c:chart xmlns:c="' . RP_C . '" r:id="c"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>');
}

/** `$shown` drawings of one chart of `$points` points. */
function rpCharts(int $shown, int $points, string $kind = 'barChart'): string
{
    $cat = $val = '';
    for ($i = 0; $i < $points; $i++) {
        $cat .= '<c:pt idx="' . $i . '"><c:v>c' . $i . '</c:v></c:pt>';
        $val .= '<c:pt idx="' . $i . '"><c:v>' . $i . '</c:v></c:pt>';
    }
    $xml = '<?xml version="1.0"?><c:chartSpace xmlns:c="' . RP_C . '"><c:chart><c:plotArea><c:' . $kind . '><c:barDir val="col"/><c:ser><c:idx val="0"/>'
        . '<c:cat><c:strRef><c:strCache><c:ptCount val="' . $points . '"/>' . $cat . '</c:strCache></c:strRef></c:cat>'
        . '<c:val><c:numRef><c:numCache><c:ptCount val="' . $points . '"/>' . $val . '</c:numCache></c:numRef></c:val></c:ser></c:' . $kind . '></c:plotArea></c:chart></c:chartSpace>';

    return RawDocx::bytes(str_repeat(rpChartDrawing(), $shown), ['word/charts/chart1.xml' => $xml], ['c' => ['chart', 'charts/chart1.xml']]);
}

/** @return array<string, int> kind => how many, over the whole report */
function rpCounts(array $doc): array
{
    $counts = [];
    foreach ($doc['unrepresented'] ?? [] as $u) {
        $counts[$u['kind']] = ($counts[$u['kind']] ?? 0) + $u['count'];
    }

    return $counts;
}

// ─── Headers and footers ─────────────────────────────────────────────────

/** 100 sections that name one first-page header, which is mostly drawing. */
function rpLetterhead(string $extra = '', array $parts = []): string
{
    $drawing = '<w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wp:inline><wp:extent cx="952500" cy="952500"/><a:graphic><a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:spPr><a:custGeom><a:pathLst><a:path w="9" h="9">'
        . str_repeat('<a:lnTo><a:pt x="1" y="2"/></a:lnTo>', 12000) . '</a:path></a:pathLst></a:custGeom></wps:spPr></wps:wsp></a:graphicData></a:graphic></wp:inline></w:drawing></mc:Choice></mc:AlternateContent></w:r>';

    return RawDocx::bytes(
        rpSections(100, static fn (): string => '<w:headerReference w:type="first" r:id="h"/>'),
        ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('Main Street') . $drawing) . $extra)] + $parts,
        ['h' => ['header', 'header1.xml']],
    );
}

it('keeps a drawn letterhead on every section that names it', function (): void {
    $doc = Agent::read(rpLetterhead());

    expect(substr_count((string) json_encode($doc), 'Main Street'))->toBe(100)
        ->and(array_unique(array_column($doc['unrepresented'], 'kind')))->toBe(['image'])
        ->and(Agent::validate($doc))->toBe([]);
});

it('charges a repeated header what its copy in the model holds, and drops what is over the option', function (): void {
    $bytes = RawDocx::bytes(
        rpSections(10, static fn (int $i): string => '<w:headerReference w:type="default" r:id="h' . ($i % 2) . '"/>'),
        ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('Één'))), 'word/header2.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('two')))],
        ['h0' => ['header', 'header1.xml'], 'h1' => ['header', 'header2.xml']],
    );
    $doc = Agent::read($bytes);
    expect($doc)->not->toHaveKey('unrepresented');
    $weight = static fn (array $band): int => strlen(json_encode($band, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    // Section 1 names the first header, section 2 the second; the eight after them repeat.
    $bands = [];
    foreach ($doc['blocks'] as $block) {
        if (isset($block['page']['header'])) {
            $bands[] = $block['page']['header'];
        }
    }
    $first = $doc['page']['header'];
    $all = 4 * $weight($first) + 4 * $weight($bands[0]);

    // Counted: each section left with another header than its own. The last section of the
    // document inherits the tenth's, so it lacks that one too.
    expect(Agent::read($bytes, ['maxRepeatedBytes' => $all]))->toBe($doc)
        ->and(rpCounts(Agent::read($bytes, ['maxRepeatedBytes' => $all - 1])))->toBe(['layout-not-preserved' => 2])
        ->and(rpCounts(Agent::read($bytes, ['maxRepeatedBytes' => 1])))->toBe(['layout-not-preserved' => 4]);
});

it('does not charge the image data in a repeated header', function (): void {
    $bytes = rpLetterhead(RawDocx::p(rpPicture('i')), ['word/_rels/header1.xml.rels' => rpImageRels('media/i.png'), 'word/media/i.png' => rpPng(500000)]);
    $doc = Agent::read($bytes, ['maxRepeatedBytes' => 100000]);

    expect(substr_count((string) json_encode($doc), 'Main Street'))->toBe(100);
});

it('charges nothing for a header a section only inherits', function (): void {
    $bytes = RawDocx::bytes(
        rpSections(20, static fn (int $i): string => $i === 0 ? '<w:headerReference w:type="default" r:id="h"/>' : ''),
        ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('once')))],
        ['h' => ['header', 'header1.xml']],
    );

    expect(rpCounts(Agent::read($bytes, ['maxRepeatedBytes' => 1])))->toBe([]);
});

it('refuses a repeat limit that is no whole number above 0', function (mixed $limit): void {
    expect(fn () => Agent::read(RawDocx::bytes(''), ['maxRepeatedBytes' => $limit]))
        ->toThrow(InvalidArgumentException::class, 'The read option maxRepeatedBytes must be a whole number of bytes, 1 or more.');
})->with([0, -1, '100', 1.5, true, [[]]]);

// ─── Pictures ────────────────────────────────────────────────────────────

/** A header picture of 1 MB in `$n` sections: every second one, or as the first-page header of each. */
function rpLogo(int $n, string $type): string
{
    return RawDocx::bytes(
        rpSections($n, static fn (int $i): string => '<w:headerReference w:type="' . $type . '" r:id="h' . ($type === 'first' ? 0 : $i % 2) . '"/>'),
        ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(rpPicture('i'))), 'word/header2.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('two'))), 'word/_rels/header1.xml.rels' => rpImageRels('media/i.png'), 'word/media/i.png' => rpPng(1048576)],
        ['h0' => ['header', 'header1.xml'], 'h1' => ['header', 'header2.xml']],
    );
}

it('reads a logo on many sections as a document that validates', function (int $sections, string $type, int $shown): void {
    $doc = Agent::read(rpLogo($sections, $type));

    expect(Agent::validate($doc))->toBe([])
        ->and(substr_count((string) json_encode($doc), 'data:image'))->toBe($shown)
        ->and(rpCounts($doc))->toBe([]);
})->with(['every second header' => [66, 'default', 33], 'a first-page header' => [40, 'first', 40]]);

it('counts a picture several headers share once', function (): void {
    $parts = $rels = [];
    for ($i = 0; $i < 40; $i++) {
        $parts["word/header{$i}.xml"] = RawDocx::part('hdr', RawDocx::p(rpPicture('i')));
        $parts["word/_rels/header{$i}.xml.rels"] = rpImageRels('media/i.png');
        $rels["h{$i}"] = ['header', "header{$i}.xml"];
    }
    $doc = Agent::read(RawDocx::bytes(rpSections(40, static fn (int $i): string => '<w:headerReference w:type="first" r:id="h' . $i . '"/>'), $parts + ['word/media/i.png' => rpPng(1048576)], $rels));

    expect(substr_count((string) json_encode($doc), 'data:image'))->toBe(40)
        ->and(rpCounts($doc))->toBe([])
        ->and(Agent::validate($doc))->toBe([]);
});

/** The same JPEG bytes under two data URLs. */
function rpJpegs(int $size, string $seed): array
{
    $data = base64_encode(hex2bin('ffd8ffe0') . str_repeat($seed, $size));

    return array_map(static fn (string $type): array => ['type' => 'image', 'src' => "data:image/{$type};base64,{$data}", 'widthPx' => 9, 'heightPx' => 9], ['jpg', 'jpeg']);
}

it('knows a picture by its bytes, not by its data URL', function (): void {
    ini_set('memory_limit', '1G');
    $bands = ['header' => ['blocks' => rpJpegs(9 * 1048576, 'a')], 'footer' => ['blocks' => rpJpegs(9 * 1048576, 'b')]];
    expect(Agent::validate(['page' => $bands, 'blocks' => []]))->toBe([]);

    $parts = Package::parts(Agent::toBytes(['blocks' => rpJpegs(100, 'a')]));
    expect(array_filter(array_keys($parts), static fn (string $name): bool => str_starts_with($name, 'word/media/')))->toHaveCount(1);
    Package::assertConsistent($parts);
});

it('still counts different pictures together', function (): void {
    ini_set('memory_limit', '1G');
    $band = static fn (string $seed): array => ['blocks' => [['type' => 'image', 'src' => 'data:image/png;base64,' . base64_encode(rpPng(9 * 1048576, $seed))]]];
    $doc = static fn (string $fourth): array => ['page' => ['header' => $band('a'), 'footer' => $band('b'), 'firstHeader' => $band('c'), 'firstFooter' => $band($fourth)], 'blocks' => []];

    expect(Agent::validate($doc('a')))->toBe([])
        ->and(implode(' ', array_column(Agent::validate($doc('d')), 'message')))->toContain('header and footer images together are over');
});

it('stores each different picture once, whatever shows it', function (): void {
    $url = static fn (string $seed): string => 'data:image/png;base64,' . base64_encode(rpPng(100, $seed));
    $image = static fn (string $src): array => ['type' => 'image', 'src' => $src, 'widthPx' => 10, 'heightPx' => 10];
    $doc = ['page' => ['header' => ['blocks' => [$image($url('a'))]], 'footer' => ['blocks' => [$image('image:b')]]], 'blocks' => [$image($url('a')), $image($url('b')), $image('image:a'), $image($url('a'))]];
    $parts = Package::parts(Agent::toBytes($doc, ['images' => ['a' => rpPng(100, 'a'), 'b' => rpPng(100, 'b')]]));

    $media = array_filter($parts, static fn (string $name): bool => str_starts_with($name, 'word/media/'), ARRAY_FILTER_USE_KEY);
    expect(array_values($media))->toBe([rpPng(100, 'a'), rpPng(100, 'b')]);
    Package::assertConsistent($parts);

    $read = Agent::read(Agent::toBytes($doc, ['images' => ['a' => rpPng(100, 'a'), 'b' => rpPng(100, 'b')]]));
    expect(array_column($read['blocks'], 'src'))->toBe([$url('a'), $url('b'), $url('a'), $url('a')])
        ->and($read['page']['header']['blocks'][0]['src'])->toBe($url('a'))
        ->and($read['page']['footer']['blocks'][0]['src'])->toBe($url('b'));
});

it('writes a picture shown many times in the memory of one', function (string $src, array $options): void {
    $doc = ['blocks' => array_fill(0, 200, ['type' => 'image', 'src' => $src])];
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $bytes = Agent::toBytes($doc, $options);

    expect((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(20)
        ->and(strlen($bytes))->toBeLessThan(2 * 1048576);
})->with([
    'a data URL' => [fn () => 'data:image/png;base64,' . base64_encode(rpPng(1048576)), []],
    'a named image' => ['image:logo', fn () => ['images' => ['logo' => rpPng(1048576)]]],
]);

// ─── Charts ──────────────────────────────────────────────────────────────

it('reads a chart once, however often it is shown, whether or not it can be read', function (string $kind): void {
    $cost = static function (int $shown) use ($kind): float {
        $bytes = rpCharts($shown, 5000, $kind);
        $times = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            Agent::read($bytes);
            $times[] = (hrtime(true) - $start) / 1e9;
        }

        return min($times);
    };

    expect($cost(60) / $cost(1))->toBeLessThan(8);
})->with(['a chart' => ['barChart'], 'a chart of a type it does not read' => ['radarChart']]);

it('counts every showing of a chart it cannot read', function (): void {
    expect(rpCounts(Agent::read(rpCharts(7, 3, 'radarChart'))))->toBe(['chart' => 7]);
});

it('holds the data of a chart shown many times once in memory', function (): void {
    $bytes = rpCharts(100, 5000);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $doc = Agent::read($bytes);

    expect((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(30)->and($doc['blocks'])->toHaveCount(100);
});

it('drops and counts the showings of a chart that are over the option', function (): void {
    $bytes = rpCharts(10, 200);
    $chart = Agent::read($bytes)['blocks'][0];
    $weight = strlen(json_encode($chart, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $doc = Agent::read($bytes, ['maxRepeatedBytes' => 4 * $weight]);
    expect(array_count_values(array_column($doc['blocks'], 'type'))['chart'])->toBe(5)
        ->and(rpCounts($doc))->toBe(['chart' => 5])
        ->and(Agent::validate($doc))->toBe([])
        ->and(Agent::read($bytes, ['maxRepeatedBytes' => 9 * $weight])['blocks'])->toHaveCount(10);
});

it('counts a chart in a header or a footnote, where the model has none', function (): void {
    $chart = ['word/charts/chart1.xml' => '<?xml version="1.0"?><c:chartSpace xmlns:c="' . RP_C . '"/>'];
    $rel = RawDocx::rels('<Relationship Id="c" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="charts/chart1.xml"/>');
    $header = Agent::read(RawDocx::bytes(RawDocx::p(RawDocx::r('x')), ['word/header1.xml' => RawDocx::part('hdr', RawDocx::p(RawDocx::r('h')) . rpChartDrawing()), 'word/_rels/header1.xml.rels' => $rel] + $chart, ['h' => ['header', 'header1.xml']], '<w:headerReference w:type="default" r:id="h"/>'));
    $note = Agent::read(RawDocx::bytes(RawDocx::p(RawDocx::r('x') . '<w:r><w:footnoteReference w:id="2"/></w:r>'), ['word/footnotes.xml' => RawDocx::part('footnotes', '<w:footnote w:id="2">' . RawDocx::p(RawDocx::r('n')) . rpChartDrawing() . '</w:footnote>'), 'word/_rels/footnotes.xml.rels' => $rel] + $chart, ['f' => ['footnotes', 'footnotes.xml']]));

    expect(rpCounts($header))->toBe(['chart' => 1])->and(rpCounts($note))->toBe(['chart' => 1]);
});

// ─── Footnotes ───────────────────────────────────────────────────────────

function rpNotes(string $body, string $notes, array $options = []): array
{
    return Agent::read(RawDocx::bytes($body, ['word/footnotes.xml' => RawDocx::part('footnotes', $notes)], ['f' => ['footnotes', 'footnotes.xml']]), $options);
}

it('gives the tracked changes of a footnote to its first mark only', function (): void {
    $mark = '<w:r><w:footnoteReference w:id="2"/></w:r>';
    $note = '<w:footnote w:id="2">' . RawDocx::p(RawDocx::r('kept') . '<w:ins w:id="1" w:author="A">' . RawDocx::r(' new') . '</w:ins><w:del w:id="2" w:author="A"><w:r><w:delText> old</w:delText></w:r></w:del>') . '</w:footnote>';
    $doc = rpNotes(RawDocx::p(RawDocx::r('x') . $mark . RawDocx::r('y') . $mark . RawDocx::r('z') . $mark), $note, ['preserveTrackedChanges' => true]);

    $notes = array_values(array_filter(array_column($doc['blocks'][0]['runs'], 'footnote')));
    $text = static fn (array $n): string => implode('', array_column($n['blocks'][0]['runs'], 'text'));
    expect(array_map($text, $notes))->toBe(['kept new old', 'kept new', 'kept new'])
        ->and(substr_count((string) json_encode($notes[0]), '"revision"'))->toBe(2)
        ->and((string) json_encode([$notes[1], $notes[2]]))->not->toContain('revision')
        ->and(rpCounts($doc))->toBe(['tracked-change' => 4])
        ->and(Agent::validate($doc))->toBe([]);

    $written = Package::parts(Agent::toBytes($doc))['word/footnotes.xml'];
    expect([substr_count($written, '<w:ins '), substr_count($written, '<w:del ')])->toBe([1, 1]);
});

it('gives them once to a footnote that a text box in another footnote refers to as well', function (): void {
    $mark = static fn (int $id): string => '<w:r><w:footnoteReference w:id="' . $id . '"/></w:r>';
    $box = '<w:r><w:drawing><wp:inline><wp:extent cx="952500" cy="952500"/><a:graphic><a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:spPr/><wps:txbx><w:txbxContent>'
        . RawDocx::p(RawDocx::r('box') . $mark(3)) . '</w:txbxContent></wps:txbx></wps:wsp></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    $notes = '<w:footnote w:id="2">' . RawDocx::p(RawDocx::r('two') . $box) . '</w:footnote><w:footnote w:id="3">' . RawDocx::p('<w:ins w:id="1" w:author="A">' . RawDocx::r('three') . '</w:ins>') . '</w:footnote>';

    foreach ([$mark(3) . $mark(2), $mark(2) . $mark(3)] as $marks) {
        $doc = rpNotes(RawDocx::p(RawDocx::r('x') . $marks), $notes, ['preserveTrackedChanges' => true]);

        expect(substr_count((string) json_encode($doc), '"three"'))->toBe(2)
            ->and(substr_count((string) json_encode($doc), '"revision"'))->toBe(1)
            ->and(Agent::validate($doc))->toBe([]);
    }
});

it('drops and counts the repeats of a footnote that are over the option', function (): void {
    $mark = '<w:r><w:footnoteReference w:id="2"/></w:r>';
    $doc = rpNotes(RawDocx::p(RawDocx::r('x') . str_repeat($mark, 5)), '<w:footnote w:id="2">' . RawDocx::p(RawDocx::r('note')) . '</w:footnote>', ['maxRepeatedBytes' => 2 * strlen('{"blocks":[{"type":"paragraph","runs":[{"text":"note"}]}]}')]);

    expect(substr_count((string) json_encode($doc), '"note"'))->toBe(3)
        ->and(rpCounts($doc))->toBe(['structure-not-recovered' => 2])
        ->and(Agent::validate($doc))->toBe([]);
});

it('writes a header that shows a picture many times in the memory of one', function (): void {
    $image = ['type' => 'image', 'src' => 'data:image/png;base64,' . base64_encode(rpPng(1048576)), 'widthPx' => 9, 'heightPx' => 9];
    $doc = ['page' => ['header' => ['blocks' => array_fill(0, 100, $image)]], 'blocks' => []];
    for ($i = 0; $i < 20; $i++) {
        $doc['blocks'][] = ['type' => 'pageBreak', 'page' => ['margins' => ['top' => 100 + $i]]];
        $doc['blocks'][] = ['type' => 'paragraph', 'runs' => [['text' => 'x']]];
    }
    expect(Agent::validate($doc))->toBe([]);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    Agent::toBytes($doc);

    expect((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(20);
});

it('finds a section number in header text of any shape', function (string $text): void {
    $doc = ['page' => ['header' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $text]]]]]], 'blocks' => [
        ['type' => 'paragraph', 'runs' => [['text' => 'one']]],
        ['type' => 'pageBreak', 'page' => ['orientation' => 'landscape']],
        ['type' => 'pageBreak', 'page' => ['orientation' => 'landscape']],
    ]];
    $headers = array_filter(array_keys(Package::parts(Agent::toBytes($doc))), static fn (string $name): bool => preg_match('~^word/header[0-9]+[.]xml$~', $name) === 1);

    expect($headers)->toHaveCount(3);
})->with(['Section {section}', 'data: {section}']);

it('writes a link target once in each part, however many runs link to it', function (): void {
    $link = 'https://example.com/' . str_repeat('a', 50000);
    $runs = [];
    for ($i = 0; $i < 200; $i++) {
        $runs[] = ['text' => 'a', 'bold' => $i % 2 === 0, 'link' => $link];
        if ($i % 50 === 0) {
            $runs[] = ['text' => '', 'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'n', 'link' => $link]]]]]];
        }
    }
    $runs[] = ['text' => 'other', 'link' => 'https://example.org/'];
    $doc = ['page' => ['header' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x', 'link' => $link], ['text' => 'y', 'bold' => true, 'link' => $link]]]]]], 'blocks' => [['type' => 'paragraph', 'runs' => $runs]]];
    expect(Agent::validate($doc))->toBe([]);
    $bytes = Agent::toBytes($doc);
    $parts = Package::parts($bytes);
    Package::assertConsistent($parts);

    $seen = 0;
    foreach ($parts as $name => $xml) {
        if (str_ends_with($name, '.rels') && str_contains($xml, $link)) {
            $seen++;
            expect(substr_count($xml, $link))->toBe(1);
        }
    }
    expect($seen)->toBe(3)
        ->and(substr_count($parts['word/_rels/document.xml.rels'], 'relationships/hyperlink"'))->toBe(2);

    $read = Agent::read($bytes);
    $links = array_count_values(array_filter(array_column($read['blocks'][0]['runs'], 'link')));
    expect($links['https://example.org/'])->toBe(1)
        ->and(array_keys($links))->toBe([$link, 'https://example.org/'])
        ->and(array_unique(array_column($read['page']['header']['blocks'][0]['runs'], 'link')))->toBe([$link]);
});
