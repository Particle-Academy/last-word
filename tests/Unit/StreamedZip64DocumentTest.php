<?php
declare(strict_types=1);
use LastWord\Agent;
use LastWord\Archive\SourceArchive;

function zip64ReadDocument(string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'zip64_read_');
    file_put_contents($path, $bytes);
    try { return Agent::read($path); } finally { unlink($path); }
}

$fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/streamed-zip64-document.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($fixture['cases'] as $case) {
    it('reads a document through the public API: '.$case['name'], function () use ($fixture, $case) {
        expect(zip64ReadDocument(base64_decode($case['base64'], true)))->toBe(zip64ReadDocument(base64_decode($fixture['ordinary'], true)));
    });
    it('converts ZIP64 without changing other local records: '.$case['name'], function () use ($fixture, $case) {
        $bytes = base64_decode($case['base64'], true);
        $converted = Agent::convertTemplate($bytes, options: ['source' => 'bytes']);
        expect(zip64ReadDocument($converted))->toBe(zip64ReadDocument(Agent::convertTemplate(base64_decode($fixture['ordinary'], true), options: ['source' => 'bytes'])))
            ->and(zip64ReadDocument(Agent::convertTemplate($converted, options: ['source' => 'bytes'])))->toBe(zip64ReadDocument(base64_decode($fixture['ordinary'], true)));
        $records = [];
        foreach (SourceArchive::open($converted)->entries() as $entry) $records[$entry['name']] = $entry;
        foreach (SourceArchive::open($bytes)->entries() as $entry) {
            if ($entry['name'] === '[Content_Types].xml') continue;
            $target = $records[$entry['name']];
            expect(substr($converted, $target['local'], $target['finish'] - $target['local']))->toBe(substr($bytes, $entry['local'], $entry['finish'] - $entry['local']));
        }
    });
}
