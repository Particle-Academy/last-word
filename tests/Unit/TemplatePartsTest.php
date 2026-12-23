<?php

declare(strict_types=1);

use LastWord\Agent;
use LastWord\Exceptions\OfficeTemplateRefused;
use LastWord\Exceptions\TemplateException;
use LastWord\Tests\Support\Package;
use LastWord\Tests\Support\RawDocx;

/*
 * A template's parts are copied into the document, so each one is checked as it
 * stands: strictly well-formed XML, its images found where its own folder says, and
 * a package whose declarations cannot be read refused.
 */

const TP_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

function tpStyles(string $inner = '<w:style w:type="paragraph" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'): string
{
    return RawDocx::part('styles', $inner);
}

/** A template whose header is `$header`, in the package at `$at`. */
function tpTemplate(string $header, array $parts = [], string $at = 'word/header1.xml'): string
{
    return RawDocx::bytes(
        RawDocx::p(RawDocx::r('sample')),
        $parts + ['word/styles.xml' => tpStyles(), $at => $header],
        ['rId7' => ['header', str_starts_with($at, 'word/') ? substr($at, 5) : '/' . $at]],
        '<w:headerReference w:type="default" r:id="rId7"/>',
    );
}

/** @return array<string, string> the parts of a document written on this template */
function tpWrite(string $template): array
{
    $doc = ['title' => 'T', 'blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]];

    return Package::parts(Agent::toBytes($doc, ['template' => $template, 'templateParts' => ['styles', 'headers']]));
}

function tpImage(string $rId): string
{
    return RawDocx::part('hdr', RawDocx::p('<w:r><w:drawing><wp:inline><a:graphic><a:graphicData><a:blip r:embed="' . $rId . '"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>'));
}

function tpImageRels(string $rId, string $target): string
{
    return RawDocx::rels('<Relationship Id="' . $rId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $target . '"/>');
}

it('refuses a carried part that is not strictly well-formed', function (string $template, string $what): void {
    expect(fn () => tpWrite($template))->toThrow(TemplateException::class, "The template's {$what} part is not well-formed XML.");
})->with([
    'a header element with an undeclared prefix' => [fn () => tpTemplate(RawDocx::part('hdr', '<q:p/>')), 'header'],
    'a header attribute with an undeclared prefix' => [fn () => tpTemplate(RawDocx::part('hdr', '<w:p q:id="1"/>')), 'header'],
    'a header with an attribute twice' => [fn () => tpTemplate(RawDocx::part('hdr', '<w:p xmlns:x="http://schemas.openxmlformats.org/wordprocessingml/2006/main" w:id="1" x:id="2"/>')), 'header'],
    'styles with an undeclared prefix' => [fn () => tpTemplate(RawDocx::part('hdr', ''), ['word/styles.xml' => tpStyles('<q:style/>')]), 'styles'],
    'styles that do not parse' => [fn () => tpTemplate(RawDocx::part('hdr', ''), ['word/styles.xml' => '<w:styles><w:style></w:styles>']), 'styles'],
    'a theme with an undeclared prefix' => [fn () => tpTemplate(RawDocx::part('hdr', ''), ['word/theme/theme1.xml' => '<a:theme/>']), 'theme'],
]);

it('still carries a header with a namespace that is only unusual', function (): void {
    foreach (['relative/name', 'not a URI %'] as $name) {
        $header = RawDocx::part('hdr', '<w:p xmlns:q="' . $name . '" q:id="1"/>');

        expect(tpWrite(tpTemplate($header))['word/header1.xml'])->toBe($header);
    }
});

it('carries a letterhead whose relationship ids are numbers', function (): void {
    $rels = RawDocx::rels('<Relationship Id="1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/i.png"/>'
        . '<Relationship Id="2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://example.com/" TargetMode="External"/>');
    $parts = tpWrite(tpTemplate(tpImage('1'), ['word/_rels/header1.xml.rels' => $rels, 'word/media/i.png' => base64_decode(TP_PNG)]));

    expect($parts['word/_rels/header1.xml.rels'])->toContain('Id="1"')->toContain('Id="2"')
        ->and($parts['word/media/template1.png'])->toBe(base64_decode(TP_PNG));
});

it('finds the images of a header at the root of the package', function (): void {
    $parts = tpWrite(tpTemplate(tpImage('rId1'), ['_rels/header1.xml.rels' => tpImageRels('rId1', 'media/i.png'), 'media/i.png' => base64_decode(TP_PNG)], 'header1.xml'));

    expect($parts['word/media/template1.png'])->toBe(base64_decode(TP_PNG));
});

it('knows a style by its id however the template writes it', function (): void {
    $styles = tpStyles("<w:style w:type='paragraph' w:styleId='Heading1'><w:name w:val='mine'/></w:style><!-- <w:style w:styleId=\"Heading2\"/> -->");
    $doc = ['title' => 'T', 'blocks' => [['type' => 'heading', 'level' => 1, 'runs' => [['text' => 'a']]], ['type' => 'heading', 'level' => 2, 'runs' => [['text' => 'b']]]]];
    $out = Package::parts(Agent::toBytes($doc, ['template' => tpTemplate(RawDocx::part('hdr', ''), ['word/styles.xml' => $styles])]))['word/styles.xml'];

    $dom = new DOMDocument();
    $dom->loadXML($out);
    $ids = [];
    foreach ($dom->getElementsByTagName('style') as $style) {
        $ids[] = $style->getAttribute('w:styleId');
    }
    expect(array_count_values($ids)['Heading1'])->toBe(1)->and($ids)->toContain('Heading2');
});

it('refuses a field that fetches however its instruction is split', function (string $field): void {
    expect(fn () => tpWrite(tpTemplate(RawDocx::part('hdr', RawDocx::p($field)))))->toThrow(TemplateException::class, 'pulls content in');
})->with(function (): array {
    $mark = static fn (string $type): string => '<w:r><w:fldChar w:fldCharType="' . $type . '"/></w:r>';
    $text = static fn (string $text): string => '<w:r><w:instrText>' . $text . '</w:instrText></w:r>';

    return [
        'whole' => [$mark('begin') . $text('INCLUDETEXT x') . $mark('separate') . $mark('end')],
        'over two runs' => [$mark('begin') . $text('INCLUDE') . $text('PICTURE x') . $mark('end')],
        'over a separate mark' => [$mark('begin') . $text(str_repeat('a ', 50) . 'INCLUDEPICT') . $mark('separate') . $text('URE x') . $mark('separate') . $mark('end')],
        'nested in itself' => [$mark('begin') . '<w:r><w:instrText>INCLUDE<w:instrText>TEXT x</w:instrText></w:instrText></w:r>' . $mark('end')],
        'never closed' => [$mark('begin') . $text('LINK x')],
        'hidden in a text element' => ['<w:r><w:t>' . $mark('begin') . $text('LINK x') . $mark('end') . '</w:t></w:r>'],
        'hidden in an instruction' => ['<w:r><w:instrText>' . $mark('begin') . $text('LINK x') . $mark('end') . '</w:instrText></w:r>'],
    ];
});

// ─── [Content_Types].xml that cannot be checked ──────────────────────────

/** Content types that declare a macro template, with `$filler` after them. */
function tpMacroTypes(string $filler): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.template.macroEnabledTemplate.main+xml"/>' . $filler . '</Types>';
}

