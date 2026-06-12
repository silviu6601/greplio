<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use Illuminate\Database\Eloquent\Builder;

class LocationBootstrapService
{
    public function __construct(
        private AlertNotificationPreferenceService $alertNotificationPreferenceService,
        private ReviewRequestDefaultTemplateService $reviewRequestDefaultTemplateService,
        private ReputationTaskService $reputationTaskService,
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
    ) {}

    /**
     * @return array{
     *     status:string,
     *     provider_ready:bool,
     *     location_eligible:bool,
     *     external_identity_present:bool,
     *     review_sync_dispatched:bool,
     *     business_profile_sync_dispatched:bool,
     *     seo_snapshot_dispatched:bool,
     *     seo_events_dispatched:bool,
     *     seo_suggestions_dispatched:bool,
     *     growth_plan_created:bool,
     *     notification_defaults_created:bool,
     *     next_expected_action:string
     * }
     */
    public function bootstrap(int $tenantId, int $locationId): array
    {
        $location = Location::query()
            ->with('tenant')
            ->whereKey($locationId)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($location === null || $location->tenant === null) {
            return $this->result('stale_location', false, false, false, 'Location was removed before monitoring could start.');
        }

        if ($location->status !== LocationStatus::ACTIVE) {
            return $this->result('inactive_location', $this->providerReady(), false, false, 'Activate the location when you are ready for Greplio to monitor it.');
        }

        $identity = $this->googleIdentityForLocation($location);

        $localDefaults = $this->ensureLocalDefaults($location);

        if ($identity === null) {
            return [
                ...$this->result('waiting_for_google_identity', $this->providerReady(), true, false, 'Connect a Google Business Profile so Greplio can start monitoring.'),
                ...$localDefaults,
            ];
        }

        if (! $this->providerReady()) {
            $this->diagnosticsLogger->warning('location_bootstrap.provider_not_ready', [
                'tenant_id' => $tenantId,
                'location_id' => $locationId,
                'provider_ready' => false,
            ]);

            return [
                ...$this->result('waiting_for_provider_settings', false, true, true, 'Monitoring will start once provider settings are ready.'),
                ...$localDefaults,
            ];
        }

        $reviewDispatched = $this->dispatchReviewSync($location, $identity);
        $profileDispatched = $this->dispatchBusinessProfileSync($location, $identity);
        $seoSnapshotDispatched = $this->dispatchSeoSnapshot($location);
        $seoEventsDispatched = $this->dispatchSeoEvents($location);
        $seoSuggestionsDispatched = $this->dispatchSeoSuggestions($location);

        $this->diagnosticsLogger->debug('location_bootstrap.queued', [
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'provider_ready' => true,
            'review_sync_dispatched' => $reviewDispatched,
            'business_profile_sync_dispatched' => $profileDispatched,
            'seo_snapshot_dispatched' => $seoSnapshotDispatched,
            'seo_events_dispatched' => $seoEventsDispatched,
            'seo_suggestions_dispatched' => $seoSuggestionsDispatched,
        ]);

        return [
            ...$this->result('queued', true, true, true, 'Greplio is syncing profile data, reviews, and local SEO signals.'),
            'review_sync_dispatched' => $reviewDispatched,
            'business_profile_sync_dispatched' => $profileDispatched,
            'seo_snapshot_dispatched' => $seoSnapshotDispatched,
            'seo_events_dispatched' => $seoEventsDispatched,
            'seo_suggestions_dispatched' => $seoSuggestionsDispatched,
            ...$localDefaults,
        ];
    }

    private function dispatchReviewSync(Location $location, ExternalLocationIdentity $identity): bool
    {
        if ($this->hasRecentReviewSyncRun($location, $identity)) {
            return false;
        }

        $syncRun = $this->createReviewSyncRun($location, $identity);

        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id, [
            'depth' => 10,
            'trigger' => 'location_bootstrap',
        ], $syncRun->id);

