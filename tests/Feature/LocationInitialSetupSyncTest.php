<?php

namespace Tests\Feature;

use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\Location;
use App\Services\Greplio\LocationInitialSetupSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LocationInitialSetupSyncTest extends TestCase
{
    public function test_dry_run_plan_dispatches_nothing(): void
    {
        Queue::fake();

        $location = Location::has('externalLocationIdentities')->first();
        if (! $location) {
            $this->markTestSkipped('No tenant 2 location found.');
        }

        $svc = app(LocationInitialSetupSyncService::class);
        $plan = $svc->plan($location);

        $this->assertTrue($plan['can_start']);
        Queue::assertNothingPushed();
    }

    public function test_real_dispatch_pushes_review_sync_job(): void
    {
        Queue::fake();

        $location = Location::has('externalLocationIdentities')->first();
        if (! $location) {
            $this->markTestSkipped('No tenant 2 location found.');
        }

        Cache::flush();
        $svc = app(LocationInitialSetupSyncService::class);
        $result = $svc->dispatch($location);

        $this->assertTrue($result['started']);
        $this->assertGreaterThan(0, $result['dispatched']);

        Queue::assertPushed(DataForSeoReviewSyncJob::class);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class);

        Cache::flush();
    }

    public function test_duplicate_dispatch_is_skipped(): void
    {
        Queue::fake();

        $location = Location::has('externalLocationIdentities')->first();
        if (! $location) {
            $this->markTestSkipped('No tenant 2 location found.');
        }

        Cache::flush();
        $svc = app(LocationInitialSetupSyncService::class);

        // First dispatch
        $result1 = $svc->dispatch($location);
        $this->assertGreaterThan(0, $result1['dispatched']);

        Queue::assertPushed(DataForSeoReviewSyncJob::class, 1);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class, 1);

        // Second dispatch — should be skipped due to cache lock
        $result2 = $svc->dispatch($location);
        $this->assertEquals(0, $result2['dispatched']);
        $this->assertGreaterThan(0, $result2['duplicate_skipped']);

        // No additional jobs pushed
        Queue::assertPushed(DataForSeoReviewSyncJob::class, 1);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class, 1);

        Cache::flush();
    }

    public function test_command_dry_run_dispatches_nothing(): void
    {
        Queue::fake();

        $this->artisan('greplio:location-initial-setup-sync', [
            '--tenant' => 2,
            '--dry-run' => true,
        ])->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_no_google_write_jobs_dispatched(): void
    {
        Queue::fake();

        $location = Location::has('externalLocationIdentities')->first();
        if (! $location) {
            $this->markTestSkipped('No tenant 2 location found.');
        }

        Cache::flush();
        $svc = app(LocationInitialSetupSyncService::class);
        $svc->dispatch($location);

        // Verify only read-only sync jobs are dispatched
        Queue::assertPushed(DataForSeoReviewSyncJob::class);
        Queue::assertPushed(DataForSeoBusinessProfileSyncJob::class);

        // No Google write/publish jobs
        $allPushed = Queue::pushedJobs();
        foreach ($allPushed as $jobClass => $jobs) {
            $this->assertStringNotContainsStringIgnoringCase('publish', $jobClass);
            $this->assertStringNotContainsStringIgnoringCase('write', $jobClass);
            $this->assertStringNotContainsStringIgnoringCase('post', $jobClass);
        }

        Cache::flush();
    }
}
