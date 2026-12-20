<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\WeeklyManager\WeeklyManagerService;

class WeeklyManagerServiceTest extends FeatureTest
{
    public function test_healthy_location_produces_a_quiet_cycle_without_provider_calls(): void
    {
        $location = $this->connectedLocation();

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertSame('completed', $cycle->status);
        $this->assertTrue($cycle->summary['quiet']);
        $this->assertSame(0, $cycle->activity['provider_calls']);
        $this->assertEquals(0.0, $cycle->activity['cost_usd']);
    }

    public function test_recent_manual_cycle_is_not_duplicated(): void
    {
        $location = $this->connectedLocation();

        $first = app(WeeklyManagerService::class)->run($location, 'manual');
        $second = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, $location->weeklyManagerCycles()->where('trigger', 'manual')->count());
    }

    public function test_open_decisions_are_reported_in_the_weekly_summary(): void
    {
        $location = $this->connectedLocation();
        BusinessAction::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'registry_key' => 'update_service_list',
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'title' => 'Add Water Heater Repair',
            'dedupe_key' => 'weekly-test-'.uniqid(),
            'proposed_value' => [],
            'current_value' => [],
        ]);

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertFalse($cycle->summary['quiet']);
        $this->assertSame(1, $cycle->summary['awaiting_approval']);
    }

    private function connectedLocation(): Location
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Radiant Plumbing'],
        ]);

        return $location;
    }
}
