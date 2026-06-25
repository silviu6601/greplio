<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\ReputationTask;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\GreplioDailyMonitoringService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class GreplioDailyMonitoringServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessProfileSyncRun::query()->delete();
        ReviewSyncRun::query()->delete();
        ReputationTask::query()->delete();
        LocationMonitoringSetting::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_default_settings_preserve_existing_behavior_for_active_locations(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identity = $this->googleIdentity($location);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(1, $counts['eligible_locations']);
        $this->assertSame(1, $counts['review_jobs_dispatched']);
        $this->assertSame(1, $counts['profile_jobs_dispatched']);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->options['depth'] === 10);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id);
        $this->assertGreaterThan(0, ReputationTask::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count());
    }

    public function test_disabled_review_monitoring_skips_review_sync(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);
        LocationMonitoringSetting::factory()->create([
            'location_id' => $location->id,
            'reviews_monitoring_enabled' => false,
            'business_profile_monitoring_enabled' => true,
        ]);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(0, $counts['review_jobs_dispatched']);
        $this->assertSame(1, $counts['review_jobs_skipped_disabled']);
        $this->assertSame(1, $counts['profile_jobs_dispatched']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class);
    }

    public function test_disabled_profile_monitoring_skips_profile_sync(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);
        LocationMonitoringSetting::factory()->create([
            'location_id' => $location->id,
            'reviews_monitoring_enabled' => true,
            'business_profile_monitoring_enabled' => false,
        ]);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(1, $counts['review_jobs_dispatched']);
        $this->assertSame(0, $counts['profile_jobs_dispatched']);
        $this->assertSame(1, $counts['profile_jobs_skipped_disabled']);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
    }

    public function test_skips_locations_without_google_identity(): void
    {
        Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(0, $counts['eligible_locations']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
    }

    public function test_skips_inactive_locations(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::INACTIVE,
        ]);
        $this->googleIdentity($location);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(0, $counts['eligible_locations']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
    }

    public function test_does_not_cross_tenant_location_identity_boundaries(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identityB = $this->googleIdentity($locationB);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(1, $counts['eligible_locations']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $locationA->id);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $locationA->id);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $locationB->id
            && $job->externalLocationIdentityId === $identityB->id);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $locationB->id
            && $job->externalLocationIdentityId === $identityB->id);
    }

    public function test_avoids_duplicate_recent_or_running_syncs(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identity = $this->googleIdentity($location);

        ReviewSyncRun::factory()->create([
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now()->subDay(),
        ]);
        BusinessProfileSyncRun::factory()->create([
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subMinutes(10),
        ]);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(1, $counts['eligible_locations']);
        $this->assertSame(0, $counts['review_jobs_dispatched']);
        $this->assertSame(0, $counts['profile_jobs_dispatched']);
        $this->assertSame(1, $counts['review_jobs_skipped_recent']);
        $this->assertSame(1, $counts['profile_jobs_skipped_recent']);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
    }

    public function test_daily_monitoring_always_requests_latest_ten_reviews_even_when_setting_is_higher(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identity = $this->googleIdentity($location);
        LocationMonitoringSetting::factory()->create([
            'location_id' => $location->id,
            'review_depth' => 50,
        ]);

        app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->options['depth'] === 10
            && $job->options['configured_depth'] === 50
            && $job->options['trigger'] === 'daily_monitoring');
    }

    public function test_command_runs_safely_without_external_api_calls(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        $this->artisan('greplio:monitor-daily')
            ->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class);
        Http::assertNothingSent();
    }

    private function googleIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJDailyMonitor'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJDailyMonitor'.$location->id,
            'place_id' => 'ChIJDailyMonitor'.$location->id,
            'cid' => '10000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);
    }
}
