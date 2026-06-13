<?php

namespace Tests\Feature;

use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\Location;
use Illuminate\Support\Facades\Bus;

class GreplioDataForSeoQueueReadinessTest extends FeatureTest
{
    public function test_scheduled_dataforseo_and_seo_commands_remain_registered(): void
    {
        $this->artisan('list greplio')
            ->expectsOutputToContain('greplio:monitor-daily')
            ->expectsOutputToContain('greplio:check-dataforseo-review-tasks')
            ->expectsOutputToContain('greplio:check-dataforseo-business-profile-tasks')
            ->expectsOutputToContain('greplio:sync-location-seo-data')
            ->expectsOutputToContain('greplio:discover-location-seo-events')
            ->expectsOutputToContain('greplio:generate-location-seo-suggestions')
            ->assertSuccessful();
    }

    public function test_location_seo_commands_dispatch_per_location_jobs(): void
    {
        Bus::fake();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $this->artisan('greplio:sync-location-seo-data --tenant-id='.$tenant->id)
            ->expectsOutputToContain('jobs_dispatched')
            ->assertExitCode(0);
        $this->artisan('greplio:discover-location-seo-events --tenant-id='.$tenant->id)
            ->expectsOutputToContain('jobs_dispatched')
            ->assertExitCode(0);
        $this->artisan('greplio:generate-location-seo-suggestions --tenant-id='.$tenant->id.' --provider=rule_based')
            ->expectsOutputToContain('jobs_dispatched=1')
            ->assertExitCode(0);

        Bus::assertDispatched(SyncLocationSeoDataJob::class, fn (SyncLocationSeoDataJob $job): bool => $job->tenantId === $tenant->id && $job->locationId === $location->id);
        Bus::assertDispatched(DiscoverLocationSeoEventsJob::class, fn (DiscoverLocationSeoEventsJob $job): bool => $job->tenantId === $tenant->id && $job->locationId === $location->id);
        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->tenantId === $tenant->id && $job->locationId === $location->id);
    }

    public function test_horizon_config_watches_dataforseo_and_seo_queues(): void
    {
        $queues = config('horizon.defaults.supervisor-1.queue');

        $this->assertContains('default', $queues);
        $this->assertContains('dataforseo', $queues);
        $this->assertContains('seo', $queues);
        $this->assertSame('dataforseo', (new DataForSeoReviewSyncJob(1))->queue);
        $this->assertSame('dataforseo', (new DataForSeoBusinessProfileSyncJob(1))->queue);
        $this->assertSame('default', (new BootstrapLocationMonitoringJob(1, 1))->queue);
        $this->assertSame('seo', (new SyncLocationSeoDataJob(1, 1))->queue);
    }

    public function test_queue_readiness_docs_explain_scheduler_and_horizon_responsibilities(): void
    {
        $doc = file_get_contents(base_path('docs/greplio-dataforseo-queue-readiness.md'));

        $this->assertStringContainsString('cron/systemd runs `php artisan schedule:run` every minute', $doc);
        $this->assertStringContainsString('Horizon processes `default`, `dataforseo`, and `seo` queues', $doc);
        $this->assertStringContainsString('No direct long-running provider work should live in cron', $doc);
        $this->assertStringContainsString('greplio:failed-jobs-audit --json', $doc);
        $this->assertStringContainsString('greplio:location-monitoring-audit --tenant=TENANT --location=LOCATION --json', $doc);
        $this->assertStringContainsString('Dashboard metrics do not add provider calls.', $doc);
        $this->assertStringContainsString('existing Business Profile snapshots for official Google rating/review count', $doc);
        $this->assertStringContainsString('Waiting for Business Profile sync', $doc);
    }
}
