<?php

declare(strict_types=1);

namespace LastWord\Tests\Support;

use ZipArchive;

/** A .docx whose body and extra parts are given as raw XML: for reading what the writer never writes. */
final class RawDocx
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    /**
     * @param  array<string, string>  $parts  extra parts, by archive name (one may replace a default part)
     * @param  array<string, array{0: string, 1: string}>  $rels  the document's relationships: id => [type's last segment, target]
     */
    public static function bytes(string $body, array $parts = [], array $rels = [], string $sectPr = ''): string
    {
        $relsXml = '';
        foreach ($rels as $id => [$type, $target]) {
            $prefix = $type === 'commentsExtended' ? 'http://schemas.microsoft.com/office/2011/relationships/' : self::REL;
            $external = str_contains($target, '://') ? ' TargetMode="External"' : '';
            $relsXml .= '<Relationship Id="' . $id . '" Type="' . $prefix . $type . '" Target="' . $target . '"' . $external . '/>';
        }
        $entries = $parts + [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => self::rels('<Relationship Id="rId1" Type="' . self::REL . 'officeDocument" Target="word/document.xml"/>'),
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<w:document' . self::NAMESPACES . '><w:body>' . $body
                . '<w:sectPr>' . $sectPr . '<w:pgSz w:w="12240" w:h="15840"/></w:sectPr></w:body></w:document>',
            'word/_rels/document.xml.rels' => self::rels($relsXml),
        ];
        $path = \lwTemp('lw-raw', '.docx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        foreach ($entries as $name => $xml) {
            $zip->addFromString((string) $name, $xml);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** The namespaces the document part, and every part built with {@see part()}, declares. */
    public const NAMESPACES = ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"'
        . ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
        . ' xmlns:v="urn:schemas-microsoft-com:vml"';

    /** A part of its own: `<w:$root>` around `$inner`. */
    public static function part(string $root, string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><w:' . $root . self::NAMESPACES . '>' . $inner . '</w:' . $root . '>';
    }

    public static function rels(string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $inner . '</Relationships>';
    }

    /** `<w:p>` with these properties and content. */
    public static function p(string $inner, string $pPr = ''): string
    {
        return '<w:p>' . ($pPr !== '' ? '<w:pPr>' . $pPr . '</w:pPr>' : '') . $inner . '</w:p>';
    }

    public static function r(string $text, string $rPr = ''): string
    {
        return '<w:r>' . ($rPr !== '' ? '<w:rPr>' . $rPr . '</w:rPr>' : '') . '<w:t xml:space="preserve">' . $text . '</w:t></w:r>';
    }
}
