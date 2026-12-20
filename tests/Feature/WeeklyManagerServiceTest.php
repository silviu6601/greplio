<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Models\ProfileSnapshot;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Support\Str;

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

    public function test_due_provider_operations_are_recorded_and_deferred_when_refresh_is_disabled(): void
    {
        config()->set('weekly_manager.provider_refresh_enabled', false);
        $location = $this->connectedLocation();

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $operations = collect($cycle->activity['operations']);
        $reviews = $operations->firstWhere('key', 'reviews_refreshed');

        $this->assertNotNull($reviews);
        $this->assertSame('deferred', $reviews['status']);
        $this->assertSame(0, $cycle->activity['provider_calls']);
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

    public function test_simulated_and_pending_work_are_not_reported_as_verified(): void
    {
        $location = $this->connectedLocation();
        BusinessAction::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'registry_key' => 'update_service_list',
            'status' => 'applied_verified',
            'execution_status' => 'applied_verified_simulated',
            'title' => 'Add Water Heater Repair',
            'dedupe_key' => 'sim-'.uniqid(),
            'proposed_value' => [],
            'current_value' => [],
            'executed_at' => now(),
        ]);
        BusinessAction::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'registry_key' => 'update_service_list',
            'status' => 'submitted_awaiting_google_review',
            'execution_status' => 'submitted_awaiting_google_review',
            'title' => 'Add Drain Cleaning',
            'dedupe_key' => 'pending-'.uniqid(),
            'proposed_value' => [],
            'current_value' => [],
            'executed_at' => now(),
        ]);

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertSame(0, $cycle->summary['verified_external_this_week']);
        $this->assertSame(1, $cycle->summary['verified_simulated_this_week']);
        $this->assertSame(1, $cycle->summary['submitted_pending_this_week']);
        $this->assertSame(0, $cycle->summary['completed_actions_this_week']);
    }

    public function test_old_verified_work_is_not_reported_as_this_weeks_work(): void
    {
        $location = $this->connectedLocation();
        BusinessAction::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'registry_key' => 'update_service_list',
            'status' => 'applied_verified',
            'execution_status' => 'applied_verified',
            'title' => 'Add AC Repair',
            'dedupe_key' => 'old-'.uniqid(),
            'proposed_value' => [],
            'current_value' => [],
            'verified_at' => now()->subWeeks(2),
        ]);

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertSame(0, $cycle->summary['verified_external_this_week']);
        $this->assertSame(0, $cycle->summary['completed_actions_this_week']);
    }

    public function test_actionable_guard_finding_is_attention_not_quiet(): void
    {
        $location = $this->connectedLocation();
        ProfileGuardScan::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'status' => 'completed',
            'risk_level' => 'medium',
            'summary' => 'One item to review',
            'findings' => [[
                'type' => 'phone_format',
                'severity' => 'medium',
                'field' => 'primary_phone',
                'title' => 'Primary phone format needs review',
                'evidence' => ['not E.164'],
                'recommended_action' => 'Confirm the business phone.',
                'requires_customer_input' => true,
                'evidence_keys' => ['authorized_profile.primary_phone'],
            ]],
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertFalse($cycle->summary['quiet']);
        $this->assertSame(1, $cycle->summary['unresolved_guard_findings']);
    }

    public function test_missing_profile_data_is_incomplete_not_quiet(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'No Data Business',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        $cycle = app(WeeklyManagerService::class)->run($location, 'manual');

        $this->assertFalse($cycle->summary['quiet']);
        $this->assertTrue($cycle->summary['incomplete_data']);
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
