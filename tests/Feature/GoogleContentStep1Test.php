<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\Pages\ListLocationContentIdeas;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use ReflectionClass;

class GoogleContentStep1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_ideas_and_sources_index_boots(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch every Sunday.',
        ]);

        Livewire::test(ListLocationContentIdeas::class)
            ->assertOk()
            ->assertSee('Content Sources')
            ->assertSee('Sunday brunch every Sunday.');
    }

    public function test_correct_filament_action_class_is_used(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationContentIdeaResource::class))->getFileName());

        $this->assertStringNotContainsString('Filament\Tables\Actions\Action', $source);
        $this->assertStringContainsString('use Filament\Actions\Action;', $source);
    }

    public function test_source_can_be_created_with_type(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $idea = LocationContentIdea::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Same-day emergency appointments, Monday-Friday, call first.',
            'source_type' => 'service',
        ]);

        $this->assertSame('service', $idea->fresh()->source_type);
    }

    public function test_source_types_are_generic_and_lightweight(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationContentIdeaResource::class))->getFileName());

        $this->assertStringContainsString("'business_information' => __('Business information')", $source);
        $this->assertStringContainsString("'service' => __('Service')", $source);
        $this->assertStringContainsString("'product' => __('Product')", $source);
        $this->assertStringContainsString("'offer' => __('Offer')", $source);
        $this->assertStringContainsString("'event' => __('Event')", $source);
        $this->assertStringContainsString("'update_news' => __('Update / News')", $source);
        $this->assertStringContainsString("'content_idea' => __('Content idea')", $source);
        $this->assertStringContainsString("'other' => __('Other')", $source);
        $this->assertStringNotContainsString('Repeater::make', $source);
    }

    public function test_location_is_required(): void
    {
        $this->expectException(QueryException::class);

        LocationContentIdea::query()->create([
            'tenant_id' => 1,
            'content' => 'No location source.',
        ]);
    }

    public function test_multiple_photos_still_work(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $idea->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('idea_photos');
        $idea->addMedia(UploadedFile::fake()->image('b.png'))->toMediaCollection('idea_photos');
        $idea->addMedia(UploadedFile::fake()->image('c.webp'))->toMediaCollection('idea_photos');

        $this->assertCount(3, $idea->fresh()->getMedia('idea_photos'));
    }

    public function test_active_window_and_expired_state(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $active = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'active_from' => now()->subDay(),
            'active_until' => now()->addMonth(),
        ]);
        $expired = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'active_until' => now()->subDay(),
        ]);

        $this->assertFalse($active->fresh()->isExpired());
        $this->assertSame('available', $active->fresh()->displayStatus());
        $this->assertTrue($expired->fresh()->isExpired());
        $this->assertSame('expired', $expired->fresh()->displayStatus());
    }

    public function test_use_soon_state(): void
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

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $tenantB = $this->createTenant();

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
        ]);

        $this->assertSame(0, LocationContentIdea::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_create_google_post_handoff_passes_idea_id(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $createUrl = GooglePostResource::getUrl('create', [], true, 'dashboard', $tenant).'?idea_id='.$idea->id;

        $this->assertStringContainsString('google-posts/create', $createUrl);
        $this->assertStringContainsString('idea_id='.$idea->id, $createUrl);

        $source = file_get_contents((new ReflectionClass(LocationContentIdeaResource::class))->getFileName());
        $this->assertStringContainsString("GooglePostResource::getUrl('create').'?idea_id='", $source);
    }

    public function test_existing_business_facts_stay_accessible_without_duplication(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $plan = LocationGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'planned_services' => ['Private events'],
        ]);

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        /*
         * The shared test database keeps rows from earlier classes, so the
         * "no duplication" check is scoped to this location.
         */
        $plans = LocationGrowthPlan::query()->where('location_id', $location->id)->get();

        $this->assertCount(1, $plans);
        $this->assertSame($plan->id, $plans->first()->id);
        $this->assertSame(['Private events'], $plan->fresh()->planned_services);
    }

    public function test_business_facts_hidden_but_ideas_visible(): void
    {
        $this->assertFalse(LocationGrowthPlanResource::shouldRegisterNavigation());
        /*
         * Step 29A — Content sources stay behind Google Posts, and the primary
         * content surface is the Content Ideas page.
         */
        $this->assertFalse(LocationContentIdeaResource::shouldRegisterNavigation());
        $this->assertTrue(ContentIdeas::shouldRegisterNavigation());
    }

    public function test_google_posts_index_boots_with_no_image_records(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'No Image Post Location']);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'suggested_post_text' => 'Text-only post, no image attached.',
            'post_image_url' => null,
            'post_image_path' => null,
            'generated_image_path' => null,
        ]);

        $html = Livewire::test(ListGooglePosts::class)
            ->assertOk()
            ->html();

        $this->assertStringContainsString('No Image Post Location', $html);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }
}
