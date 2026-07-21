<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class GreplioMonitoringHealthTest extends FeatureTest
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

    public function test_health_command_is_read_only_no_external_api_calls(): void
    {
        $this->artisan('greplio:monitoring-health --json');

        Bus::assertNothingDispatched();
    }

    public function test_health_command_reports_fresh_data_as_not_stale(): void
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

        $this->artisan('greplio:monitoring-health --max-review-age-hours=2 --max-profile-age-hours=2 --json')
            ->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    public function test_health_command_reports_old_data_as_stale(): void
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
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        $this->artisan('greplio:monitoring-health --max-review-age-hours=48 --max-profile-age-hours=48 --json')
            ->assertFailed();
    }

    public function test_health_command_returns_failure_exit_code_when_stale(): void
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
            'created_at' => now()->subDays(5),
        ]);

        $this->artisan('greplio:monitoring-health --max-review-age-hours=1 --json')
            ->assertFailed();
    }

    public function test_health_command_returns_success_exit_code_when_fresh(): void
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
            'created_at' => now()->subMinutes(5),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subMinutes(5),
        ]);

        $this->artisan('greplio:monitoring-health --json')
            ->assertSuccessful();
    }

    public function test_health_command_filters_by_tenant(): void
    {
        $tenant1 = $this->createTenant();
        $tenant2 = $this->createTenant();

        $location1 = Location::factory()->create([
            'tenant_id' => $tenant1->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $location2 = Location::factory()->create([
            'tenant_id' => $tenant2->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $this->googleIdentity($location1);
        $this->googleIdentity($location2);

        Review::factory()->create([
            'tenant_id' => $tenant1->id,
            'location_id' => $location1->id,
            'created_at' => now()->subHour(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant1->id,
            'location_id' => $location1->id,
            'created_at' => now()->subHour(),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant2->id,
            'location_id' => $location2->id,
            'created_at' => now()->subDays(10),
        ]);

        // Tenant 1 should have fresh data, tenant 2 stale
        $this->artisan('greplio:monitoring-health --tenant='.$tenant1->id.' --max-review-age-hours=48 --json')
            ->assertSuccessful();
    }

    public function test_health_command_shows_tenants_and_locations_counts(): void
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
            'created_at' => now()->subMinutes(5),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subMinutes(5),
        ]);

        $this->artisan('greplio:monitoring-health --json')
            ->assertSuccessful();
    }

    private function googleIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJHealth'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJHealth'.$location->id,
            'place_id' => 'ChIJHealth'.$location->id,
            'cid' => '20000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);
    }
}
