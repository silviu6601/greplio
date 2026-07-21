<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

#[Signature('greplio:advanced-monitoring-health
    {--tenant= : Restrict report to one tenant id}
    {--location= : Restrict report to one location id}
    {--json : Output as JSON}
    {--max-review-age-hours=30 : Hours before review data is considered stale}
    {--max-profile-age-hours=30 : Hours before profile snapshot data is considered stale}
    {--max-live-check-age-hours=30 : Hours before live check data is considered stale}
    {--max-policy-cache-age-hours=168 : Hours before policy cache is considered stale (default 7 days)}')]
#[Description('Read-only unified health check covering reviews, profiles, live checks, policy cache, and queues.')]
class GreplioAdvancedMonitoringHealthCommand extends Command
{
    public function handle(GoogleReviewPolicySourceService $policyService): int
    {
        $maxReviewAgeHours = max(1, (int) $this->option('max-review-age-hours'));
        $maxProfileAgeHours = max(1, (int) $this->option('max-profile-age-hours'));
        $maxLiveCheckAgeHours = max(1, (int) $this->option('max-live-check-age-hours'));
        $maxPolicyCacheAgeHours = max(1, (int) $this->option('max-policy-cache-age-hours'));
        $tenantId = $this->option('tenant');
        $locationId = $this->option('location');

        $report = $this->buildReport(
            $tenantId,
            $locationId,
            $maxReviewAgeHours,
            $maxProfileAgeHours,
            $maxLiveCheckAgeHours,
            $maxPolicyCacheAgeHours,
            $policyService,
        );

        Log::info('greplio.advanced_monitoring_health.checked', array_merge(
            ['tenant_id' => $tenantId, 'location_id' => $locationId],
            $report,
        ));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->anyStale($report) ? self::FAILURE : self::SUCCESS;
        }

        $this->renderReport($report);

