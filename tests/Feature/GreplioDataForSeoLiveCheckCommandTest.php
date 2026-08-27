<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class GreplioDataForSeoLiveCheckCommandTest extends FeatureTest
{
    public function test_live_check_command_exists_with_description(): void
    {
        $command = Artisan::all()['greplio:dataforseo-live-check'] ?? null;

        $this->assertNotNull($command);
        $this->assertStringContainsString('DataForSEO', $command->getDescription());
    }

    public function test_dry_run_makes_no_http_calls_and_returns_json(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->tenantLocation();

        $exitCode = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $location->id,
            '--operation' => ['business_profile'],
            '--json' => true,
        ]);

        $payload = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['dry_run']);
        Http::assertNothingSent();
    }

    public function test_live_check_refuses_real_calls_without_execute_or_confirmation(): void
    {
        [$tenant, $location] = $this->tenantLocation();

        $withoutExecute = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $location->id,
            '--confirm-live-provider' => true,
        ]);

        $withoutConfirmation = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $location->id,
            '--execute' => true,
        ]);

        $this->assertSame(1, $withoutExecute);
        $this->assertSame(1, $withoutConfirmation);
    }

    public function test_live_check_requires_tenant_or_list_tenants_mode(): void
    {
        $exitCode = Artisan::call('greplio:dataforseo-live-check');

        $this->assertSame(1, $exitCode);

        $listExitCode = Artisan::call('greplio:dataforseo-live-check', [
            '--list-tenants' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $listExitCode);
        $this->assertArrayHasKey('tenants', json_decode(Artisan::output(), true));
    }

    public function test_live_check_validates_location_belongs_to_tenant(): void
    {
        $tenant = $this->createTenant();
        $otherLocation = Location::factory()->create();

        $exitCode = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $otherLocation->id,
        ]);

        $this->assertSame(1, $exitCode);
    }

    public function test_business_profile_execute_uses_fake_provider_and_stores_sync_run_without_secrets(): void
    {
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-live-task')),
        ]);

        [$tenant, $location] = $this->tenantLocation();

        $exitCode = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $location->id,
            '--operation' => ['business_profile'],
            '--execute' => true,
            '--confirm-live-provider' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('secret-login', $output);
        $this->assertStringNotContainsString('secret-password', $output);
        $this->assertDatabaseHas('business_profile_sync_runs', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-live-task',
        ]);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post');
    }

    public function test_provider_failure_is_persisted_and_sanitized(): void
    {
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response([
                'status_code' => 40000,
                'status_message' => 'Rejected secret-login secret-password provider-secret',
                'tasks' => [],
            ]),
        ]);

        [$tenant, $location] = $this->tenantLocation();

        $exitCode = Artisan::call('greplio:dataforseo-live-check', [
            '--tenant' => (string) $tenant->id,
            '--location' => (string) $location->id,
            '--operation' => ['business_profile'],
            '--execute' => true,
            '--confirm-live-provider' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        $syncRun = BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->firstOrFail();

        $this->assertSame(1, $exitCode);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertStringNotContainsString('secret-login', $output.$syncRun->error_message);
        $this->assertStringNotContainsString('secret-password', $output.$syncRun->error_message);
        $this->assertStringContainsString('[redacted]', $output.$syncRun->error_message);
    }

    public function test_seo_suggestions_retry_does_not_create_unsafe_duplicates(): void
    {
        config()->set('services.greplio.location_seo_provider', 'rule_based');
        config()->set('services.greplio.location_seo_event_intelligence_enabled', false);

        [$tenant, $location] = $this->tenantLocation();
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'categories' => ['Dental clinic'],
            'days_since_latest_post' => 45,
            'latest_post_at' => now()->subDays(45),
            'synced_at' => now(),
        ]);

        for ($i = 0; $i < 2; $i++) {
            Artisan::call('greplio:dataforseo-live-check', [
                '--tenant' => (string) $tenant->id,
                '--location' => (string) $location->id,
                '--operation' => ['seo_suggestions'],
                '--execute' => true,
                '--confirm-live-provider' => true,
            ]);
        }

        $this->assertSame(
            LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->distinct('input_hash')->count('input_hash'),
            LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count(),
        );
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_id_type' => 'cid',
            'external_id_value' => '2758874712241637663',
            'cid' => '2758874712241637663',
            'place_id' => null,
        ]);

        return [$tenant, $location];
    }

    /**
     * @return array<string, mixed>
     */
    private function taskPostResponse(string $taskId): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => $taskId,
                    'status_code' => 20100,
                    'status_message' => 'Task Created.',
                ],
            ],
        ];
    }
}
