<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\ReputationTask;
use App\Services\Greplio\GreplioDailyMonitoringService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class GreplioDailyMonitoringDefaultsTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        LocationSeoProviderTask::query()->delete();
        ReputationTask::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_daily_monitoring_uses_active_google_locations_by_default(): void
    {
        $location = $this->activeGoogleLocation();

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(1, $counts['eligible_locations']);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->options['depth'] === 10
            && $job->queue === 'dataforseo');
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'dataforseo');
        Bus::assertDispatched(SyncLocationSeoDataJob::class, fn (SyncLocationSeoDataJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        Bus::assertDispatched(DiscoverLocationSeoEventsJob::class, fn (DiscoverLocationSeoEventsJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->locationId === $location->id
            && $job->queue === 'seo');
        $this->assertGreaterThan(0, ReputationTask::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_daily_monitoring_skips_duplicate_pending_seo_provider_tasks(): void
    {
        $location = $this->activeGoogleLocation();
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

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring();

        $this->assertSame(0, $counts['seo_snapshot_jobs_dispatched']);
        $this->assertSame(0, $counts['seo_event_jobs_dispatched']);
        Bus::assertNotDispatched(SyncLocationSeoDataJob::class);
        Bus::assertNotDispatched(DiscoverLocationSeoEventsJob::class);
        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class);
    }

    public function test_daily_monitoring_command_mentions_review_and_profile_defaults(): void
    {
        $this->activeGoogleLocation();

        $this->artisan('greplio:monitor-daily')
            ->expectsOutputToContain('Greplio daily monitoring queued')
            ->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class);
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
            'provider_location_id' => 'ChIJDailyDefaults'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJDailyDefaults'.$location->id,
            'place_id' => 'ChIJDailyDefaults'.$location->id,
            'cid' => '20000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);

        return $location;
    }
}
