<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewSyncFrequency;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\ReviewSyncRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class GreplioDailyMonitoringService
{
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
     *     recommended_task_locations: int
     * }
     */
    public function dispatchDailyMonitoring(int $recentWindowMinutes = 1380): array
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
        ];

        $recentCutoff = now()->subMinutes($recentWindowMinutes);

        $this->eligibleLocationsQuery()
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
                            'depth' => $settings->review_depth,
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
                }
            });

        return $counts;
    }

    private function eligibleLocationsQuery(): Builder
    {
        return Location::query()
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
}
