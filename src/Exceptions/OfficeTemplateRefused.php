<?php

declare(strict_types=1);

namespace LastWord\Exceptions;

use RuntimeException;

/**
 * An Office or LibreOffice template package refused, with a constant `reason`:
 *
 * - `macro_enabled`   a .dotm (or a template carrying a VBA project). Never read
 *                     and never converted: the macros are not ours to carry.
 * - `family_mismatch` it declares a template of another family, or its parts
 *                     are not the family it declares.
 * - `already_template` / `already_document`  conversion asked for what it is.
 * - `not_convertible` there is no single declaration that can be rewritten.
 * - `odf_mimetype`    an ODF package whose `mimetype` is not first and stored.
 * - `bad_target`      the conversion target is not `document` or `template`.
 * - `refused_declaration`  its `[Content_Types].xml` declares a DOCTYPE or nests too
 *                     deep to read, so what it declares cannot be checked.
 *
 * Branch on `reason`; the message is for people.
 */
final class OfficeTemplateRefused extends RuntimeException
{
    private const MESSAGES = [
        'macro_enabled' => 'Macro-enabled templates (.dotm) are refused: re-save it as a .dotx in Word.',
        'family_mismatch' => 'This package declares a template of a different kind than its contents.',
        'already_template' => 'This package is already a template.',
        'already_document' => 'This package is already a document.',
        'not_convertible' => 'This package has no single content-type declaration that can be rewritten.',
        'odf_mimetype' => 'An OpenDocument package must store its mimetype entry first and uncompressed.',
        'bad_target' => 'The conversion target must be "document" or "template".',
        'refused_declaration' => "This package's content types declare a DOCTYPE, or cannot be read, so what it declares cannot be checked.",
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Template refused ('.$reason.'): '.(self::MESSAGES[$reason] ?? $reason));
    }
}
