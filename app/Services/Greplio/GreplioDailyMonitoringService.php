<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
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
            'review_jobs_skipped_recent' => 0,
            'profile_jobs_skipped_recent' => 0,
            'recommended_task_locations' => 0,
        ];

        $recentCutoff = now()->subMinutes($recentWindowMinutes);

        $this->eligibleLocationsQuery()
            ->with('tenant')
            ->chunkById(100, function ($locations) use (&$counts, $recentCutoff): void {
                foreach ($locations as $location) {
                    $identity = $this->googleIdentityForLocation($location);

                    if ($identity === null) {
                        continue;
                    }

                    $counts['eligible_locations']++;

                    if ($this->hasRecentReviewSyncRun($location, $identity, $recentCutoff)) {
                        $counts['review_jobs_skipped_recent']++;
                    } else {
                        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id);
                        $counts['review_jobs_dispatched']++;
                    }

                    if ($this->hasRecentBusinessProfileSyncRun($location, $identity, $recentCutoff)) {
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
