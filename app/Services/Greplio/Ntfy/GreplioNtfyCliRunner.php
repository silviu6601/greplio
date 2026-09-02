<?php

namespace App\Services\Greplio\Ntfy;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Step 20B — bounded process execution for supported ntfy CLI commands.
 *
 * The command line is assembled from a fixed binary and strict arguments so
 * no shell interpolation is possible. Credentials are passed through the
 * NTFY_PASSWORD environment variable only.
 */
class GreplioNtfyCliRunner implements NtfyCommandRunner
{
    public function run(array $arguments, ?string $password = null): NtfyCommandResult
    {
        $binary = (string) config('services.greplio.ntfy.binary', '/usr/local/bin/ntfy');
        $command = array_values(array_filter([
            $binary,
            ...$arguments,
        ], fn (mixed $value): bool => is_string($value) && $value !== ''));

        $env = array_merge($_ENV, [
            'NTFY_PASSWORD' => $password ?? '',
            'NTFY_CONFIG_FILE' => (string) config('services.greplio.ntfy.config_file', '/etc/ntfy/server.yml'),
        ]);

        $process = new Process($command);
        $process->setTimeout((float) config('services.greplio.ntfy.cli_timeout_seconds', 30));
        $process->setEnv($env);

        try {
            $process->run();
        } catch (\Throwable $exception) {
            Log::warning('greplio.ntfy.cli_failure', [
                'command' => 'ntfy '.implode(' ', array_slice($arguments, 0, 3)).' ...',
                'error' => 'process_start_failed',
            ]);

            return new NtfyCommandResult(false, 1, '', 'process_start_failed');
        }

        $output = trim((string) $process->getOutput());
        $error = trim((string) $process->getErrorOutput());

        if (! $process->isSuccessful()) {
            Log::warning('greplio.ntfy.cli_failure', [
                'command' => 'ntfy '.implode(' ', array_slice($arguments, 0, 3)).' ...',
                'exit_code' => $process->getExitCode(),
                'error' => str($error)->limit(200)->toString() ?: str($output)->limit(200)->toString(),
            ]);
        }

        return new NtfyCommandResult(
            success: $process->isSuccessful(),
            exitCode: (int) $process->getExitCode(),
            output: $output,
            error: $error,
        );
    }
}
