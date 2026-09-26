<?php

namespace App\Console\Commands;

use App\Services\Greplio\Ops\GreplioBackupService;
use Illuminate\Console\Command;

/**
 * Step 44 — operational backup health for the pilot runbook.
 */
class GreplioBackupHealthCommand extends Command
{
    protected $signature = 'greplio:backup-health {--json : Emit machine-readable JSON}';

    protected $description = 'Report backup freshness, retention, remote-destination state and the last restore verification';

    public function handle(GreplioBackupService $backups): int
    {
        $health = $backups->health();

        if ((bool) $this->option('json')) {
            $this->line(json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return self::SUCCESS;
        }

        $this->table(['Key', 'Value'], [
            ['directory', $health['directory']],
            ['backups', (string) $health['backup_count']],
            ['latest_at', (string) ($health['latest_at'] ?? 'never')],
            ['latest_size_mb', $health['latest_size_bytes'] !== null ? number_format(((int) $health['latest_size_bytes']) / 1048576, 1) : 'n/a'],
            ['age_hours', $health['age_hours'] !== null ? (string) $health['age_hours'] : 'n/a'],
            ['fresh', $health['fresh'] ? 'yes' : 'no'],
            ['retention', sprintf('%d daily / %d weekly / %d monthly', $health['retention']['keep_daily'], $health['retention']['keep_weekly'], $health['retention']['keep_monthly'])],
            ['remote_destination', $health['remote_destination_configured'] ? 'configured' : 'not_configured'],
            ['last_restore_test', $health['last_restore_test'] !== null
                ? (($health['last_restore_test']['ok'] ?? false) ? 'ok' : 'failed').' at '.($health['last_restore_test']['tested_at'] ?? 'n/a')
                : 'never'],
            ['next_schedule', $health['next_schedule']],
        ]);

        return $health['fresh'] ? self::SUCCESS : self::FAILURE;
    }
}
