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

        $exitCode = Artisan::call('greplio:advanced-monitoring-health --max-review-age-hours=2 --max-profile-age-hours=2 --max-policy-cache-age-hours=999999 --json');
        $output = Artisan::output();
        $json = json_decode($output, true);

        $this->assertIsArray($json);
        $this->assertFalse($json['review_import_health']['stale']);
        $this->assertFalse($json['profile_data_health']['stale']);
        Bus::assertNothingDispatched();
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

    public function test_health_json_output_has_all_five_sections(): void
    {
        Artisan::call('greplio:advanced-monitoring-health --json');
        $json = json_decode(Artisan::output(), true);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('review_import_health', $json);
        $this->assertArrayHasKey('profile_data_health', $json);
        $this->assertArrayHasKey('live_check_health', $json);
        $this->assertArrayHasKey('policy_cache_health', $json);
        $this->assertArrayHasKey('queue_health', $json);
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
