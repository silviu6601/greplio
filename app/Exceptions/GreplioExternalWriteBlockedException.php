<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Step 24A — raised before any real external write/send while the canonical
 * pilot write gate is closed. The message never pretends the action ran and
 * never exposes provider credentials or raw payloads.
 */
class GreplioExternalWriteBlockedException extends RuntimeException
{
    public const MESSAGE = 'External writes are locked by the Greplio pilot write gate. No action was sent.';

    public function __construct(string $workflow = 'external write', ?string $reason = null)
    {
        $suffix = filled($reason) ? ' ('.$workflow.': '.$reason.')' : ' ('.$workflow.')';

        parent::__construct(self::MESSAGE.$suffix);
    }
}
