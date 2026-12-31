<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Archive\PartXml;
use LastWord\Archive\TagLimit;
use LastWord\Exceptions\ArchiveRefused;
use LastWord\Exceptions\TemplateException;

/*
 * How many attributes one XML element of a file may have, and how much work its namespaces
 * may be. The cases are in
 * tests/fixtures/attribute-limit-cases.json, one file for the PHP, Node and Python
 * engines of Last Word and Dark Slide.
 */

function alFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/attribute-limit-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function alPart(array $case, int $count): string
{
    $attributes = implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $case['attribute']), range(1, $count)));
    $xml = $case['before'] . str_repeat($case['open'] . $attributes . $case['close'], $case['elements']) . $case['after'];

    return match ($case['encoding']) {
        'utf-8' => $xml,
        'latin-1' => mb_convert_encoding($xml, 'ISO-8859-1', 'UTF-8'),
        'utf-16le' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'),
        'utf-16be' => "\xFE\xFF" . mb_convert_encoding($xml, 'UTF-16BE', 'UTF-8'),
    };
}

/** The file with `$count` attributes on the first element of one part, its own included. */
function alWiden(string $bytes, string $part, int $count): string
{
    $xml = alEntry($bytes, $part);
    expect(preg_match('/<[A-Za-z][^>]*?(?=\/?>)/', $xml, $tag, PREG_OFFSET_CAPTURE))->toBe(1, $part);
    $more = '';
    for ($i = substr_count($tag[0][0], '='); $i < $count; $i++) {
        $more .= " more{$i}=\"1\"";
    }

    return alReplace($bytes, $part, substr_replace($xml, $more, $tag[0][1] + strlen($tag[0][0]), 0));
}

function alEntry(string $bytes, string $part, ?string $xml = null): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'attributes-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $found = (string) $zip->getFromName($part);
    if ($xml !== null) {
        $zip->addFromString($part, $xml);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $xml === null ? $found : $bytes;
}

/** The file with other bytes for one part. */
function alReplace(string $bytes, string $part, string $xml): string
{
    return alEntry($bytes, $part, $xml);
}

/** @return array{?string, ?string, ?int, ?int} reason, limit, max, actual */
function alAnswer(callable $do): array
{
    try {
        $do();
    } catch (ArchiveRefused $e) {
        return [$e->reason, $e->limit, $e->max, $e->actual];
    }

    return [null, null, null, null];
}

const AL_OVER = ['archive_limit', 'maxAttributes', 256, 257];

it('counts the attributes of one element as they are written', function (array $case): void {
    $answers = ['ok' => [null, null, null, null], 'limit' => AL_OVER, 'encoding' => ['archive_unsupported', null, null, null]];

    expect(alAnswer(static fn () => TagLimit::check(alPart($case, 256), 256, PHP_INT_MAX)))->toBe($answers[$case['at256']])
        ->and(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 256, PHP_INT_MAX)))->toBe($answers[$case['at257']]);
    if ($case['at257'] === 'limit') {
        expect(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 257, PHP_INT_MAX)))->toBe($answers['ok']);
    }
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['cases']), 1, 0));

it('says which limit, its value and what the file needs', function (): void {
    expect(static fn () => TagLimit::check('<a' . str_repeat(' a="1"', 1500) . '/>', 1000, PHP_INT_MAX))
        ->toThrow(ArchiveRefused::class, 'Source archive refused: archive_limit (maxAttributes is 1,000; this file needs at least 1,500)');
});

