<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Reader\OdtReader;
use LastWord\Exceptions\ArchiveRefused;

function wordReaderBudgetFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/reader-budget.json'), true, 512, JSON_THROW_ON_ERROR);
}

function wordReaderBudgetTexts(array $doc): array
{
    $texts = [];
    $walk = static function (array $node) use (&$walk, &$texts): void {
        if (isset($node['text'])) $texts[] = $node['text'];
        foreach ($node as $value) if (is_array($value)) $walk($value);
    };
    $walk($doc);

    return $texts;
}

foreach (wordReaderBudgetFixture()['cases'] as $case) {
    it('applies the repeated-byte option to ODT ' . $case['name'], function () use ($case): void {
        $bytes = (string) base64_decode($case['data'], true);
        expect(wordReaderBudgetTexts(Agent::read($bytes, ['source' => 'bytes'])))->toBe($case['ordinary']);
        expect(fn () => Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => 1]))->toThrow(ArchiveRefused::class);
    });
}

class WordBudgetElement extends DOMElement
{
    public static int $reads = 0;

    public function getAttribute(string $qualifiedName): string
    {
        self::$reads++;

        return parent::getAttribute($qualifiedName);
    }
}

function wordReaderBudgetStyles(bool $cycle = false): array
{
    $zip = new ZipArchive();
    $path = tempnam(sys_get_temp_dir(), 'word-budget-');
    file_put_contents($path, (string) base64_decode(wordReaderBudgetFixture()['styles'], true));
    try {
        $zip->open($path);
        $xml = (string) $zip->getFromName('content.xml');
    } finally {
        $zip->close();
        unlink($path);
    }
    $dom = new DOMDocument();
    $dom->registerNodeClass(DOMElement::class, WordBudgetElement::class);
    $dom->loadXML($xml);
    $styles = [];
    foreach ($dom->getElementsByTagNameNS('*', 'style') as $element) $styles[$element->getAttribute('style:name')] = $element;
    if ($cycle) $styles['S0']->setAttribute('style:parent-style-name', 'S5');

    return $styles;
}

it('resolves ODT style properties once per read rather than per use', function (): void {
    $reader = new OdtReader();
    (new ReflectionProperty($reader, 'automaticStyles'))->setValue($reader, wordReaderBudgetStyles());
    $flags = new ReflectionMethod($reader, 'flags');
    WordBudgetElement::$reads = 0;
    for ($again = 0; $again < 12; $again++) {
        for ($i = 0; $i < 6; $i++) expect($flags->invoke($reader, 'S' . $i)['bold'])->toBeTrue();
    }
    expect(WordBudgetElement::$reads)->toBeLessThanOrEqual(120);
});

it('keeps nearest style properties when ODT parent links cycle', function (): void {
    $reader = new OdtReader();
    (new ReflectionProperty($reader, 'automaticStyles'))->setValue($reader, wordReaderBudgetStyles(true));
    $flags = new ReflectionMethod($reader, 'flags');
    expect($flags->invoke($reader, 'S0'))->toBe(['bold' => true, 'italic' => true]);
    expect($flags->invoke($reader, 'S5'))->toBe(['bold' => true]);
});

it('resolves a list style once rather than once per list', function (): void {
    $styles = wordReaderBudgetStyles();
    $list = $styles['S0']->ownerDocument->getElementsByTagNameNS('*', 'list-style')->item(0);
    $reader = new OdtReader();
    (new ReflectionProperty($reader, 'listStyles'))->setValue($reader, ['L' => $list]);
    $ordered = new ReflectionMethod($reader, 'listIsOrdered');
    WordBudgetElement::$reads = 0;
    for ($i = 0; $i < 12; $i++) expect($ordered->invoke($reader, 'L'))->toBeFalse();
    expect(WordBudgetElement::$reads)->toBeLessThanOrEqual(8);
});

it('resolves a paragraph break property once per style', function (): void {
    $reader = new OdtReader();
    (new ReflectionProperty($reader, 'automaticStyles'))->setValue($reader, wordReaderBudgetStyles());
    $breaks = new ReflectionMethod($reader, 'breaks');
    WordBudgetElement::$reads = 0;
    for ($i = 0; $i < 12; $i++) {
        expect($breaks->invoke($reader, 'S0', 'fo:break-before'))->toBeTrue();
        expect($breaks->invoke($reader, 'S0', 'fo:break-after'))->toBeFalse();
    }
    expect(WordBudgetElement::$reads)->toBeLessThanOrEqual(4);
});

