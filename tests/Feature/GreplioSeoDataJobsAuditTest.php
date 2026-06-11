<?php

namespace Tests\Feature;

use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\LocationSeoEventOpportunityService;
use App\Services\Greplio\LocationSeoSnapshotService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;

class GreplioSeoDataJobsAuditTest extends FeatureTest
{
    public function test_seo_job_preserves_tenant_location_context(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $job = new SyncLocationSeoDataJob($tenant->id, $location->id, ['trigger' => 'test']);

        $this->assertSame($tenant->id, $job->tenantId);
        $this->assertSame($location->id, $job->locationId);
        $this->assertSame('test', $job->options['trigger']);
    }

    public function test_seo_job_skips_stale_location_safely(): void
    {
        $service = Mockery::mock(LocationSeoSnapshotService::class);
        $service->shouldNotReceive('sync');
        $this->app->instance(LocationSeoSnapshotService::class, $service);

        (new SyncLocationSeoDataJob(999, 999))->handle($service);

        $this->assertTrue(true);
    }

    public function test_existing_pending_task_prevents_duplicate_business_updates_task_submission(): void
    {
        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id, 'cid' => '2758874712241637663']);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source_type' => 'business_updates',
            'task_id' => 'existing-updates-task',
            'status' => 'pending',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_updates/task_get/existing-updates-task' => Http::response([
                'status_code' => 20000,
                'tasks' => [['status_code' => 20000, 'result' => [['items' => []]]]],
            ]),
        ]);

        (new SyncLocationSeoDataJob($tenant->id, $location->id))->handle(app(LocationSeoSnapshotService::class));

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'task_post'));
    }

    public function test_missing_dataforseo_credentials_do_not_crash_event_job(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin']);

        (new DiscoverLocationSeoEventsJob($tenant->id, $location->id))->handle(app(LocationSeoEventOpportunityService::class));

        $this->assertTrue(LocationSeoEventOpportunity::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->exists());
    }

    public function test_job_failure_log_does_not_include_provider_secret(): void
    {
        Log::spy();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $service = Mockery::mock(LocationSeoSnapshotService::class);
        $service->shouldReceive('sync')->once()->andThrow(new RuntimeException('secret-password leaked'));

        try {
            (new SyncLocationSeoDataJob($tenant->id, $location->id))->handle($service);
            $this->fail('Expected job exception.');
        } catch (RuntimeException) {
            //
        }

        Log::shouldHaveReceived('warning')->with('location_seo.snapshot_job.failed', Mockery::on(
            fn (array $context): bool => ($context['message'] ?? null) === 'Location SEO snapshot job failed.'
                && ! str_contains(json_encode($context), 'secret-password')
        ));
    }

    public function test_failed_jobs_audit_can_include_seo_data_summary(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => 'failed',
            'error_message' => 'Provider failed safely.',
        ]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider' => 'dataforseo',
            'status' => 'pending',
            'updated_at' => now()->subHour(),
        ]);

        $exitCode = Artisan::call('greplio:failed-jobs-audit', [
            '--include-seo-data' => true,
            '--json' => true,
        ]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exitCode);
        $this->assertArrayHasKey('seo_data', $payload);
        $this->assertGreaterThanOrEqual(1, $payload['seo_data']['stale_pending_tasks']);
        $this->assertGreaterThanOrEqual(1, $payload['seo_data']['failed_provider_calls']);
        $this->assertArrayHasKey('tables_affected_counts', $payload['seo_data']);
    }
}
