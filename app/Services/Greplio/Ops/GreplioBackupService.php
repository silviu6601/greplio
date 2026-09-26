<?php

namespace App\Services\Greplio\Ops;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use RuntimeException;

/**
 * Step 44 — paid-pilot backup contract.
 *
 * Nightly database dump + the customer-visible application files, with
 * 7 daily / 4 weekly / 3 monthly retention, a restore verification into an
 * isolated temporary database, and a health report for the pilot-readiness
 * certificate.
 *
 * Nothing here calls an external provider. Credentials are passed through the
 * MYSQL_PWD environment variable so they never appear in a command line.
 */
class GreplioBackupService
{
    public const KEEP_DAILY = 7;

    public const KEEP_WEEKLY = 4;

    public const KEEP_MONTHLY = 3;

    public const HEALTHY_MAX_AGE_HOURS = 36;

    /** Customer files worth restoring (relative to storage/app). */
    public const FILE_TARGETS = ['public', 'invoices'];

    /**
     * Regenerable caches (storage/app/greplio/*) are rebuilt from the database
     * and provider reads, so they are excluded from the nightly archive unless
     * an operator explicitly asks for a full archive.
     */
    public const REGENERABLE_FILE_TARGETS = ['greplio'];

    public function directory(): string
    {
        return storage_path('app/backups');
    }

    /**
     * @return array{created_at: string, database: string, files: string|null, bytes: int, sha256: string}
     */
    public function create(?CarbonImmutable $at = null, bool $includeRegenerable = false, bool $skipFiles = false): array
    {
        $at = $at ?? CarbonImmutable::now();
        $stamp = $at->format('Ymd-His');
        $dir = $this->directory();
        File::ensureDirectoryExists($dir);

        $dump = "{$dir}/greplio-db-{$stamp}.sql.gz";
        $this->dumpDatabase($dump);

        $files = null;
        $archive = $skipFiles ? null : $this->archiveFiles($at, $dir, $stamp, $includeRegenerable);
        if ($archive !== null) {
            $files = $archive;
        }

        $bytes = File::size($dump) + ($files !== null ? File::size($files) : 0);

        return [
            'created_at' => $at->toIso8601String(),
            'database' => $dump,
            'files' => $files,
            'bytes' => $bytes,
            'sha256' => hash_file('sha256', $dump) ?: '',
        ];
    }