        return true;
    }

    private function dispatchBusinessProfileSync(Location $location, ExternalLocationIdentity $identity): bool
    {
        if ($this->hasRecentBusinessProfileSyncRun($location, $identity)) {
            return false;
        }

        $syncRun = $this->createBusinessProfileSyncRun($location, $identity);

        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id, [
            'trigger' => 'location_bootstrap',
        ], $syncRun->id);

        return true;
    }

    private function createReviewSyncRun(Location $location, ExternalLocationIdentity $identity): ReviewSyncRun
    {
        return ReviewSyncRun::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
            'requested_depth' => 10,
            'metadata' => [
                'options' => [
                    'depth' => 10,
                    'trigger' => 'location_bootstrap',
                ],
            ],
        ]);
    }

    private function createBusinessProfileSyncRun(Location $location, ExternalLocationIdentity $identity): BusinessProfileSyncRun
    {
        return BusinessProfileSyncRun::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
            'metadata' => [
                'options' => [
                    'trigger' => 'location_bootstrap',
                ],
            ],
        ]);
    }

    private function dispatchSeoSnapshot(Location $location): bool
    {
        if ($this->hasPendingSeoProviderTask($location, 'business_updates')) {
            return false;
        }

        SyncLocationSeoDataJob::dispatch($location->tenant_id, $location->id, [
            'trigger' => 'location_bootstrap',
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
            'trigger' => 'location_bootstrap',
        ])->onQueue('seo');

        return true;
    }

    private function dispatchSeoSuggestions(Location $location): bool
    {
        if (! (bool) config('services.greplio.location_seo_enabled', true)) {
            return false;
        }

        GenerateLocationSeoSuggestionsJob::dispatch($location->tenant_id, $location->id, [
            'trigger' => 'location_bootstrap',
        ])->onQueue('seo');

        return true;
    }

    /**
     * @return array{growth_plan_created:bool, notification_defaults_created:bool}
     */
    private function ensureLocalDefaults(Location $location): array
    {
        $tenant = $location->tenant;

        if ($tenant === null) {
            return [
                'growth_plan_created' => false,
                'notification_defaults_created' => false,
            ];
        }

        $preferences = $this->alertNotificationPreferenceService->createDefaultInAppPreferences($tenant);
        $this->reviewRequestDefaultTemplateService->ensureForTenant($tenant);
        $this->reputationTaskService->createRecommendedTasksForLocation($tenant, $location);

        $growthPlan = LocationGrowthPlan::query()->firstOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ], [
            'planned_services' => [],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        return [
            'growth_plan_created' => $growthPlan->wasRecentlyCreated,
            'notification_defaults_created' => $preferences->isNotEmpty(),
        ];
    }

    private function googleIdentityForLocation(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->where(function (Builder $query): void {
                $query->whereNotNull('cid')
                    ->orWhereNotNull('place_id');
            })
            ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 ELSE 1 END')
            ->orderByDesc('last_verified_at')
            ->orderByDesc('id')
            ->first();
    }

    private function hasRecentReviewSyncRun(Location $location, ExternalLocationIdentity $identity): bool
    {
        return ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('external_location_identity_id', $identity->id)
            ->where('provider_slug', 'dataforseo')
            ->where(function (Builder $query): void {
                $query->where('status', ReviewSyncStatus::RUNNING)
                    ->orWhere('started_at', '>=', now()->subDay());
            })
            ->exists();
    }

    private function hasRecentBusinessProfileSyncRun(Location $location, ExternalLocationIdentity $identity): bool
    {
        return BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('external_location_identity_id', $identity->id)
            ->where('provider_slug', 'dataforseo')
            ->where(function (Builder $query): void {
                $query->where('status', ReviewSyncStatus::RUNNING)
                    ->orWhere('started_at', '>=', now()->subDay());
            })
            ->exists();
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

    private function providerReady(): bool
    {
        return filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password'));
    }

    /**
     * @return array{
     *     status:string,
     *     provider_ready:bool,
     *     location_eligible:bool,
     *     external_identity_present:bool,
     *     review_sync_dispatched:bool,
     *     business_profile_sync_dispatched:bool,
     *     seo_snapshot_dispatched:bool,
     *     seo_events_dispatched:bool,
     *     seo_suggestions_dispatched:bool,
     *     growth_plan_created:bool,
     *     notification_defaults_created:bool,
     *     next_expected_action:string
     * }
     */
    private function result(string $status, bool $providerReady, bool $locationEligible, bool $externalIdentityPresent, string $nextExpectedAction): array
    {
        return [
            'status' => $status,
            'provider_ready' => $providerReady,
            'location_eligible' => $locationEligible,
            'external_identity_present' => $externalIdentityPresent,
            'review_sync_dispatched' => false,
            'business_profile_sync_dispatched' => false,
            'seo_snapshot_dispatched' => false,
            'seo_events_dispatched' => false,
            'seo_suggestions_dispatched' => false,
            'growth_plan_created' => false,
            'notification_defaults_created' => false,
            'next_expected_action' => $nextExpectedAction,
        ];
    }
}
