<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessContentItem;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\WeeklyManagerCycle;
use Illuminate\Support\Str;

class ResetLocationResearchTest extends FeatureTest
{
    public function test_reset_clears_derived_research_for_one_location_and_preserves_facts_and_other_locations(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Reset me']);
        $other = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Keep me']);

        $fact = BusinessFact::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'key' => 'business_name', 'version' => 1]);
        BusinessAction::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        BusinessRequest::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        BusinessContentItem::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        $plan = BusinessGrowthPlan::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        BusinessAction::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'business_growth_plan_id' => $plan->id]);

        WeeklyManagerCycle::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'completed',
            'trigger' => 'manual',
            'period_key' => 'test-reset',
            'summary' => [],
            'activity' => [],
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_key' => 'business',
            'opportunity_key' => 'reset-me',
            'type' => 'profile_improvement',
            'title' => 'Reset me',
            'summary' => 'Synthetic opportunity.',
            'evidence' => [],
            'score' => 0,
            'score_breakdown' => [],
            'confidence' => 0,
            'priority' => 'low',
            'lifecycle_state' => 'detected',
            'detected_at' => now(),
        ]);

        // A control row in another location that must survive untouched.
        $otherFact = BusinessFact::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $other->id, 'key' => 'business_name', 'version' => 1]);
        BusinessAction::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $other->id]);

        $this->artisan('greplio:reset-location-research', ['location' => $location->id, '--force' => true])->assertSuccessful();

        $this->assertSame(0, GrowthOpportunity::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, BusinessAction::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, BusinessRequest::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, BusinessContentItem::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, BusinessGrowthPlan::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, WeeklyManagerCycle::query()->where('location_id', $location->id)->count());

        $this->assertTrue(BusinessFact::query()->whereKey($fact->id)->exists());
        $this->assertTrue(BusinessFact::query()->whereKey($otherFact->id)->exists());
        $this->assertSame(1, BusinessAction::query()->where('location_id', $other->id)->count());
    }
}
