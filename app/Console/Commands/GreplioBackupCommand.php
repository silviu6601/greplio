<?php

namespace App\Console\Commands;

use App\Services\Greplio\Ops\GreplioBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Step 44 — nightly paid-pilot backup.
 *
 * Creates the database dump plus the customer-visible files, applies the
 * 7 daily / 4 weekly / 3 monthly retention policy, and (with --verify) restores
 * the dump into an isolated temporary database to prove it is usable.
 */
class GreplioBackupCommand extends Command
{
    protected $signature = 'greplio:backup
        {--verify : Restore the new dump into a temporary database and sanity-check it}
        {--no-files : Skip the application/customer file archive}
        {--full-files : Include the regenerable storage/app/greplio cache in the file archive}
        {--verify-only : Re-verify the newest existing dump without creating a new backup}
        {--replicate-only : Copy the newest local backup to the configured off-host destination}
        {--prune-only : Apply retention to existing backups without creating a new one}';

    protected $description = 'Create a Greplio pilot backup (database + customer files), verify it and apply retention';

    public function handle(GreplioBackupService $backups): int
    {
        if ((bool) $this->option('replicate-only')) {
            $remote = $backups->replicate();
            $this->line(sprintf(
                'OFFSITE_BACKUP status=%s destination=%s files=%d bytes=%d checksum_match=%s detail=%s',
                $remote['status'],
                $remote['destination'] ?? 'none',
                $remote['files'],
                $remote['bytes'],
                $remote['checksum_match'] === null ? 'n/a' : ($remote['checksum_match'] ? 'yes' : 'no'),
                $remote['detail'],
            ));

            return $remote['status'] === 'ready' ? self::SUCCESS : self::FAILURE;
        }

        if ((bool) $this->option('verify-only')) {
            $health = $backups->health();
            $latest = $health['latest_at'] !== null ? $backups->newestDumpPath() : null;

            if ($latest === null) {
                $this->error('No existing backup dump to verify.');

                return self::FAILURE;
            }

            $report = $backups->restoreVerify($latest);
            $backups->rememberRestoreReport($report);

            $this->line(sprintf(
                'RESTORE_TEST ok=%s dump=%s tables=%d tenants=%d reviews=%d message=%s',
                $report['ok'] ? 'yes' : 'no',
                basename($latest),
                $report['tables'],
                $report['tenants'],
                $report['reviews'],
                $report['message'],
            ));

            return $report['ok'] ? self::SUCCESS : self::FAILURE;
        }

        if ((bool) $this->option('prune-only')) {
            $result = $backups->pruneRetention();
            $this->line(sprintf('BACKUP_RETENTION kept=%d deleted=%d', $result['kept'], $result['deleted']));

            return self::SUCCESS;
        }

        $created = (bool) $this->option('no-files')
            ? $backups->create(includeRegenerable: false, skipFiles: true)
            : $backups->create(includeRegenerable: (bool) $this->option('full-files'));

        $this->line(sprintf(
            'BACKUP_CREATED database=%s files=%s bytes=%d sha256=%s at=%s',
            basename($created['database']),
            $created['files'] !== null ? basename($created['files']) : 'none',
            $created['bytes'],
            substr($created['sha256'], 0, 16),
            $created['created_at'],
        ));

        if ((bool) $this->option('verify')) {
            $report = $backups->restoreVerify($created['database']);
            $backups->rememberRestoreReport($report);

            $this->line(sprintf(
                'RESTORE_TEST ok=%s tables=%d tenants=%d reviews=%d message=%s',
                $report['ok'] ? 'yes' : 'no',
                $report['tables'],
                $report['tenants'],
                $report['reviews'],
                $report['message'],
            ));

            if (! $report['ok']) {
                return self::FAILURE;
            }
        }

        $retention = $backups->pruneRetention();
        $health = $backups->health();
        $remote = $backups->replicate();

        $this->line(sprintf(
            'BACKUP_RETENTION kept=%d deleted=%d total=%d fresh=%s age_hours=%s',
            $retention['kept'],
            $retention['deleted'],
            $health['backup_count'],
            $health['fresh'] ? 'yes' : 'no',
            $health['age_hours'] !== null ? (string) $health['age_hours'] : 'n/a',
        ));

        if (! $health['remote_destination_configured']) {
            $this->warn('BACKUP_REMOTE_DESTINATION=not_configured (backups are on-host only; set services.greplio.backup.remote_path to enable off-host copies)');
        } else {
            $this->line(sprintf(
                'OFFSITE_BACKUP status=%s destination=%s bytes=%d checksum_match=%s',
                $remote['status'],
                $remote['destination'] ?? 'none',
                $remote['bytes'],
                $remote['checksum_match'] === null ? 'n/a' : ($remote['checksum_match'] ? 'yes' : 'no'),
            ));
        }

        $this->line('BACKUP_NEXT_SCHEDULE='.Carbon::now()->copy()->addDay()->setTime(1, 30)->toIso8601String());

        return self::SUCCESS;
    }
}