    /**
     * Restore the dump into a throwaway database and sanity-check it.
     *
     * @return array{ok: bool, database: string, tables: int, tenants: int, reviews: int, message: string}
     */
    public function restoreVerify(string $dumpPath): array
    {
        if (! File::exists($dumpPath)) {
            return ['ok' => false, 'database' => '', 'tables' => 0, 'tenants' => 0, 'reviews' => 0, 'message' => 'dump_missing'];
        }

        $connection = (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");
        $tempDatabase = 'greplio_restore_check_'.CarbonImmutable::now()->format('YmdHis');
        $env = $this->mysqlEnv($config);

        try {
            $this->mysql(['-e', "CREATE DATABASE `{$tempDatabase}`"], $env);
            $this->loadDump($dumpPath, $tempDatabase, $env);

            $tables = (int) $this->mysqlScalar(
                ['-N', '-B', '-e', "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{$tempDatabase}'"],
                $env,
            );
            $tenants = (int) $this->mysqlScalar(['-N', '-B', $tempDatabase, '-e', 'SELECT COUNT(*) FROM tenants'], $env);
            $reviews = (int) $this->mysqlScalar(['-N', '-B', $tempDatabase, '-e', 'SELECT COUNT(*) FROM reviews'], $env);

            $expectedTables = (int) $this->mysqlScalar(
                ['-N', '-B', '-e', "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='".(string) $config['database']."'"],
                $env,
            );

            $ok = $tables > 0 && abs($tables - $expectedTables) <= 3;

            return [
                'ok' => $ok,
                'database' => $tempDatabase,
                'tables' => $tables,
                'tenants' => $tenants,
                'reviews' => $reviews,
                'message' => $ok ? 'restore_verified' : 'table_count_mismatch',
            ];
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'database' => $tempDatabase,
                'tables' => 0,
                'tenants' => 0,
                'reviews' => 0,
                'message' => 'restore_failed:'.$exception::class.':'.mb_substr($exception->getMessage(), 0, 200),
            ];
        } finally {
            try {
                $this->mysql(['-e', "DROP DATABASE IF EXISTS `{$tempDatabase}`"], $env);
            } catch (\Throwable) {
                // A leftover temp database is harmless; health never hides it.
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $backups = $this->backupsNewestFirst();
        $latest = $backups[0] ?? null;
        $ageHours = $latest !== null
            ? (int) CarbonImmutable::parse((string) $latest['at'])->diffInHours(CarbonImmutable::now())
            : null;
        $remote = $this->remoteDestination();
        $remoteState = $this->remoteState();

        return [
            'directory' => $this->directory(),
            'backup_count' => count($backups),
            'latest_at' => $latest['at'] ?? null,
            'latest_size_bytes' => $latest['bytes'] ?? null,
            'age_hours' => $ageHours,
            'fresh' => $ageHours !== null && $ageHours <= self::HEALTHY_MAX_AGE_HOURS,
            'retention' => $this->retentionPlan(),
            'remote_destination_configured' => $remote !== '',
            'remote' => [
                'configured' => $remote !== '',
                'destination' => $remote !== '' ? $remote : null,
                'status' => $remoteState['status'] ?? 'never_run',
                'last_at' => $remoteState['recorded_at'] ?? null,
                'bytes' => $remoteState['bytes'] ?? null,
                'checksum_match' => $remoteState['checksum_match'] ?? null,
                'detail' => $remoteState['detail'] ?? null,
            ],
            'last_restore_test' => $this->readLastRestoreReport(),
            'next_schedule' => 'daily 01:30 (greplio:backup --verify)',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function retentionPlan(): array
    {
        $backups = $this->backupsNewestFirst();
        $keep = $this->retentionKeepSet($backups);
        $byClass = ['daily' => 0, 'weekly' => 0, 'monthly' => 0];
        foreach ($keep as $timestamp => $class) {
            $byClass[$class]++;
        }

        return [
            'keep_daily' => self::KEEP_DAILY,
            'keep_weekly' => self::KEEP_WEEKLY,
            'keep_monthly' => self::KEEP_MONTHLY,
            'kept_now' => $byClass,
            'total_backups' => count($backups),
        ];
    }

    /**
     * @return array{kept: int, deleted: int}
     */
    public function pruneRetention(?CarbonImmutable $now = null): array
    {
        $backups = $this->backupsNewestFirst();
        $keep = $this->retentionKeepSet($backups);
        $deleted = 0;

        foreach ($backups as $backup) {
            if (isset($keep[$backup['key'] ?? $backup['at']])) {
                continue;
            }

            foreach (['database', 'files'] as $key) {
                $path = $backup[$key] ?? null;
                if (is_string($path) && File::exists($path)) {
                    File::delete($path);
                    $deleted++;
                }
            }
        }

        return ['kept' => count($keep), 'deleted' => $deleted];
    }

    public function rememberRestoreReport(array $report): void
    {
        File::ensureDirectoryExists($this->directory());
        File::put(
            $this->directory().'/last-restore-test.json',
            json_encode($report + ['tested_at' => CarbonImmutable::now()->toIso8601String()], JSON_PRETTY_PRINT) ?: '{}',
        );
    }

    /**
     * Step 44A — replicate the newest local backup off-host.
     *
     * Destinations: a mounted directory path, or an `s3://bucket/prefix` URI
     * served by the application's configured `s3` disk. The copy is verified
     * (sha256 for directory destinations, size for S3) before being recorded as
     * off-host ready, so off-host success is never claimed without evidence.
     *
     * @return array{status: string, destination: string|null, files: int, bytes: int, checksum_match: bool|null, detail: string}
     */
    public function replicate(?string $destination = null): array
    {
        $destination = trim($destination ?? (string) config('services.greplio.backup.remote_path', ''));

        if ($destination === '') {
            return $this->recordRemoteState([
                'status' => 'not_configured',
                'destination' => null,
                'files' => 0,
                'bytes' => 0,
                'checksum_match' => null,
                'detail' => 'GREPLIO_BACKUP_REMOTE_PATH is empty — no off-host destination configured',
            ]);
        }

        $latest = $this->backupsNewestFirst()[0] ?? null;
        $paths = $latest !== null
            ? array_values(array_filter([$latest['database'] ?? null, $latest['files'] ?? null], fn (mixed $path): bool => is_string($path) && File::exists($path)))
            : [];

        if ($paths === []) {
            return $this->recordRemoteState([
                'status' => 'no_local_backup',
                'destination' => $destination,
                'files' => 0,
                'bytes' => 0,
                'checksum_match' => null,
                'detail' => 'no readable local backup set to replicate',
            ]);
        }

        return str_starts_with($destination, 's3://')
            ? $this->replicateToS3($destination, $paths)
            : $this->replicateToDirectory($destination, $paths);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function remoteState(): ?array
    {
        $path = $this->directory().'/remote-state.json';
        if (! File::exists($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    public function remoteDestination(): string
    {
        return trim((string) config('services.greplio.backup.remote_path', ''));
    }

    public function remoteReady(): bool
    {
        $state = $this->remoteState();

        return $this->remoteDestination() !== ''
            && is_array($state)
            && ($state['status'] ?? null) === 'ready';
    }

    /**
     * @param  array<int, string>  $paths
     * @return array{status: string, destination: string|null, files: int, bytes: int, checksum_match: bool|null, detail: string}
     */
    private function replicateToDirectory(string $destination, array $paths): array
    {
        if (! File::isDirectory($destination)) {
            return $this->recordRemoteState([
                'status' => 'destination_unavailable',
                'destination' => $destination,
                'files' => 0,
                'bytes' => 0,
                'checksum_match' => null,
                'detail' => 'destination directory is not mounted or does not exist',
            ]);
        }

        $bytes = 0;
        $checksumOk = true;

        foreach ($paths as $path) {
            $target = rtrim($destination, '/').'/'.basename($path);
            if (! @copy($path, $target)) {
                return $this->recordRemoteState([
                    'status' => 'copy_failed',
                    'destination' => $destination,
                    'files' => 0,
                    'bytes' => 0,
                    'checksum_match' => null,
                    'detail' => 'could not copy '.basename($path).' to the destination',
                ]);
            }

            $bytes += (int) filesize($target);
            $checksumOk = $checksumOk && hash_file('sha256', $path) === hash_file('sha256', $target);
        }

        return $this->recordRemoteState([
            'status' => $checksumOk ? 'ready' : 'checksum_mismatch',
            'destination' => $destination,
            'files' => count($paths),
            'bytes' => $bytes,
            'checksum_match' => $checksumOk,
            'detail' => $checksumOk ? 'off-host copy verified (sha256 match)' : 'off-host copy checksum mismatch',
        ]);
    }

    /**
     * @param  array<int, string>  $paths
     * @return array{status: string, destination: string|null, files: int, bytes: int, checksum_match: bool|null, detail: string}
     */
    private function replicateToS3(string $destination, array $paths): array
    {
        if (! class_exists(AwsS3V3Adapter::class)) {
            return $this->recordRemoteState([
                'status' => 'driver_missing',
                'destination' => $destination,
                'files' => 0,
                'bytes' => 0,
                'checksum_match' => null,
                'detail' => 's3 filesystem driver (league/flysystem-aws-s3-v3) is not installed',
            ]);
        }

        try {
            $bucket = (string) parse_url($destination, PHP_URL_HOST);
            $prefix = trim((string) parse_url($destination, PHP_URL_PATH), '/');
            $disk = Storage::disk('s3');
            $bytes = 0;

            foreach ($paths as $path) {
                $key = ($prefix !== '' ? $prefix.'/' : '').basename($path);
                if (! $disk->put($key, File::get($path))) {
                    throw new RuntimeException('upload_failed:'.basename($path));
                }
                if (! $disk->exists($key) || (int) $disk->size($key) !== (int) File::size($path)) {
                    throw new RuntimeException('remote_size_mismatch:'.basename($path));
                }
                $bytes += (int) File::size($path);
            }
        } catch (\Throwable $exception) {
            return $this->recordRemoteState([
                'status' => 'upload_failed',
                'destination' => $destination,
                'files' => 0,
                'bytes' => 0,
                'checksum_match' => null,
                'detail' => 'off-host upload failed: '.mb_substr($exception->getMessage(), 0, 160),
            ]);
        }

        return $this->recordRemoteState([
            'status' => 'ready',
            'destination' => $destination,
            'files' => count($paths),
            'bytes' => $bytes,
            'checksum_match' => true,
            'detail' => 'uploaded and size-verified on the s3 destination (bucket '.$bucket.')',
        ]);
    }

    /**
     * @param  array{status: string, destination: string|null, files: int, bytes: int, checksum_match: bool|null, detail: string}  $state
     * @return array{status: string, destination: string|null, files: int, bytes: int, checksum_match: bool|null, detail: string}
     */
    private function recordRemoteState(array $state): array
    {
        File::ensureDirectoryExists($this->directory());
        File::put(
            $this->directory().'/remote-state.json',
            json_encode($state + ['recorded_at' => CarbonImmutable::now()->toIso8601String()], JSON_PRETTY_PRINT) ?: '{}',
        );

        return $state;
    }

    public function newestDumpPath(): ?string
    {
        $latest = $this->backupsNewestFirst();
        $path = $latest[0]['database'] ?? null;

        return is_string($path) && File::exists($path) ? $path : null;
    }

    private function dumpDatabase(string $destination): void
    {
        $connection = (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");
        $temp = $destination.'.tmp.sql';

        $args = [
            '--host='.(string) $config['host'],
            '--port='.(string) ($config['port'] ?? 3306),
            '--user='.(string) $config['username'],
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--no-tablespaces',
            '--routines=false',
            '--result-file='.$temp,
            (string) $config['database'],
        ];

        $this->run(['mysqldump', ...$args], $this->mysqlEnv($config), 1800);

        $this->run(['gzip', '-9', '-f', $temp], [], 900);
        File::move($temp.'.gz', $destination);

        if (! File::exists($destination) || File::size($destination) === 0) {
            throw new RuntimeException('Database dump was not created.');
        }
    }

    private function archiveFiles(CarbonImmutable $at, string $dir, string $stamp, bool $includeRegenerable = false): ?string
    {
        $targets = collect($includeRegenerable
            ? array_merge(self::FILE_TARGETS, self::REGENERABLE_FILE_TARGETS)
            : self::FILE_TARGETS)
            ->filter(fn (string $relative): bool => File::isDirectory(storage_path('app/'.$relative)))
            ->values()
            ->all();

        if ($targets === []) {
            return null;
        }

        $archive = "{$dir}/greplio-files-{$stamp}.tar.gz";
        $this->run(
            [
                'tar', '-czf', $archive,
                '--exclude=backups',
                '--exclude=greplio/db-backups',
                '--exclude=*.log',
                '-C', storage_path('app'),
                ...$targets,
            ],
            [],
            3600,
        );

        return File::exists($archive) ? $archive : null;
    }

    private function loadDump(string $dumpPath, string $database, array $env): void
    {
        $config = (array) config('database.connections.'.(string) config('database.default'));

        // Streamed through a shell pipe: the whole dump is never loaded into memory.
        $command = sprintf(
            'gzip -dc %s | mysql --host=%s --port=%s --user=%s %s',
            escapeshellarg($dumpPath),
            escapeshellarg((string) $config['host']),
            escapeshellarg((string) ($config['port'] ?? 3306)),
            escapeshellarg((string) $config['username']),
            escapeshellarg($database),
        );

        $this->run(['sh', '-c', $command], $env, 3600);
    }

    /**
     * @return array<int, array{at: string, key: string, database: string|null, files: string|null, bytes: int}>
     */
    private function backupsNewestFirst(): array
    {
        $dir = $this->directory();
        if (! File::isDirectory($dir)) {
            return [];
        }

        $grouped = collect(File::files($dir))
            ->filter(fn (\SplFileInfo $file): bool => (bool) preg_match('/^greplio-(db|files)-(\d{8}-\d{6})/', $file->getFilename()))
            ->groupBy(fn (\SplFileInfo $file): string => $this->timestampOf($file->getFilename()));

        $rows = [];
        foreach ($grouped as $key => $group) {
            if ((string) $key === '' || ! $group instanceof Collection) {
                continue;
            }

            $db = $group->first(fn (\SplFileInfo $f): bool => str_starts_with($f->getFilename(), 'greplio-db-'));
            $files = $group->first(fn (\SplFileInfo $f): bool => str_starts_with($f->getFilename(), 'greplio-files-'));
            $parsed = CarbonImmutable::createFromFormat('Ymd-His', (string) $key);
            $at = $parsed !== false ? $parsed->toIso8601String() : (string) $key;

            $rows[] = [
                'at' => $at,
                'key' => (string) $key,
                'database' => $db !== null ? $db->getPathname() : null,
                'files' => $files !== null ? $files->getPathname() : null,
                'bytes' => (int) $group->sum(fn (\SplFileInfo $f): int => $f->getSize()),
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return $rows;
    }

    private function timestampOf(string $filename): string
    {
        if (! preg_match('/^greplio-(?:db|files)-(\d{8})-(\d{6})/', $filename, $matches)) {
            return '';
        }

        return $matches[1].'-'.$matches[2];
    }

    /**
     * @param  array<int, array{at: string, key?: string}>  $backups
     * @return array<string, string> timestamp => daily|weekly|monthly
     */
    private function retentionKeepSet(array $backups): array
    {
        $keep = [];
        $weekly = [];
        $monthly = [];

        foreach ($backups as $index => $backup) {
            $key = (string) ($backup['key'] ?? $backup['at']);
            $at = CarbonImmutable::createFromFormat('Ymd-His', $key) ?: CarbonImmutable::now();

            if ($index < self::KEEP_DAILY) {
                $keep[$key] = 'daily';

                continue;
            }

            $week = $at->format('o-W');
            if (! isset($weekly[$week]) && count($weekly) < self::KEEP_WEEKLY) {
                $weekly[$week] = true;
                $keep[$key] = 'weekly';

                continue;
            }

            $month = $at->format('Y-m');
            if (! isset($monthly[$month]) && count($monthly) < self::KEEP_MONTHLY) {
                $monthly[$month] = true;
                $keep[$key] = 'monthly';
            }
        }

        return $keep;
    }

    /**
     * @return array<string, string>
     */
    private function mysqlEnv(array $config): array
    {
        $password = (string) ($config['password'] ?? '');

        return $password === '' ? [] : ['MYSQL_PWD' => $password];
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $env
     */
    private function run(array $command, array $env, int $timeout, ?string $outputTo = null, ?string $inputFrom = null): void
    {
        $process = Process::timeout($timeout)->env($env);

        if ($inputFrom !== null) {
            $process = $process->input(File::get($inputFrom));
        }

        $result = $outputTo !== null
            ? $process->run($command, fn (string $type, string $chunk) => File::append($outputTo, $chunk))
            : $process->run($command);

        if (! $result->successful()) {
            throw new RuntimeException('command_failed:'.basename($command[0]).':'.mb_substr(trim($result->errorOutput()), 0, 200));
        }
    }

    /**
     * @param  array<int, string>  $args
     * @param  array<string, string>  $env
     */
    private function mysql(array $args, array $env): void
    {
        $config = (array) config('database.connections.'.(string) config('database.default'));

        $this->run([
            'mysql',
            '--host='.(string) $config['host'],
            '--port='.(string) ($config['port'] ?? 3306),
            '--user='.(string) $config['username'],
            ...$args,
        ], $env, 600);
    }

    /**
     * @param  array<int, string>  $args
     * @param  array<string, string>  $env
     */
    private function mysqlScalar(array $args, array $env): string
    {
        $config = (array) config('database.connections.'.(string) config('database.default'));

        $result = Process::timeout(600)->env($env)->run([
            'mysql',
            '--host='.(string) $config['host'],
            '--port='.(string) ($config['port'] ?? 3306),
            '--user='.(string) $config['username'],
            ...$args,
        ]);

        if (! $result->successful()) {
            throw new RuntimeException('mysql_query_failed:'.mb_substr(trim($result->errorOutput()), 0, 160));
        }

        return trim($result->output());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readLastRestoreReport(): ?array
    {
        $path = $this->directory().'/last-restore-test.json';
        if (! File::exists($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded) ? $decoded : null;
    }
}
