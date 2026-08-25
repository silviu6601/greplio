<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use Illuminate\Http\UploadedFile;

class GoogleContentStudioIdeaTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_customer_creates_free_form_idea_with_location_required(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $idea = LocationContentIdea::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.',
        ]);

        $this->assertSame($tenant->id, $idea->tenant_id);
        $this->assertSame($location->id, $idea->location_id);
        $this->assertSame('available', $idea->status);
        $this->assertSame('normal', $idea->priority);
    }

    public function test_idea_requires_location(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        LocationContentIdea::query()->create([
            'tenant_id' => 1,
            'content' => 'No location idea',
        ]);
    }

    public function test_multiple_photos_can_be_attached(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $idea->addMedia(UploadedFile::fake()->image('food1.jpg'))->toMediaCollection('idea_photos');
        $idea->addMedia(UploadedFile::fake()->image('food2.png'))->toMediaCollection('idea_photos');
        $idea->addMedia(UploadedFile::fake()->image('food3.webp'))->toMediaCollection('idea_photos');

        $this->assertCount(3, $idea->fresh()->getMedia('idea_photos'));
        $this->assertNotNull($idea->getFirstMediaUrl('idea_photos'));
    }

    public function test_expired_idea_is_detected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'active_until' => now()->subDay(),
        ]);

        $this->assertTrue($idea->isExpired());
        $this->assertSame('expired', $idea->displayStatus());
    }

    public function test_use_soon_priority_is_preserved(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'priority' => LocationContentIdea::PRIORITY_USE_SOON,
        ]);

        $this->assertSame(LocationContentIdea::PRIORITY_USE_SOON, $idea->fresh()->priority);
    }

    public function test_tenant_isolation_for_ideas(): void
    {
        $tenantA = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $tenantB = $this->createTenant();

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'content' => 'Tenant A secret idea',
        ]);

        $this->assertSame(0, LocationContentIdea::query()->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(1, LocationContentIdea::query()->where('tenant_id', $tenantA->id)->count());
    }

    public function test_existing_growth_plan_guardrails_remain_usable(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $plan = LocationGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'planned_services' => ['Private events', 'Rooftop dining'],
            'planned_offers' => ['Weekday lunch special'],
            'active_until' => now()->addMonth(),
        ]);

        $this->assertSame(['Private events', 'Rooftop dining'], $plan->planned_services);
        $this->assertSame(['Weekday lunch special'], $plan->planned_offers);
        $this->assertNotNull($plan->active_until);
    }
}
