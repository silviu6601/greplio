<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewSyncFrequency;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class GreplioDailyMonitoringService
{
    private const LATEST_REVIEW_DEPTH = 10;

    public function __construct(
        private ReputationTaskService $reputationTaskService,
    ) {}

    /**
     * @return array{
     *     eligible_locations: int,
     *     review_jobs_dispatched: int,
     *     profile_jobs_dispatched: int,
     *     review_jobs_skipped_disabled: int,
     *     profile_jobs_skipped_disabled: int,
     *     review_jobs_skipped_recent: int,
     *     profile_jobs_skipped_recent: int,
     *     recommended_task_locations: int,
     *     seo_snapshot_jobs_dispatched: int,
     *     seo_event_jobs_dispatched: int,
     *     seo_suggestion_jobs_dispatched: int
     * }
     */
    public function dispatchDailyMonitoring(int $recentWindowMinutes = 1380, ?int $tenantId = null): array
    {
        $counts = [
            'eligible_locations' => 0,
            'review_jobs_dispatched' => 0,
            'profile_jobs_dispatched' => 0,
            'review_jobs_skipped_disabled' => 0,
            'profile_jobs_skipped_disabled' => 0,
            'review_jobs_skipped_recent' => 0,
            'profile_jobs_skipped_recent' => 0,
            'recommended_task_locations' => 0,
            'seo_snapshot_jobs_dispatched' => 0,
            'seo_event_jobs_dispatched' => 0,
            'seo_suggestion_jobs_dispatched' => 0,
        ];

        $recentCutoff = now()->subMinutes($recentWindowMinutes);

        $this->eligibleLocationsQuery($tenantId)
            ->with(['monitoringSetting', 'tenant'])
            ->chunkById(100, function ($locations) use (&$counts, $recentCutoff): void {
                foreach ($locations as $location) {
                    $identity = $this->googleIdentityForLocation($location);

                    if ($identity === null) {
                        continue;
                    }

                    $counts['eligible_locations']++;
                    $settings = $this->monitoringSettingsForLocation($location);

                    if (! $settings->reviews_monitoring_enabled) {
                        $counts['review_jobs_skipped_disabled']++;
                    } elseif ($this->hasRecentReviewSyncRun($location, $identity, $this->recentCutoffForReviewSync($settings, $recentCutoff))) {
                        $counts['review_jobs_skipped_recent']++;
                    } else {
                        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id, [
                            'depth' => self::LATEST_REVIEW_DEPTH,
                            'configured_depth' => $settings->review_depth,
                            'trigger' => 'daily_monitoring',
                        ]);
                        $counts['review_jobs_dispatched']++;
                    }

                    if (! $settings->business_profile_monitoring_enabled) {
                        $counts['profile_jobs_skipped_disabled']++;
                    } elseif ($this->hasRecentBusinessProfileSyncRun($location, $identity, $this->recentCutoffForProfileSync($settings, $recentCutoff))) {
                        $counts['profile_jobs_skipped_recent']++;
                    } else {
                        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id);
                        $counts['profile_jobs_dispatched']++;
                    }

                    $this->reputationTaskService->createRecommendedTasksForLocation($location->tenant, $location);
                    $counts['recommended_task_locations']++;

                    if ($this->dispatchSeoSnapshot($location)) {
                        $counts['seo_snapshot_jobs_dispatched']++;
                    }

                    if ($this->dispatchSeoEvents($location)) {
                        $counts['seo_event_jobs_dispatched']++;
                    }

                    if ($this->dispatchSeoSuggestions($location)) {
                        $counts['seo_suggestion_jobs_dispatched']++;
                    }
                }
            });

        Log::info('greplio.monitor_daily.dispatched', ['counts' => $counts]);

        return $counts;
    }

    private function eligibleLocationsQuery(?int $tenantId = null): Builder
    {
        return Location::query()
            ->when($tenantId !== null, fn (Builder $query) => $query->where('tenant_id', $tenantId))
            ->where('status', LocationStatus::ACTIVE)
            ->whereHas('externalLocationIdentities', function (Builder $query): void {
                $query->where('provider_slug', 'google')
                    ->whereNotNull('place_id');
            })
            ->orderBy('id');
    }

    private function googleIdentityForLocation(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->whereNotNull('place_id')
            ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 ELSE 1 END')
            ->orderByDesc('last_verified_at')
            ->orderByDesc('id')
            ->first();
    }

    private function monitoringSettingsForLocation(Location $location): LocationMonitoringSetting
    {
        if ($location->monitoringSetting instanceof LocationMonitoringSetting) {
            return $location->monitoringSetting;
        }

        return new LocationMonitoringSetting([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
    }

    private function recentCutoffForReviewSync(LocationMonitoringSetting $settings, Carbon $fallbackRecentCutoff): Carbon
    {
        return match ($settings->review_sync_frequency) {
            ReviewSyncFrequency::TWICE_DAILY => now()->subHours(11),
            ReviewSyncFrequency::WEEKLY => now()->subDays(6)->subHours(23),
            ReviewSyncFrequency::DAILY => now()->subHours(23),
            default => $fallbackRecentCutoff,
        };
    }

    private function recentCutoffForProfileSync(LocationMonitoringSetting $settings, Carbon $fallbackRecentCutoff): Carbon
    {
        return match ($settings->profile_sync_frequency) {
            ProfileSyncFrequency::WEEKLY => now()->subDays(6)->subHours(23),
            ProfileSyncFrequency::DAILY => now()->subHours(23),
            default => $fallbackRecentCutoff,
        };
    }

    private function hasRecentReviewSyncRun(Location $location, ExternalLocationIdentity $identity, Carbon $recentCutoff): bool
    {
        return ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('external_location_identity_id', $identity->id)
            ->where('provider_slug', 'dataforseo')
            ->where(function (Builder $query) use ($recentCutoff): void {
                $query->where('status', ReviewSyncStatus::RUNNING)
                    ->orWhere('started_at', '>=', $recentCutoff);
            })
            ->exists();
    }

    private function hasRecentBusinessProfileSyncRun(Location $location, ExternalLocationIdentity $identity, Carbon $recentCutoff): bool
    {
        return BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('external_location_identity_id', $identity->id)
            ->where('provider_slug', 'dataforseo')
            ->where(function (Builder $query) use ($recentCutoff): void {
                $query->where('status', ReviewSyncStatus::RUNNING)
                    ->orWhere('started_at', '>=', $recentCutoff);
            })
            ->exists();
    }

    private function dispatchSeoSnapshot(Location $location): bool
    {
        if ($this->hasPendingSeoProviderTask($location, 'business_updates')) {
            return false;
        }

        SyncLocationSeoDataJob::dispatch($location->tenant_id, $location->id, [
            'trigger' => 'daily_monitoring',
        ])->onQueue('seo');

        return true;
    }

    private function dispatchSeoEvents(Location $location): bool
    {
        if (! (bool) config('services.greplio.location_seo_event_intelligence_enabled', true)) {
            return false;
        }

        if ($this->hasPendingSeoProviderTask($location, 'local_event_search')) {
            return false;
        }

        DiscoverLocationSeoEventsJob::dispatch($location->tenant_id, $location->id, [
            'trigger' => 'daily_monitoring',
        ])->onQueue('seo');

        return true;
    }

    private function dispatchSeoSuggestions(Location $location): bool
    {
        if (! (bool) config('services.greplio.location_seo_enabled', true)) {
            return false;
        }

        GenerateLocationSeoSuggestionsJob::dispatch($location->tenant_id, $location->id, [
            'trigger' => 'daily_monitoring',
        ])->onQueue('seo');

        return true;
    }

    private function hasPendingSeoProviderTask(Location $location, string $sourceType): bool
    {
        return LocationSeoProviderTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'dataforseo')
            ->where('source_type', $sourceType)
            ->where('status', 'pending')
            ->exists();
    }
}
