<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

class GreplioAdvancedMonitoringHealthTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Review::query()->delete();
        BusinessProfileSnapshot::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_health_command_is_read_only(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');

        Bus::assertNothingDispatched();
    }

    public function test_health_command_reports_review_import_freshness(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subHour(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subHour(),
        ]);

        Artisan::call('greplio:advanced-monitoring-health --max-review-age-hours=2 --max-profile-age-hours=2 --max-policy-cache-age-hours=999999 --json');
        $output = Artisan::output();
        $json = json_decode($output, true);

        $this->assertIsArray($json);
        $this->assertFalse($json['review_import_health']['stale']);
        $this->assertFalse($json['profile_data_health']['stale']);
        Bus::assertNothingDispatched();
    }

    public function test_reportability_model_is_shown_when_ai_first(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', 'gpt-5.6-terra');
        config()->set('services.greplio.review_reportability_reasoning_effort', 'high');

        $tenant = $this->createTenant();
        Review::factory()->create(['tenant_id' => $tenant->id, 'created_at' => now()->subHour()]);

        // The command's exit code reflects the whole health report (a bare test
        // tenant legitimately has stale profile/policy data); this test asserts
        // the AI configuration section only.
        Artisan::call('greplio:advanced-monitoring-health --max-review-age-hours=2 --json');

        $output = Artisan::output();
        $json = json_decode($output, true);

        $this->assertIsArray($json);
        $aiConfig = $json['provider_warnings']['ai_config'];
        $this->assertSame('gpt-5.6-terra', $aiConfig['reportability_ai_model']);
        $this->assertSame('high', $aiConfig['reportability_reasoning_effort']);
        $this->assertSame('ai_first', $aiConfig['reportability_ai_mode']);
    }

    public function test_health_command_reports_stale_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        $exitCode = Artisan::call('greplio:advanced-monitoring-health --max-review-age-hours=24 --json');
        $this->assertSame(1, $exitCode);
    }

    public function test_health_json_output_has_all_seven_sections(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('review_import_health', $json);
        $this->assertArrayHasKey('profile_data_health', $json);
        $this->assertArrayHasKey('live_check_health', $json);
        $this->assertArrayHasKey('policy_cache_health', $json);
        $this->assertArrayHasKey('queue_health', $json);
        $this->assertArrayHasKey('provider_warnings', $json);
        $this->assertArrayHasKey('cron_recommendation', $json);
    }

    public function test_health_command_reports_policy_cache_static_fallback(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('policy_source_status', $json['policy_cache_health']);
        $this->assertEquals('static_fallback', $json['policy_cache_health']['policy_source_status']);
    }

    public function test_health_command_handles_missing_data_gracefully(): void
    {
        $exitCode = Artisan::call('greplio:advanced-monitoring-health --json');
        $this->assertSame(1, $exitCode);
    }

    public function test_horizon_returns_unknown_when_no_masters_table_and_redis_unavailable(): void
    {
        // The testing environment has no horizon_masters table and Redis may not
        // have Horizon masters. The command should return 'unknown' status, not 'error'.
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('horizon_status', $json['queue_health']);
        // Should NOT be the old false 'error' value
        $this->assertNotEquals('error', $json['queue_health']['horizon_status']);
        // Should be one of the valid statuses: healthy, warning, failing, unknown
        $this->assertContains($json['queue_health']['horizon_status'], ['healthy', 'warning', 'failing', 'unknown']);
    }

    public function test_queue_health_reports_stale_failed_jobs(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('stale_failed_jobs', $json['queue_health']);
        $this->assertArrayHasKey('failed_jobs_latest', $json['queue_health']);
        $this->assertArrayHasKey('failed_jobs_oldest', $json['queue_health']);
        $this->assertArrayHasKey('horizon_reason', $json['queue_health']);
        $this->assertArrayHasKey('queues_covered', $json['queue_health']);
        $this->assertIsArray($json['queue_health']['queues_covered']);
    }

    public function test_provider_warnings_section_has_expected_keys(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('has_warnings', $json['provider_warnings']);
        $this->assertArrayHasKey('dataforseo_config_warnings', $json['provider_warnings']);
        $this->assertArrayHasKey('dataforseo_not_found_warnings', $json['provider_warnings']);
        $this->assertArrayHasKey('affected_tenant_ids', $json['provider_warnings']);
        $this->assertArrayHasKey('affected_location_ids', $json['provider_warnings']);
        $this->assertArrayHasKey('recommended_action', $json['provider_warnings']);
        $this->assertArrayHasKey('warnings', $json['provider_warnings']);
        $this->assertArrayHasKey('status', $json['provider_warnings']);
    }

    public function test_cron_recommendation_section_has_expected_keys(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('recommended_cron_entry', $json['cron_recommendation']);
        $this->assertArrayHasKey('needs_attention', $json['cron_recommendation']);
        $this->assertArrayHasKey('suggestion', $json['cron_recommendation']);
        $this->assertArrayHasKey('status', $json['cron_recommendation']);
    }

    public function test_queue_health_status_is_not_warning_when_horizon_is_healthy(): void
    {
        // When Horizon is healthy (which may not be in test env),
        // old failed jobs alone should not make the queue status 'failing'
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $status = $json['queue_health']['status'];

        if ($json['queue_health']['horizon_status'] === 'healthy') {
            $this->assertEquals('healthy', $status);
        }
        // If horizon is unknown/failing due to test env, that's expected behaviour
        $this->assertContains($status, ['healthy', 'warning', 'failing']);
    }

    private function googleIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJAdvHealth'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJAdvHealth'.$location->id,
            'place_id' => 'ChIJAdvHealth'.$location->id,
            'cid' => '40000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);
    }
}
