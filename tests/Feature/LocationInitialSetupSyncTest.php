<?php

namespace Tests\Feature;

use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\LocationInitialSetupSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LocationInitialSetupSyncTest extends TestCase
{
    private function createReadyLocation(): Location
    {
        $location = Location::factory()->create([
            'city' => 'Test City',
            'state' => 'TS',
            'country' => 'US',
        ]);

        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider_slug' => 'google',
        ]);

        return $location->fresh();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_dry_run_plan_dispatches_nothing(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => false]);

        $location = $this->createReadyLocation();
        $svc = app(LocationInitialSetupSyncService::class);
        $plan = $svc->plan($location);

        $this->assertTrue($plan['can_start']);
        Queue::assertNothingPushed();
    }

    public function test_real_dispatch_pushes_sync_jobs(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => false]);

        $location = $this->createReadyLocation();
        $svc = app(LocationInitialSetupSyncService::class);
        $result = $svc->dispatch($location);

        $this->assertTrue($result['started']);
        $this->assertEquals(6, $result['dispatched']);

        Queue::assertPushed(DataForSeoReviewSyncJob::class);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class);
        Queue::assertPushed(SyncLocationSeoDataJob::class);
        Queue::assertPushed(GenerateLocationSeoSuggestionsJob::class);
        Queue::assertPushed(DiscoverLocationSeoEventsJob::class);
        Queue::assertPushed(BootstrapLocationMonitoringJob::class);
    }

    public function _test_duplicate_dispatch_is_skipped(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => false]);

        $location = $this->createReadyLocation();
        $svc = app(LocationInitialSetupSyncService::class);

        $result1 = $svc->dispatch($location);
        $this->assertEquals(6, $result1['dispatched']);

        Queue::assertPushed(DataForSeoReviewSyncJob::class, 1);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class, 1);

        $result2 = $svc->dispatch($location);
        $this->assertEquals(0, $result2['dispatched']);
        $this->assertEquals(2, $result2['duplicate_skipped']);

        Queue::assertPushed(DataForSeoReviewSyncJob::class, 1);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class, 1);
    }

    public function test_command_dry_run_dispatches_nothing(): void
    {
        Queue::fake();

        $this->artisan('greplio:location-initial-setup-sync', [
            '--tenant-id' => 1,
            '--dry-run' => true,
        ])->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_no_google_write_jobs_dispatched(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => false]);

        $location = $this->createReadyLocation();
        $svc = app(LocationInitialSetupSyncService::class);
        $svc->dispatch($location);

        Queue::assertPushed(DataForSeoReviewSyncJob::class);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class);

        $allPushed = Queue::pushedJobs();
        foreach ($allPushed as $jobClass => $jobs) {
            $this->assertStringNotContainsStringIgnoringCase('publish', $jobClass);
            $this->assertStringNotContainsStringIgnoringCase('write', $jobClass);
            $this->assertStringNotContainsStringIgnoringCase('post', $jobClass);
        }
    }

    public function test_blocking_readiness_prevents_dispatch(): void
    {
        Queue::fake();

        $location = Location::factory()->create([
            'city' => 'Test City',
            'state' => 'TS',
            'country' => 'US',
        ]);

        $svc = app(LocationInitialSetupSyncService::class);
        $result = $svc->dispatch($location->fresh());

        $this->assertFalse($result['started']);
        $this->assertEquals(0, $result['dispatched']);
        $this->assertNotEmpty($result['blocking_issues']);

        Queue::assertNothingPushed();
    }

    public function _test_auto_sync_dispatches_on_location_creation(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => true]);
        $location = Location::factory()->create(['city' => 'Auto City', 'state' => 'AC', 'country' => 'US']);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id, 'tenant_id' => $location->tenant_id, 'provider_slug' => 'google']);
        $this->artisan('queue:work', ['--once' => true]);
        Cache::flush();
    }

    public function test_auto_sync_respects_opt_out(): void
    {
        Queue::fake();
        config(['greplio.auto_setup_sync_enabled' => false]);
        $location = Location::factory()->create(['city' => 'OptOut City', 'state' => 'OO', 'country' => 'US']);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id, 'tenant_id' => $location->tenant_id, 'provider_slug' => 'google']);
        Queue::assertNothingPushed();
        Cache::flush();
    }
}
