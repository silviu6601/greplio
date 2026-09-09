<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\GreplioGoLiveState;
use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\GreplioPortfolioRun;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use Carbon\CarbonImmutable;

/**
 * Step 22A — GREPLIO OPERATIONAL HEALTH vs BUSINESS HEALTH.
 *
 * Operational health is about Greplio working correctly (connection, sync,
 * background jobs). Business health stays with the domain managers (reviews,
 * profile issues, visibility, customer complaints) and is intentionally not
 * mixed into this service. No opaque blended score.
 */
class GreplioOperationalHealthService
{
    public const SYNC_STALE_HOURS = 30;

    public const JOB_FAILURE_WINDOW_DAYS = 7;

    public function __construct(
        private readonly BundleGoogleBusinessConnectionService $connection,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array{operational: array<int, array<string, mixed>>, business_health: array<string, mixed>}
     */
    public function healthFor(Tenant $tenant, array $locationIds, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->get();

        $operational = [];
        $operational[] = $this->connectionHealth($tenant, $locations);
        $operational[] = $this->syncHealth($tenant, $locationIds, $now);
        $operational[] = $this->jobHealth($tenant, $now);

        return [
            'operational' => array_values(array_filter($operational)),
            // Business signals intentionally remain in the domain managers.
            'business_health' => ['separate' => true, 'managed_by' => 'reputation_manager'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionHealth(Tenant $tenant, iterable $locations): array
    {
        $connected = 0;
        $total = 0;

        foreach ($locations as $location) {
            $total++;
            if (($this->connection->forLocation($location)['connected'] ?? false) === true) {
                $connected++;
            }
        }

        if ($total === 0 || $connected > 0) {
            return [
                'type' => 'google_connection',
                'state' => 'ok',
                'label' => 'Google connection',
                'detail' => $connected > 0 ? 'Connected and monitored.' : 'No Google-connected location yet.',
            ];
        }

        return [
            'type' => 'google_connection',
            'state' => 'critical',
            'label' => 'Google connection needs attention',
            'detail' => 'Reconnect your Google Business Profile so Greplio can keep monitoring current data.',
            'action' => 'reconnect',
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function syncHealth(Tenant $tenant, array $locationIds, CarbonImmutable $now): array
    {
        $review = ReviewSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewSyncStatus::COMPLETED)
            ->latest('finished_at')
            ->first();

        $profile = BusinessProfileSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewSyncStatus::COMPLETED)
            ->latest('finished_at')
            ->first();

        $latest = $review?->finished_at ?? $profile?->finished_at;

        if ($latest === null) {
            return [
                'type' => 'sync_freshness',
                'state' => 'attention',
                'label' => 'Sync not confirmed yet',
                'detail' => 'Greplio has not recorded a completed review or profile sync yet.',
            ];
        }

        $stale = CarbonImmutable::instance($latest)->lt($now->subHours(self::SYNC_STALE_HOURS));

        return $stale
            ? [
                'type' => 'sync_freshness',
                'state' => 'attention',
                'label' => 'Sync is delayed',
                'detail' => 'The latest confirmed sync is older than '.self::SYNC_STALE_HOURS.' hours; data may not be current.',
            ]
            : [
                'type' => 'sync_freshness',
                'state' => 'ok',
                'label' => 'Sync freshness',
                'detail' => 'Recent confirmed sync exists.',
            ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jobHealth(Tenant $tenant, CarbonImmutable $now): array
    {
        $lastRun = GreplioPortfolioRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', '!=', 'dry_run')
            ->latest('started_at')
            ->first();

        if ($lastRun === null || in_array($tenant->go_live_state, [GreplioGoLiveState::LIVE, GreplioGoLiveState::LIVE_WITH_EXCEPTIONS], true) === false) {
            return [
                'type' => 'background_jobs',
                'state' => 'ok',
                'label' => 'Background monitoring',
                'detail' => 'No failed background work recorded.',
            ];
        }

        $recentFailure = in_array($lastRun->status, ['failed', 'completed_with_failures'], true)
            && $lastRun->completed_at !== null
            && CarbonImmutable::instance($lastRun->completed_at)->gte($now->subDays(self::JOB_FAILURE_WINDOW_DAYS));

        return $recentFailure
            ? [
                'type' => 'background_jobs',
                'state' => 'attention',
                'label' => 'Background work needs a look',
                'detail' => 'The latest monitoring cycle finished with failures. Greplio is not claiming data is current where it is not.',
            ]
            : [
                'type' => 'background_jobs',
                'state' => 'ok',
                'label' => 'Background monitoring',
                'detail' => 'The latest monitoring cycle completed.',
            ];
    }
}
