<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('maintenance:monitor-tmp-space')]
#[Description('Log a warning when the configured temporary directory is low on free space')]
class MaintenanceMonitorTmpSpace extends Command
{
    public function handle(): int
    {
        $tmpDir = rtrim((string) config('maintenance.tmp_dir', sys_get_temp_dir()), DIRECTORY_SEPARATOR);
        $freeBytes = @disk_free_space($tmpDir);
        $thresholdMb = max(1, (int) config('maintenance.tmp_min_free_mb', 512));
        $thresholdBytes = $thresholdMb * 1024 * 1024;

        if ($freeBytes === false) {
            Log::warning('Temporary directory is not readable.', ['directory' => $tmpDir]);
            $this->warn("Temporary directory is not readable: {$tmpDir}");

            return self::FAILURE;
        }

        if ($freeBytes < $thresholdBytes) {
            Log::warning('Low temporary directory space.', [
                'directory' => $tmpDir,
                'free_bytes' => $freeBytes,
                'threshold_bytes' => $thresholdBytes,
            ]);
            $this->warn("Low temporary directory space in {$tmpDir}: ".round($freeBytes / 1048576, 1).' MiB free.');

            return self::SUCCESS;
        }

        $this->info("Temporary directory space is healthy: {$tmpDir} has ".round($freeBytes / 1048576, 1).' MiB free.');

        return self::SUCCESS;
    }
}
