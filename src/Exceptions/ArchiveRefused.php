<?php

declare(strict_types=1);

namespace LastWord\Exceptions;

use RuntimeException;

/**
 * Structured refusal without echoing archive names or document content.
 *
 * One that names the limit it is over (`maxAttributes`, `maxNamespaceLookups`) has it in `limit`, its value in `max`
 * and what the file needs in `actual`, so an app can tell what to raise. They are null for
 * every other refusal.
 */
final class ArchiveRefused extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $limit = null,
        public readonly ?int $max = null,
        public readonly ?int $actual = null,
        ?string $detail = null,
    ) {
        if ($detail === null && $limit !== null && $max !== null && $actual !== null) {
            $detail = $limit.' is '.number_format($max).'; this file needs at least '.number_format($actual);
        }
        parent::__construct('Source archive refused: '.$reason.($detail !== null ? ' ('.$detail.')' : ''));
    }

    /** One limit exceeded: `archive_limit`, naming it. */
    public static function overLimit(string $limit, int $max, int $actual): self
    {
        return new self('archive_limit', $limit, $max, $actual);
    }
}