it('refuses content types nested too deep to check', function (string $types): void {
    $bytes = RawDocx::bytes(RawDocx::p(RawDocx::r('x')), ['[Content_Types].xml' => $types]);
    $reason = null;
    try {
        Agent::read($bytes);
    } catch (OfficeTemplateRefused $e) {
        $reason = $e->reason;
    }

    expect($reason)->toBe('refused_declaration');
})->with([
    'past the limit' => [fn () => tpMacroTypes(str_repeat('<x>', 300) . str_repeat('</x>', 300))],
    'past the limit, in text elements' => [fn () => tpMacroTypes(str_repeat('<t>', 300) . str_repeat('</t>', 300))],
    'in UTF-16' => [fn () => mb_convert_encoding(str_replace('UTF-8', 'UTF-16', tpMacroTypes(str_repeat('<x>', 300) . str_repeat('</x>', 300))), 'UTF-16')],
    'never closed' => [fn () => tpMacroTypes(str_repeat('<x>', 300))],
]);

it('sees a macro declaration hidden inside a text element', function (): void {
    $types = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><t>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.template.macroEnabledTemplate.main+xml"/></t></Types>';

    expect(fn () => Agent::read(RawDocx::bytes(RawDocx::p(RawDocx::r('x')), ['[Content_Types].xml' => $types])))
        ->toThrow(OfficeTemplateRefused::class, 'macro_enabled');
});