it('checks a long part in the time its length takes', function (string $part): void {
    $start = hrtime(true);
    alAnswer(static fn () => TagLimit::check($part, 256, PHP_INT_MAX));
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([
    'attributes' => [fn () => '<a' . str_repeat(' a="1"', 1000000) . '/>'],
    'tags in a comment' => [fn () => '<r><!--' . str_repeat('<a' . str_repeat(' a="1"', 300) . '/>', 3000) . '--></r>'],
    'tags in CDATA sections' => [fn () => '<r>' . str_repeat('<![CDATA[<a' . str_repeat(' a="1"', 300) . '/>]]>', 3000) . '</r>'],
    'blanks' => [fn () => '<a' . str_repeat(' ', 5000000) . '/>'],
    'a name' => [fn () => '<a ' . str_repeat('a', 5000000) . '/>'],
    'an open quote' => [fn () => '<a' . str_repeat(' a="1"', 200) . ' a="' . str_repeat(' ', 5000000)],
    'signs' => [fn () => str_repeat('<', 5000000)],
    'elements that declare' => [fn () => '<r>' . str_repeat('<a xmlns="u"><b xmlns:p="u"/></a>', 150000) . '</r>'],
    'elements in elements that declare' => [fn () => '<r xmlns="u">' . str_repeat(str_repeat('<a xmlns:p="u">', 200) . str_repeat('</a>', 200), 1500) . '</r>'],
    'elements that never end' => [fn () => str_repeat('<a xmlns="u">', 400000)],
    'a declaration in a very long element' => [fn () => '<r>' . str_repeat('<a xmlns="u">' . str_repeat('<b>x = y</b>', 90000) . '</a>', 4) . '</r>'],
    'comments that never end' => [fn () => '<r xmlns="u">' . str_repeat('<b/><!-- x', 400000)],
    'declarations without names' => [fn () => '<r>' . str_repeat(' xmlns="u"', 200000) . str_repeat('<', 400000)],
    'UTF-16' => [fn () => "\xFF\xFE<\0a\0" . str_repeat(" \0a\0=\0\"\0\x22\x6F\"\0", 400000) . "/\0>\0"],
]);

function alFile(string $kind): string
{
    static $docx = null;

    return $kind === 'odt'
        ? (string) file_get_contents(__DIR__ . '/../fixtures/formats/report.odt')
        : $docx ??= Agent::toBytes(alFixture()['document']);
}

function alParts(string ...$kinds): array
{
    $out = [];
    foreach ($kinds as $kind) {
        foreach (alFixture()['parts'][$kind] as $part) {
            $out["{$kind} {$part}"] = [$kind, $part];
        }
    }

    return $out;
}

it('holds every part it reads to the limit, and reads past it when told', function (string $kind, string $part): void {
    $past = alWiden(alFile($kind), $part, 257);

    expect(Agent::read(alWiden(alFile($kind), $part, 256)))->toBe(Agent::read(alFile($kind)))
        ->and(alAnswer(static fn () => Agent::read($past)))->toBe(AL_OVER)
        ->and(alAnswer(static fn () => Agent::fromBytes($past)))->toBe(AL_OVER)
        ->and(Agent::read($past, ['maxAttributes' => 257]))->toBe(Agent::read(alFile($kind)));
})->with(fn () => alParts('docx', 'odt'));

it('refuses a wide element in the time its length takes', function (string $part): void {
    $bytes = alWiden(alFile('docx'), $part, 200000);
    $start = hrtime(true);

    expect(alAnswer(static fn () => Agent::read($bytes))[1])->toBe('maxAttributes')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with(['word/document.xml', 'word/_rels/document.xml.rels']);

it('holds a template to the limit, and takes it past it when told', function (string $kind, string $part): void {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]];
    $options = ['templateParts' => ['styles', 'headers', 'footers', 'page']];
    $past = ['template' => alWiden(alFile('docx'), $part, 257)] + $options;

    expect(static fn () => Agent::toBytes($doc, $past))->toThrow(
        TemplateException::class,
        'The template is over the limit maxAttributes: it is 256, and this file needs at least 257.',
    )->and(Agent::toBytes($doc, ['template' => alWiden(alFile('docx'), $part, 256)] + $options))->toBeString()
        ->and(Agent::toBytes($doc, ['maxAttributes' => 257] + $past))->toBeString()
        ->and(Agent::layout($doc, ['maxAttributes' => 257] + $past)['pages'])->toBe(1);
})->with(fn () => alParts('docxTemplate'));

it('holds a conversion to the limit, and converts past it when told', function (string $kind, string $part): void {
    $past = alWiden(alFile($kind), $part, 257);

    expect(alAnswer(static fn () => Agent::convertTemplate($past)))->toBe(AL_OVER)
        ->and(alAnswer(static fn () => Agent::convertTemplate(alWiden(alFile($kind), $part, 256))))->toBe([null, null, null, null])
        ->and(alAnswer(static fn () => Agent::convertTemplate($past, null, ['maxAttributes' => 257])))->toBe([null, null, null, null]);
})->with([['docx', '[Content_Types].xml'], ['odt', 'content.xml'], ['odt', 'META-INF/manifest.xml']]);

it('refuses a limit that is not a whole number from 1', function (mixed $value): void {
    $message = 'The option maxAttributes must be a whole number, 1 or more.';
    $options = ['maxAttributes' => $value];

    expect(static fn () => Agent::read(alFile('docx'), $options))->toThrow(InvalidArgumentException::class, $message)
        ->and(static fn () => Agent::convertTemplate(alFile('docx'), null, $options))->toThrow(InvalidArgumentException::class, $message)
        ->and(static fn () => Agent::toBytes(['blocks' => []], ['template' => alFile('docx')] + $options))->toThrow(InvalidArgumentException::class, $message);
})->with([0, -1, 1.5, '300', true]);

/** @param array<string, int> $limits */
function alRead(string $bytes, array $limits = []): array
{
    return Agent::read($bytes, $limits);
}

/** @param list<array{string, int}> $pieces */
function alPieces(array $pieces, string $encoding = 'utf-8'): string
{
    $xml = '';
    foreach ($pieces as [$text, $times]) {
        $xml .= str_contains($text, '#')
            ? implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $text), range(1, $times)))
            : str_repeat($text, $times);
    }

    return $encoding === 'utf-8' ? $xml : "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
}

