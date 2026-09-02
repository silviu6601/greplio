<?php

namespace App\Services\Greplio\Ntfy;

/**
 * Step 20B — bounded result of a supported ntfy CLI command.
 *
 * Output may contain non-secret administration text only. Callers must never
 * log raw output or include tokens/passwords in exception messages.
 */
class NtfyCommandResult
{
    public function __construct(
        public readonly bool $success,
        public readonly int $exitCode,
        public readonly string $output = '',
        public readonly string $error = '',
    ) {}
}
