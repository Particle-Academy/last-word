<?php
declare(strict_types=1);

use LastWord\Archive\SourceArchive;
use LastWord\Exceptions\ArchiveRefused;

$zip64Cases = json_decode(file_get_contents(__DIR__.'/../fixtures/streamed-zip64.json'), true, flags: JSON_THROW_ON_ERROR)['cases'];
foreach ($zip64Cases as $case) {
    it('reads streamed ZIP64: '.$case['name'], function () use ($case) {
        $bytes = base64_decode($case['base64'], true);
        if (isset($case['reason'])) {
            $failure = null;
            try { SourceArchive::open($bytes, $case['limits'] ?? []); } catch (ArchiveRefused $error) { $failure = $error; }
            expect($failure)->toBeInstanceOf(ArchiveRefused::class)->and($failure->reason)->toBe($case['reason']);
            if (isset($case['limit'])) {
                expect([$failure->limit, $failure->max, $failure->actual])->toBe([$case['limit'], $case['max'], $case['actual']]);
            }
        } else {
            $source = SourceArchive::open($bytes, $case['limits'] ?? []);
            expect($source->toBytes())->toBe($bytes)->and($source->names())->toBe(array_keys($case['parts']));
            foreach ($case['parts'] as $name => $value) expect($source->read($name))->toBe($value);
            foreach ($source->entries() as $entry) expect($entry['finish'])->toBeGreaterThan($entry['local']);
        }
    });
}