        return $this->anyStale($report) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(
        ?string $tenantId,
        ?string $locationId,
        int $maxReviewAgeHours,
        int $maxProfileAgeHours,
        int $maxLiveCheckAgeHours,
        int $maxPolicyCacheAgeHours,
        GoogleReviewPolicySourceService $policyService,
    ): array {
        return [
            'database' => DB::connection()->getDatabaseName(),
            'tenants_count' => DB::table('tenants')->count(),
            'monitored_locations_count' => $this->monitoredLocationsCount($tenantId),
            'review_import_health' => $this->reviewImportHealth($tenantId, $locationId, $maxReviewAgeHours),
            'profile_data_health' => $this->profileDataHealth($tenantId, $locationId, $maxProfileAgeHours),
            'live_check_health' => $this->liveCheckHealth($tenantId, $locationId, $maxLiveCheckAgeHours),
            'policy_cache_health' => $this->policyCacheHealth($policyService, $maxPolicyCacheAgeHours),
            'queue_health' => $this->queueHealth(),
            'checked_at' => now()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewImportHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestReviewAt = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        $latestSyncFinishedAt = DB::table('review_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('finished_at');

        $recentFailures = DB::table('review_sync_runs')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('finished_at', '>=', now()->subDays(7))
            ->count();

        $reviewsLast24h = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestReviewAt === null || Carbon::parse($latestReviewAt)->lt($threshold);

        return [
            'latest_review_imported_at' => $latestReviewAt,
            'latest_sync_finished_at' => $latestSyncFinishedAt,
            'recent_failures_7d' => $recentFailures,
            'reviews_imported_last_24h' => $reviewsLast24h,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $stale ? 'stale' : 'healthy',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileDataHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestSnapshotAt = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        $latestSyncFinishedAt = DB::table('business_profile_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('finished_at');

        $recentFailures = DB::table('business_profile_sync_runs')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('finished_at', '>=', now()->subDays(7))
            ->count();

        $snapshotsLast24h = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestSnapshotAt === null || Carbon::parse($latestSnapshotAt)->lt($threshold);

        return [
            'latest_profile_snapshot_at' => $latestSnapshotAt,
            'latest_sync_finished_at' => $latestSyncFinishedAt,
            'recent_failures_7d' => $recentFailures,
            'snapshots_imported_last_24h' => $snapshotsLast24h,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $stale ? 'stale' : 'healthy',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function liveCheckHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestCheck = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->orderByDesc('updated_at')
            ->first();

        $latestCompletedAt = $latestCheck?->last_checked_at ?? $latestCheck?->updated_at;
        $latestStatus = $latestCheck?->status ?? null;

        $latestSuccess = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('last_checked_at');

        $latestFailure = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('last_checked_at');

        $pendingCount = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->whereIn('status', ['pending', 'running', 'processing'])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->count();

        $stale = $latestCompletedAt === null || Carbon::parse($latestCompletedAt)->lt($threshold);
        $status = $latestCompletedAt === null ? 'no_data' : ($stale ? 'stale' : ($latestStatus === 'failed' ? 'failing' : 'healthy'));

        return [
            'latest_check_at' => $latestCompletedAt,
            'latest_check_status' => $latestStatus,
            'latest_success_at' => $latestSuccess,
            'latest_failure_at' => $latestFailure,
            'pending_count' => $pendingCount,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function policyCacheHealth(GoogleReviewPolicySourceService $policyService, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);
        $snapshot = $policyService->snapshot();

        $lastCheckedAt = $snapshot['policy_last_checked_at'] ?? null;
        $sourceStatus = $snapshot['policy_source_status'] ?? 'missing';
        $changeLog = $policyService->changeLog();
        $warnings = $snapshot['warnings'] ?? [];

        $stale = match ($sourceStatus) {
            'live_cached' => $lastCheckedAt !== null && Carbon::parse($lastCheckedAt)->lt($threshold),
            'stale_cached' => true,
            'static_fallback' => true,
            default => true,
        };

        $recommendedAction = match ($sourceStatus) {
            'live_cached' => $stale ? 'refresh_policy_cache' : 'no_action',
            'stale_cached' => 'refresh_policy_cache',
            'static_fallback' => 'investigate_policy_refresh',
            default => 'investigate_policy_refresh',
        };

        $fallbackAcceptable = $sourceStatus === 'static_fallback' && count($changeLog) === 0;

        return [
            'policy_source_status' => $sourceStatus,
            'last_checked_at' => $lastCheckedAt,
            'category_pack_changes' => count($changeLog),
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'fallback_acceptable' => $fallbackAcceptable,
            'recommended_action' => $recommendedAction,
            'warnings' => $warnings,
            'status' => $sourceStatus,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queueHealth(): array
    {
        $jobsCount = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobsCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $pendingByQueue = [];
        if (Schema::hasTable('jobs')) {
            $pendingByQueue = DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as count')
                ->groupBy('queue')
                ->pluck('count', 'queue')
                ->all();
        }

        $recentFailedSummary = [];
        if (Schema::hasTable('failed_jobs') && $failedJobsCount > 0) {
            $recentFailedSummary = DB::table('failed_jobs')
                ->latest('failed_at')
                ->limit(3)
                ->get(['queue', 'failed_at'])
                ->map(fn ($row) => [
                    'queue' => $row->queue,
                    'failed_at' => $row->failed_at,
                ])
                ->toArray();
        }

        $horizon = $this->horizonStatus();

        return [
            'jobs_count' => $jobsCount,
            'failed_jobs_count' => $failedJobsCount,
            'pending_by_queue' => $pendingByQueue,
            'recent_failed_summary' => $recentFailedSummary,
            'horizon' => $horizon,
            'status' => $horizon === 'running' ? 'healthy' : 'warning',
        ];
    }

    private function horizonStatus(): string
    {
        try {
            $master = DB::table('horizon_masters')
                ->orderByDesc('id')
                ->first();

            if ($master === null) {
                return 'unknown';
            }

            $status = $master->status ?? 'unknown';
            $lastSeen = DB::table('horizon_masters')
                ->where('status', $status)
                ->max('updated_at');

            if ($lastSeen !== null && Carbon::parse($lastSeen)->diffInMinutes(now()) > 10) {
                return 'stale_'.$status;
            }

            return $status;
        } catch (\Throwable) {
            return 'error';
        }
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

    private function anyStale(array $report): bool
    {
        return ($report['review_import_health']['stale'] ?? false)
            || ($report['profile_data_health']['stale'] ?? false)
            || ($report['live_check_health']['stale'] ?? false)
            || ($report['policy_cache_health']['stale'] ?? false);
    }

    private function renderReport(array $report): void
    {
        $this->newLine();
        $this->info('=== Greplio Advanced Monitoring Health ===');
        $this->line('Database: '.$report['database']);
        $this->line('Tenants: '.$report['tenants_count']);
        $this->line('Monitored locations: '.$report['monitored_locations_count']);
        $this->line('Checked at: '.$report['checked_at']);

        $this->renderSection('A. Review Import Health', $report['review_import_health'], [
            'Latest review imported' => 'latest_review_imported_at',
            'Latest sync finished' => 'latest_sync_finished_at',
            'Recent failures (7d)' => 'recent_failures_7d',
            'Reviews in last 24h' => 'reviews_imported_last_24h',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('B. Google Profile Data Health', $report['profile_data_health'], [
            'Latest profile snapshot' => 'latest_profile_snapshot_at',
            'Latest sync finished' => 'latest_sync_finished_at',
            'Recent failures (7d)' => 'recent_failures_7d',
            'Snapshots in last 24h' => 'snapshots_imported_last_24h',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('C. Google Live Checks Health', $report['live_check_health'], [
            'Latest check' => 'latest_check_at',
            'Latest status' => 'latest_check_status',
            'Latest success' => 'latest_success_at',
            'Latest failure' => 'latest_failure_at',
            'Pending checks' => 'pending_count',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('D. Google Review Policy Cache Health', $report['policy_cache_health'], [
            'Source status' => 'policy_source_status',
            'Last checked' => 'last_checked_at',
            'Category pack changes' => 'category_pack_changes',
            'Stale' => 'stale',
            'Fallback acceptable' => 'fallback_acceptable',
            'Recommended action' => 'recommended_action',
            'Status' => 'status',
        ]);

        $this->renderSection('E. Queue / Horizon Health', $report['queue_health'], [
            'Jobs in queue' => 'jobs_count',
            'Failed jobs' => 'failed_jobs_count',
            'Horizon' => 'horizon',
            'Status' => 'status',
        ]);

        if (! empty($report['queue_health']['pending_by_queue'])) {
            $this->line('');
            $this->line('Pending jobs by queue:');
            foreach ($report['queue_health']['pending_by_queue'] as $queue => $count) {
                $this->line("  {$queue}: {$count}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $fields
     */
    private function renderSection(string $title, array $section, array $fields): void
    {
        $this->newLine();
        $this->line("<fg=bright-yellow>{$title}</>");

        foreach ($fields as $label => $key) {
            $value = $section[$key] ?? null;

            if (is_bool($value)) {
                $value = $value ? '<fg=red>⚠ YES</>' : '<fg=green>✓ No</>';
            } elseif ($value === null) {
                $value = '<fg=gray>never</>';
            } elseif (is_string($value) && $this->looksLikeTimestamp($value)) {
                $value = $value.' <fg=gray>('.Carbon::parse($value)->diffForHumans().')</>';
            }

            $this->line("  {$label}: {$value}");
        }
    }

    private function looksLikeTimestamp(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value);
    }
}
