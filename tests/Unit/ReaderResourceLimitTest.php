<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Archive\SourceArchive;
use LastWord\Exceptions\ArchiveRefused;

function resource_limit_zip(array $parts): string
{
    $path = lwTemp('resource-', '.zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($parts as $name => $data) {
        $zip->addFromString($name, $data);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }
    $zip->close();

    return (string) file_get_contents($path);
}

function resource_limit_answer(callable $read): array
{
    try {
        $read();
    } catch (ArchiveRefused $error) {
        return [$error->reason, $error->limit, $error->max, $error->actual];
    }

    return [null, null, null, null];
}

it('holds public reads to an app configured structure budget', function (): void {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Example']]]]];
    $bytes = Agent::toBytes($doc);
    expect(resource_limit_answer(static fn () => Agent::read($bytes, ['maxStructureElements' => 1])))
        ->toBe(['archive_limit', 'maxStructureElements', 1, 2]);
    expect(Agent::read($bytes, ['maxStructureElements' => 10000]))->toBe(Agent::read($bytes));
});

it('counts structure across parts once and resets for each archive', function (): void {
    $bytes = resource_limit_zip(['first.xml' => '<a/>', 'second.xml' => '<b><c/><d/></b>']);
    $archive = SourceArchive::open($bytes, ['maxStructureElements' => 3]);
    expect($archive->read('first.xml'))->toBe('<a/>')->and($archive->read('first.xml'))->toBe('<a/>');
    expect(resource_limit_answer(static fn () => $archive->read('second.xml')))
        ->toBe(['archive_limit', 'maxStructureElements', 3, 4]);
    expect(SourceArchive::open($bytes, ['maxStructureElements' => 3])->read('second.xml'))->toBe('<b><c/><d/></b>');
});

it('holds styles to their separate app configured budget', function (): void {
    $bytes = resource_limit_zip(['word/styles.xml' => '<styles><style/><style/></styles>']);
    expect(resource_limit_answer(static fn () => SourceArchive::open($bytes, ['maxStyles' => 2])->read('word/styles.xml')))
        ->toBe(['archive_limit', 'maxStyles', 2, 3]);
    expect(SourceArchive::open($bytes, ['maxStyles' => 3, 'maxStructureElements' => 1])->read('word/styles.xml'))
        ->toBe('<styles><style/><style/></styles>');
});

it('does not charge a cached part twice at the exact budget', function (): void {
    $archive = SourceArchive::open(resource_limit_zip(['part.xml' => '<a/>']), ['maxStructureElements' => 1]);
    expect($archive->read('part.xml'))->toBe('<a/>')->and($archive->read('part.xml'))->toBe('<a/>');
});

it('keeps a refused part refused when the same archive is retried', function (): void {
    $archive = SourceArchive::open(resource_limit_zip(['part.xml' => '<a><b/></a>']), ['maxStructureElements' => 1]);
    expect(resource_limit_answer(static fn () => $archive->read('part.xml'))[1])->toBe('maxStructureElements');
    expect(resource_limit_answer(static fn () => $archive->read('part.xml'))[1])->toBe('maxStructureElements');
});

it('bounds attributes across otherwise small elements', function (): void {
    $bytes = resource_limit_zip(['part.xml' => '<r a="x"><p b="y" c="z"/></r>']);
    expect(resource_limit_answer(static fn () => SourceArchive::open($bytes, ['maxTotalAttributes' => 2])->read('part.xml')))
        ->toBe(['archive_limit', 'maxTotalAttributes', 2, 3]);
    expect(SourceArchive::open($bytes, ['maxTotalAttributes' => 3])->read('part.xml'))->toBe('<r a="x"><p b="y" c="z"/></r>');
});

it('does not count markup that is certain to be text', function (): void {
    $xml = '<?xml version="1.0"?><r><!-- <fake/> --><![CDATA[<fake/>]]><?note <fake/>?></r>';
    expect(SourceArchive::open(resource_limit_zip(['part.xml' => $xml]), ['maxStructureElements' => 1])->read('part.xml'))->toBe($xml);
});

it('counts UTF 16 tags without treating non ASCII low bytes as markup', function (string $encoding, string $bom): void {
    $xml = $bom.mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><r><p>ļ</p><p>🦊</p></r>', $encoding, 'UTF-8');
    $bytes = resource_limit_zip(['part.xml' => $xml]);
    expect(resource_limit_answer(static fn () => SourceArchive::open($bytes, ['maxStructureElements' => 2])->read('part.xml')))
        ->toBe(['archive_limit', 'maxStructureElements', 2, 3]);
    expect(SourceArchive::open($bytes, ['maxStructureElements' => 3])->read('part.xml'))->toBe($xml);
})->with([['UTF-16LE', "\xFF\xFE"], ['UTF-16BE', "\xFE\xFF"]]);

