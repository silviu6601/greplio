<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('greplio:monitoring-health
    {--tenant= : Restrict health report to one tenant id}
    {--json : Output as JSON}
    {--max-review-age-hours=30 : Hours before review data is considered stale}
    {--max-profile-age-hours=30 : Hours before profile snapshot data is considered stale}')]
#[Description('Read-only health check of Greplio data freshness, queues, and Horizon status.')]
class GreplioMonitoringHealthCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $maxReviewAgeHours = max(1, (int) $this->option('max-review-age-hours'));
        $maxProfileAgeHours = max(1, (int) $this->option('max-profile-age-hours'));
        $tenantId = $this->option('tenant');

        $report = $this->buildReport($tenantId, $maxReviewAgeHours, $maxProfileAgeHours);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report['review_data_stale'] || $report['profile_data_stale'] ? self::FAILURE : self::SUCCESS;
        }

        $this->renderTable($report);

        return $report['review_data_stale'] || $report['profile_data_stale'] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(?string $tenantId, int $maxReviewAgeHours, int $maxProfileAgeHours): array
    {
        $dbName = DB::connection()->getDatabaseName();
        $tenantsCount = DB::table('tenants')->count();

        $monitoredLocationsCount = $this->monitoredLocationsCount($tenantId);

        $latestReviewAt = $this->latestReviewCreatedAt($tenantId);
        $latestProfileSnapshotAt = $this->latestProfileSnapshotCreatedAt($tenantId);

        $reviewStaleThreshold = now()->subHours($maxReviewAgeHours);
        $profileStaleThreshold = now()->subHours($maxProfileAgeHours);

        $reviewDataStale = $latestReviewAt === null || Carbon::parse($latestReviewAt)->lt($reviewStaleThreshold);
        $profileDataStale = $latestProfileSnapshotAt === null || Carbon::parse($latestProfileSnapshotAt)->lt($profileStaleThreshold);

        $pendingJobs = $this->pendingJobsByQueue();
        $failedJobsCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $horizonStatus = $this->horizonStatus();

        return [
            'database' => $dbName,
            'tenants_count' => $tenantsCount,
            'monitored_locations_count' => $monitoredLocationsCount,
            'latest_review_imported_at' => $latestReviewAt,
            'latest_profile_snapshot_at' => $latestProfileSnapshotAt,
            'max_review_age_hours' => $maxReviewAgeHours,
            'max_profile_age_hours' => $maxProfileAgeHours,
            'review_data_stale' => $reviewDataStale,
            'profile_data_stale' => $profileDataStale,
            'pending_jobs_by_queue' => $pendingJobs,
            'failed_jobs_count' => $failedJobsCount,
            'horizon_status' => $horizonStatus,
            'checked_at' => now()->toISOString(),
        ];
    }

    private function monitoredLocationsCount(?string $tenantId): int
    {
        return DB::table('locations')
            ->where('status', LocationStatus::ACTIVE)
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('external_location_identities')
                    ->whereColumn('external_location_identities.location_id', 'locations.id')
                    ->where('external_location_identities.provider_slug', 'google')
                    ->whereNotNull('external_location_identities.place_id');
            })
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->count();
    }

    private function latestReviewCreatedAt(?string $tenantId): ?string
    {
        return DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');
    }

    private function latestProfileSnapshotCreatedAt(?string $tenantId): ?string
    {
        return DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');
    }

    /**
     * @return array<string, int>
     */
    private function pendingJobsByQueue(): array
    {
        if (! Schema::hasTable('jobs')) {
            return [];
        }

        return DB::table('jobs')
            ->selectRaw('queue, COUNT(*) as count')
            ->groupBy('queue')
            ->pluck('count', 'queue')
            ->all();
    }

    private function horizonStatus(): string
    {
        try {
            $master = DB::table('horizon_masters')
                ->select('status')
                ->orderByDesc('id')
                ->first();

            if ($master === null) {
                return 'unknown (no master record)';
            }

            $status = $master->status ?? 'unknown';

            $lastSeen = DB::table('horizon_masters')
                ->where('status', $status)
                ->max('updated_at');

            if ($lastSeen !== null && Carbon::parse($lastSeen)->diffInMinutes(now()) > 10) {
                return $status.' (last seen '.Carbon::parse($lastSeen)->diffForHumans().')';
            }

            return $status;
        } catch (\Throwable) {
            return 'error reading horizon tables';
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderTable(array $report): void
    {
        $rows = [
            ['Database', $report['database']],
            ['Tenants', (string) $report['tenants_count']],
            ['Monitored locations', (string) $report['monitored_locations_count']],
            ['Latest review imported', $this->formatTimestamp($report['latest_review_imported_at'])],
            ['Latest profile snapshot', $this->formatTimestamp($report['latest_profile_snapshot_at'])],
            ['Review data stale', $report['review_data_stale'] ? '⚠ YES' : '✓ No'],
            ['Profile data stale', $report['profile_data_stale'] ? '⚠ YES' : '✓ No'],
            ['Failed jobs', (string) $report['failed_jobs_count']],
            ['Horizon', $report['horizon_status']],
        ];

        if (! empty($report['pending_jobs_by_queue'])) {
            foreach ($report['pending_jobs_by_queue'] as $queue => $count) {
                $rows[] = ["Pending jobs ({$queue})", (string) $count];
            }
        }

        $this->table(['Metric', 'Value'], $rows);
    }

    private function formatTimestamp(mixed $value): string
    {
        if ($value === null) {
            return 'never';
        }

        $carbon = is_string($value) ? Carbon::parse($value) : $value;

        return $carbon->toISOString().' ('.$carbon->diffForHumans().')';
    }
}