foreach (['copy' => [4, 'ABCDABCD'], 'overlap' => [2, 'ABCDCD'], 'unicode' => [2, 'éé']] as $name => [$budget, $text]) {
    it('honours the repeat budget for legacy ' . $name, function () use ($name, $budget, $text): void {
        $bytes = (string) base64_decode(wordReaderBudgetFixture()['legacy'][$name], true);
        expect(wordReaderBudgetTexts(Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => $budget])))->toBe([$text]);
        try {
            Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => $budget - 1]);
            test()->fail('Expected the configured repeat-byte refusal.');
        } catch (ArchiveRefused $error) {
            expect($error->limit)->toBe('maxRepeatedBytes');
        }
    });
}

it('keeps first stored legacy bytes and records free', function (): void {
    foreach (['stored' => 'ABCD', 'stored-models' => 'A'] as $name => $text) {
        $bytes = (string) base64_decode(wordReaderBudgetFixture()['legacy'][$name], true);
        expect(wordReaderBudgetTexts(Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => 1])))->toBe([$text]);
    }
});

it('counts legacy copied records as well as their text', function (): void {
    $bytes = (string) base64_decode(wordReaderBudgetFixture()['legacy']['models'], true);
    expect(wordReaderBudgetTexts(Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => 100])))->toBe(['A', 'A']);
    expect(fn () => Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => 10]))->toThrow(ArchiveRefused::class);
});

foreach (wordReaderBudgetFixture()['pies'] as $case) {
    it('accounts chart text within the shared budget: ' . $case['name'], function () use ($case): void {
        $bytes = (string) base64_decode($case['data'], true);
        $ordinary = Agent::read($bytes, ['source' => 'bytes']);
        expect($ordinary['blocks'])->toHaveCount(2);
        expect($ordinary['blocks'][0]['option']['series'][0]['data'][0]['name'])->toBe('Label');
        $budget = $case['name'] === 'global' ? 9 : 4;
        $limited = Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => $budget]);
        expect($limited['blocks'])->toHaveCount($case['name'] === 'shared' ? 0 : 1);
    });
}

it('uses one exact ODT copy budget across stored cells and reads', function (): void {
    $fixture = wordReaderBudgetFixture();
    $bytes = (string) base64_decode($fixture['cases'][0]['data'], true);
    $budget = $fixture['cellBytes'] * 2;
    $reader = new OdtReader([], $budget);
    expect(wordReaderBudgetTexts($reader->read($bytes)))->toBe($fixture['cases'][0]['ordinary']);
    expect(wordReaderBudgetTexts($reader->read($bytes)))->toBe($fixture['cases'][0]['ordinary']);
    expect(fn () => Agent::read($bytes, ['source' => 'bytes', 'maxRepeatedBytes' => $budget - 1]))->toThrow(ArchiveRefused::class);
    $mixed = (string) base64_decode($fixture['mixed'], true);
    expect(fn () => Agent::read($mixed, ['source' => 'bytes', 'maxRepeatedBytes' => $fixture['cellBytes']]))->toThrow(ArchiveRefused::class);
    $spaces = (string) base64_decode($fixture['cases'][2]['data'], true);
    expect(wordReaderBudgetTexts(Agent::read($spaces, ['source' => 'bytes', 'maxRepeatedBytes' => 12])))->toBe($fixture['cases'][2]['ordinary']);
    expect(fn () => Agent::read($spaces, ['source' => 'bytes', 'maxRepeatedBytes' => 11]))->toThrow(ArchiveRefused::class);
});

it('resets ODT metadata and keeps stored content free', function (): void {
    $fixture = wordReaderBudgetFixture();
    $reader = new OdtReader([], 1);
    expect(wordReaderBudgetTexts($reader->read((string) base64_decode($fixture['styles'], true))))->toBe(['Text']);
    $flags = new ReflectionMethod($reader, 'flags');
    $breaks = new ReflectionMethod($reader, 'breaks');
    $ordered = new ReflectionMethod($reader, 'listIsOrdered');
    expect($flags->invoke($reader, 'S5'))->toBe(['bold' => true]);
    expect($breaks->invoke($reader, 'S0', 'fo:break-before'))->toBeTrue();
    expect($ordered->invoke($reader, 'L'))->toBeFalse();
    $reader->read((string) base64_decode($fixture['stylesChanged'], true));
    expect($flags->invoke($reader, 'S5'))->toBe([]);
    expect($breaks->invoke($reader, 'S0', 'fo:break-before'))->toBeFalse();
    expect($ordered->invoke($reader, 'L'))->toBeTrue();
    $reader->read((string) base64_decode($fixture['stylesOrder'], true));
    expect(array_keys($flags->invoke($reader, 'S5')))->toBe(['italic', 'bold']);
});

it('measures copied model sizes without serializing an entire container', function (): void {
    $process = new Symfony\Component\Process\Process([PHP_BINARY, __DIR__ . '/../Support/ReaderWeightProbe.php']);
    $process->mustRun();
    $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($result['equal'])->toBeTrue();
    expect($result['largestContainer'])->toBeLessThanOrEqual(32);
});
