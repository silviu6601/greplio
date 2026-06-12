<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoProviderTask;
use App\Models\ReputationTask;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\LocationBootstrapService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class GreplioLocationBootstrapTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessProfileSyncRun::query()->delete();
        ReviewSyncRun::query()->delete();
        LocationSeoProviderTask::query()->delete();
        LocationGrowthPlan::query()->delete();
        AlertNotificationPreference::query()->delete();
        ReviewRequestTemplate::query()->delete();
        ReputationTask::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        config()->set('services.dataforseo.login', 'test-login');
        config()->set('services.dataforseo.password', 'test-password');
        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_bootstrap_dispatches_initial_monitoring_jobs_for_google_location(): void
    {
        $location = $this->activeGoogleLocation();

        $result = app(LocationBootstrapService::class)->bootstrap($location->tenant_id, $location->id);

        $this->assertSame('queued', $result['status']);
        $this->assertTrue($result['provider_ready']);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->options['depth'] === 10
            && $job->reviewSyncRunId !== null
            && $job->queue === 'dataforseo');
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->businessProfileSyncRunId !== null
            && $job->queue === 'dataforseo');
        Bus::assertDispatched(SyncLocationSeoDataJob::class, fn (SyncLocationSeoDataJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        Bus::assertDispatched(DiscoverLocationSeoEventsJob::class, fn (DiscoverLocationSeoEventsJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        $this->assertTrue(LocationGrowthPlan::query()->where('location_id', $location->id)->exists());
        $this->assertSame(1, ReviewSyncRun::query()->where('location_id', $location->id)->where('status', ReviewSyncStatus::RUNNING)->count());
        $this->assertSame(1, BusinessProfileSyncRun::query()->where('location_id', $location->id)->where('status', ReviewSyncStatus::RUNNING)->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()->where('tenant_id', $location->tenant_id)->count());
        $this->assertGreaterThan(0, ReviewRequestTemplate::query()->where('tenant_id', $location->tenant_id)->count());
        Http::assertNothingSent();
    }

    public function test_bootstrap_retry_does_not_duplicate_active_review_or_profile_work(): void
    {
        $location = $this->activeGoogleLocation();

        app(LocationBootstrapService::class)->bootstrap($location->tenant_id, $location->id);
        app(LocationBootstrapService::class)->bootstrap($location->tenant_id, $location->id);

        Bus::assertDispatchedTimes(DataForSeoReviewSyncJob::class, 1);
        Bus::assertDispatchedTimes(DataForSeoBusinessProfileSyncJob::class, 1);
        $this->assertSame(1, ReviewSyncRun::query()->where('location_id', $location->id)->where('provider_slug', 'dataforseo')->count());
        $this->assertSame(1, BusinessProfileSyncRun::query()->where('location_id', $location->id)->where('provider_slug', 'dataforseo')->count());
    }

    public function test_bootstrap_is_idempotent_for_active_syncs_and_pending_provider_tasks(): void
    {
        $location = $this->activeGoogleLocation();
        $identity = $location->externalLocationIdentities()->firstOrFail();

        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
        ]);
        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
        ]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => 'business_updates',
            'status' => 'pending',
        ]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => 'local_event_search',
            'status' => 'pending',
        ]);

        app(LocationBootstrapService::class)->bootstrap($location->tenant_id, $location->id);

        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
        Bus::assertNotDispatched(SyncLocationSeoDataJob::class);
        Bus::assertNotDispatched(DiscoverLocationSeoEventsJob::class);
        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class);
    }

    public function test_bootstrap_handles_missing_provider_credentials_without_failing(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);
        $location = $this->activeGoogleLocation();

        $result = app(LocationBootstrapService::class)->bootstrap($location->tenant_id, $location->id);

        $this->assertSame('waiting_for_provider_settings', $result['status']);
        $this->assertFalse($result['provider_ready']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
        Bus::assertNotDispatched(SyncLocationSeoDataJob::class);
        Http::assertNothingSent();
    }

    public function test_bootstrap_handles_stale_deleted_or_manual_locations_safely(): void
    {
        $tenant = $this->createTenant();
        $manualLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $manualResult = app(LocationBootstrapService::class)->bootstrap($tenant->id, $manualLocation->id);
        $deletedResult = app(LocationBootstrapService::class)->bootstrap($tenant->id, 999999);

        $this->assertSame('waiting_for_google_identity', $manualResult['status']);
        $this->assertSame('stale_location', $deletedResult['status']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
        Http::assertNothingSent();
    }

    private function activeGoogleLocation(): Location
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJBootstrap'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJBootstrap'.$location->id,
            'place_id' => 'ChIJBootstrap'.$location->id,
            'cid' => '10000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);

        return $location;
    }
}