it('adds up the namespace declarations in scope', function (array $case): void {
    $part = alPieces($case['pieces'], $case['encoding']);
    $lookups = $case['lookups'];

    expect(TagLimit::check($part, 256, $lookups))->toBe($lookups)
        ->and(TagLimit::check($part, 256, $lookups + 5, 5))->toBe($lookups + 5)
        ->and(alAnswer(static fn () => TagLimit::check($part, 256, $lookups - 1)))->toBe(['archive_limit', 'maxNamespaceLookups', $lookups - 1, $lookups]);
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['namespaces']), 1, 0));

it('adds them up the same when a pattern may do little work', function (): void {
    $before = ini_set('pcre.backtrack_limit', '3000');
    try {
        foreach (alFixture()['namespaces'] as $case) {
            expect(TagLimit::check(alPieces($case['pieces'], $case['encoding']), 256, PHP_INT_MAX))->toBe($case['lookups'], $case['name']);
        }
    } finally {
        ini_set('pcre.backtrack_limit', (string) $before);
    }
});

it('refuses a part that would keep the parser busy, in the time its length takes', function (string $kind, string $part): void {
    $bytes = alReplace(alFile($kind), $part, alPieces(alFixture()['hostile']['pieces']));
    $start = hrtime(true);

    expect(array_slice(alAnswer(static fn () => alRead($bytes)), 0, 3))->toBe(['archive_limit', 'maxNamespaceLookups', 250_000_000])
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([['docx', 'word/document.xml'], ['docx', 'word/_rels/document.xml.rels'], ['odt', 'content.xml']]);

it('counts all the parts of a file together, and reads one past the limit when told', function (string $kind): void {
    $bytes = alFile($kind);
    $all = alFixture()['lookups'][$kind];

    expect(alRead($bytes, ['maxNamespaceLookups' => $all]))->toBe(alRead($bytes))
        ->and(alAnswer(static fn () => alRead($bytes, ['maxNamespaceLookups' => $all - 1])))->toBe(['archive_limit', 'maxNamespaceLookups', $all - 1, $all]);
})->with(['odt']);

it('holds a template and a conversion to it too', function (): void {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]];
    $file = alReplace(alFile('docx'), 'word/styles.xml', alPieces(alFixture()['hostile']['pieces']));
    $types = alReplace(alFile('docx'), '[Content_Types].xml', alPieces(alFixture()['hostile']['pieces']));

    expect(static fn () => Agent::toBytes($doc, ['template' => $file]))->toThrow(TemplateException::class, 'The template is over the limit maxNamespaceLookups: it is 250000000, and this file needs at least ')
        ->and(alAnswer(static fn () => Agent::convertTemplate($types))[1])->toBe('maxNamespaceLookups')
        ->and(static fn () => Agent::toBytes($doc, ['template' => alFile('docx'), 'maxNamespaceLookups' => 1]))->toThrow(TemplateException::class)
        ->and(alAnswer(static fn () => Agent::convertTemplate(alFile('docx'), null, ['maxNamespaceLookups' => 1]))[1])->toBe('maxNamespaceLookups')
        ->and(alAnswer(static fn () => Agent::convertTemplate(alFile('docx'), null, ['maxNamespaceLookups' => 1000])))->toBe([null, null, null, null]);
});

it('refuses such a limit that is not a whole number from 1', function (mixed $value): void {
    expect(static fn () => Agent::read(alFile('docx'), ['maxNamespaceLookups' => $value]))
        ->toThrow(InvalidArgumentException::class, 'The option maxNamespaceLookups must be a whole number, 1 or more.');
})->with([0, 1.5, '300', true]);

/** Seconds this takes, the best of two. */
function alSeconds(callable $do): float
{
    $times = [];
    for ($i = 0; $i < 2; $i++) {
        $start = hrtime(true);
        $do();
        $times[] = (hrtime(true) - $start) / 1e9;
    }

    return min($times);
}

it('parses the relationships of the document once', function (): void {
    $part = alPieces([['<r', 1], [' xmlns:n#="u"', 200], ['>', 1], ['<n1:a/>', 500_000], ['</r>', 1]]);
    $bytes = alReplace(alFile('docx'), 'word/_rels/document.xml.rels', $part);

    // This timing control deliberately exceeds the default structure budget.
    expect(alSeconds(static fn () => alRead($bytes, ['maxStructureElements' => 600_000])))->toBeLessThan(3 * alSeconds(static fn () => PartXml::textDom($part)));
});
