<?php

namespace Tests\Feature;

use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Services\ManagedLocationEntitlementService;
use App\Services\MonthlyManager\MonthlyGrowthFocusService;
use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use Illuminate\Support\Str;

class MonthlyManagerServiceTest extends FeatureTest
{
    public function test_monthly_focus_selects_highest_scoring_eligible_opportunity(): void
    {
        $location = $this->connectedLocation();
        $this->opportunity($location, 'water_heater_repair', 82);
        $this->opportunity($location, 'drain_cleaning', 61);

        $focus = app(MonthlyGrowthFocusService::class)->focus($location);

        $this->assertFalse($focus['no_action']);
        $this->assertSame('water_heater_repair', $focus['selected']['opportunity_key']);
    }

    public function test_monthly_focus_respects_declined_services(): void
    {
        $location = $this->connectedLocation();
        $opportunity = $this->opportunity($location, 'water_heater_repair', 82);
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'test-business',
            'subject_type' => 'offering',
            'subject_key' => 'water_heater_repair',
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);

        $focus = app(MonthlyGrowthFocusService::class)->focus($location);

        $this->assertTrue($focus['no_action']);
        $this->assertNotSame($opportunity->getKey(), $focus['selected']['opportunity_key'] ?? null);
    }

    public function test_monthly_report_is_period_bound(): void
    {
        $location = $this->connectedLocation();

        $report = app(MonthlyPerformanceReportService::class)->report($location, now());

        $this->assertSame(0, $report['work_performed']['verified_external']);
        $this->assertSame(now()->startOfMonth()->toIso8601String(), $report['period']['start']);
    }

    public function test_entitlement_requires_active_subscription_and_quantity(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Unsubscribed Business',
            'google_connection_status' => 'connected',
        ]);

        $this->assertFalse(app(ManagedLocationEntitlementService::class)->isEntitled($location));
    }

    private function opportunity(Location $location, string $key, float $score): GrowthOpportunity
    {
        return GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_key' => 'test-business',
            'opportunity_key' => $key,
            'type' => 'service_visibility',
            'offering' => $key,
            'title' => ucwords(str_replace('_', ' ', $key)),
            'summary' => 'A retained growth opportunity for '.$key.'.',
            'evidence' => ['source' => 'retained-qa'],
            'score' => $score,
            'score_breakdown' => ['demand' => $score],
            'confidence' => 80,
            'priority' => 'high',
            'evidence_fingerprint' => 'evidence-'.$key,
            'recommended_improvement' => 'Add the confirmed service to the profile.',
            'future_action' => ['measure' => 'repeat_geo_scan'],
            'lifecycle_state' => 'ready',
            'detected_at' => now(),
        ]);
    }

    private function connectedLocation(): Location
    {
        $tenant = $this->createTenant();

        return Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
    }
}