it('refuses excess structure even after malformed quoting', function (): void {
    $xml = '<r broken="before <p/><p/><p/><p/></r>';
    expect(resource_limit_answer(static fn () => SourceArchive::open(resource_limit_zip(['part.xml' => $xml]), ['maxStructureElements' => 3])->read('part.xml')))
        ->toBe(['archive_limit', 'maxStructureElements', 3, 4]);
});

it('keeps counting after a conservative depth overflow in a long text section', function (): void {
    $xml = '<r><![CDATA['.str_repeat('<fake>', 260).str_repeat(' ', 10000001).str_repeat('</fake>', 260).']]>'
        .str_repeat('<p/>', 301).'</r>';
    expect(resource_limit_answer(static fn () => SourceArchive::open(resource_limit_zip(['part.xml' => $xml]), ['maxStructureElements' => 300])->read('part.xml')))
        ->toBe(['archive_limit', 'maxStructureElements', 300, 301]);
});

it('validates every new public budget before reading', function (string $name, mixed $value): void {
    expect(static fn () => Agent::read(Agent::toBytes(['blocks' => []]), [$name => $value]))
        ->toThrow(InvalidArgumentException::class, "The option {$name} must be a whole number, 1 or more.");
})->with([
    ['maxStructureElements', 0], ['maxStructureElements', true], ['maxStyles', -1],
    ['maxStyles', '5000'], ['maxTotalAttributes', 1.5],
]);

it('enforces the measured default structure budget', function (): void {
    $bytes = resource_limit_zip(['part.xml' => '<r>'.str_repeat('<q/>', 2000000).'</r>']);
    expect(resource_limit_answer(static fn () => SourceArchive::open($bytes)->read('part.xml')))
        ->toBe(['archive_limit', 'maxStructureElements', 2000000, 2000001]);
});

it('enforces the measured default style budget', function (): void {
    $bytes = resource_limit_zip(['word/styles.xml' => '<styles>'.str_repeat('<style/>', 100000).'</styles>']);
    expect(resource_limit_answer(static fn () => SourceArchive::open($bytes)->read('word/styles.xml')))
        ->toBe(['archive_limit', 'maxStyles', 100000, 100001]);
});

it('enforces the aggregate attribute default without exceeding any per element limit', function (): void {
    $attrs = '';
    for ($i = 0; $i < 250; $i++) {
        $attrs .= ' a'.$i.'="1"';
    }
    $xml = '<r one="1">'.str_repeat('<p'.$attrs.'/>', 10000).'</r>';
    expect(resource_limit_answer(static fn () => SourceArchive::open(resource_limit_zip(['part.xml' => $xml]))->read('part.xml')))
        ->toBe(['archive_limit', 'maxTotalAttributes', 2500000, 2500001]);
});

it('counts the shared resource regression table', function (array $case): void {
    $archive = SourceArchive::open(resource_limit_zip($case['parts']), $case['limits']);
    $answer = resource_limit_answer(static function () use ($archive, $case): void {
        foreach (array_keys($case['parts']) as $part) {
            $archive->read($part);
        }
    });
    expect($answer)->toBe($case['expected']);
})->with(function (): array {
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/reader-resource-cases.json'), true, 512, JSON_THROW_ON_ERROR);

    return array_column(array_map(static fn (array $case): array => [$case['name'], [$case]], $cases), 1, 0);
});

it('honours a public model element budget without changing a trusted read', function (): void {
    $bytes = Agent::toBytes(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Example']]]]]);
    expect(resource_limit_answer(static fn () => Agent::read($bytes, ['maxModelElements' => 1])))
        ->toBe(['archive_limit', 'maxModelElements', 1, 2]);
    expect(Agent::read($bytes, ['maxModelElements' => 10000]))->toBe(Agent::read($bytes));
});

it('validates the public model element budget', function (): void {
    expect(static fn () => Agent::read(Agent::toBytes(['blocks' => []]), ['maxModelElements' => false]))
        ->toThrow(InvalidArgumentException::class, 'The option maxModelElements must be a whole number, 1 or more.');
});

it('enforces the measured default model element budget', function (): void {
    $xml = '<root>'.str_repeat('<p/>', 400001).'</root>';
    expect(resource_limit_answer(static fn () => SourceArchive::open(resource_limit_zip(['part.xml' => $xml]))->read('part.xml')))
        ->toBe(['archive_limit', 'maxModelElements', 400000, 400001]);
});

it('forwards the public style and aggregate attribute budgets', function (string $name): void {
    $bytes = Agent::toBytes(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Example']]]]]);
    expect(resource_limit_answer(static fn () => Agent::read($bytes, [$name => 1])))
        ->toBe(['archive_limit', $name, 1, 2]);
})->with(['maxStyles', 'maxTotalAttributes']);
