<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Interval;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\ManagedLocationEntitlementService;
use App\Services\MonthlyManager\MonthlyGrowthFocusService;
use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use Illuminate\Support\Carbon;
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

        $this->assertSame(0, $report['work_performed']['period_events']['verified_external']);
        $this->assertSame(now()->startOfMonth()->toIso8601String(), $report['period']['start']);
    }

    public function test_monthly_report_attributes_events_to_their_own_period(): void
    {
        $location = $this->connectedLocation();
        $january = Carbon::create(2026, 1, 1);
        $february = Carbon::create(2026, 2, 1);

        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
        ]);
        $action = BusinessAction::factory()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_growth_plan_id' => $plan->getKey(),
            'title' => 'Prepared in January',
            'status' => 'prepared',
            'execution_status' => 'applied_verified',
            'authorized_at' => $january->copy()->addDays(3),
            'verified_at' => $february->copy()->addDays(2),
        ]);
        $action->created_at = $january->copy()->addDays(2);
        $action->save();

        $januaryReport = app(MonthlyPerformanceReportService::class)->report($location, $january);
        $februaryReport = app(MonthlyPerformanceReportService::class)->report($location, $february);

        $this->assertSame(1, $januaryReport['work_performed']['period_events']['prepared']);
        $this->assertSame(1, $januaryReport['work_performed']['period_events']['approved']);
        $this->assertSame(0, $januaryReport['work_performed']['period_events']['verified_external']);
        $this->assertSame(1, $februaryReport['work_performed']['period_events']['verified_external']);
        $this->assertSame(0, $februaryReport['work_performed']['period_events']['prepared']);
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

    public function test_unrelated_subscription_does_not_grant_entitlement(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Managed Business',
            'google_connection_status' => 'connected',
        ]);
        $this->subscription($tenant, 'another-product', 5);

        $this->assertFalse(app(ManagedLocationEntitlementService::class)->isEntitled($location));
    }

    public function test_zero_quantity_grants_zero_paid_locations(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Managed Business',
            'google_connection_status' => 'connected',
        ]);
        $this->subscription($tenant, 'greplio-ai-manager', 0);

        $this->assertFalse(app(ManagedLocationEntitlementService::class)->isEntitled($location));
    }

    public function test_matching_subscription_grants_exact_quantity_of_locations(): void
    {
        $tenant = $this->createTenant();
        $first = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'First Managed Business',
            'google_connection_status' => 'connected',
        ]);
        $second = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Second Managed Business',
            'google_connection_status' => 'connected',
        ]);
        $this->subscription($tenant, 'greplio-ai-manager', 1);

        $this->assertTrue(app(ManagedLocationEntitlementService::class)->isEntitled($first));
        $this->assertFalse(app(ManagedLocationEntitlementService::class)->isEntitled($second));
    }

    private function subscription(Tenant $tenant, string $productSlug, int $quantity): Subscription
    {
        $product = Product::query()->firstOrCreate(['slug' => $productSlug], [
            'name' => 'Greplio AI Manager',
            'description' => 'Managed local growth.',
            'features' => [],
        ]);
        $plan = Plan::query()->firstOrCreate(['slug' => 'plan-'.$productSlug], [
            'name' => 'Greplio AI Manager',
            'description' => 'Monthly managed growth.',
            'product_id' => $product->getKey(),
            'interval_id' => Interval::where('slug', 'month')->firstOrFail()->id,
            'interval_count' => 1,
            'has_trial' => false,
            'is_active' => true,
        ]);
        $user = $this->createUser($tenant);

        return Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'tenant_id' => $tenant->getKey(),
            'quantity' => $quantity,
            'status' => 'active',
            'ends_at' => now()->addDays(30),
        ]);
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
