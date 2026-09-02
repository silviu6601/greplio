<?php

namespace App\Services\Greplio\Ntfy;

interface NtfyCommandRunner
{
    /**
     * Run a supported ntfy server command with strict argument array (never a
     * shell string) and an optional one-time password supplied through the
     * process environment.
     *
     * @param  array<int, string>  $arguments
     */
    public function run(array $arguments, ?string $password = null): NtfyCommandResult;
}
