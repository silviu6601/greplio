<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Pages\GoogleContent;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\Pages\ListLocationContentIdeas;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GoogleContentSummaryService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GoogleContentStep2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_google_content_page_boots(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch source.',
        ]);

        Livewire::test(GoogleContent::class)
            ->assertOk()
            ->assertSee('Google Content')
            ->assertSee('available');
    }

    public function test_google_content_landing_is_hidden_from_navigation(): void
    {
        $this->assertFalse(GoogleContent::shouldRegisterNavigation());
        $this->assertSame('Google Content', GoogleContent::getNavigationLabel());
    }

    public function test_content_items_visible_in_their_navigation_groups(): void
    {
        // Step 29A — Content sources is contextual inside Google Posts, so it
        // keeps its label/group but not a primary nav entry.
        $this->assertFalse(LocationContentIdeaResource::shouldRegisterNavigation());
        $this->assertSame('Growth', LocationContentIdeaResource::getNavigationGroup());
        $this->assertSame('Content sources', LocationContentIdeaResource::getNavigationLabel());

        /*
         * Step 29A — Content Ideas replaced the Suggestions queue. The legacy
         * queue stays routable and returns to navigation only through the
         * rollback switch.
         */
        $this->assertTrue(ContentIdeas::shouldRegisterNavigation());
        $this->assertSame('Growth', ContentIdeas::getNavigationGroup());
        $this->assertSame('Content Ideas', ContentIdeas::getNavigationLabel());
        $this->assertFalse(LocationSeoSuggestionResource::shouldRegisterNavigation());

        $this->assertTrue(GooglePostResource::shouldRegisterNavigation());
        $this->assertSame('Growth', GooglePostResource::getNavigationGroup());
        $this->assertSame('Google Posts', GooglePostResource::getNavigationLabel());

        $this->assertFalse(LocationGrowthPlanResource::shouldRegisterNavigation());
        $this->assertFalse(LocationSeoEventPostResource::shouldRegisterNavigation());
    }

    public function test_qr_and_review_requests_remain_visible(): void
    {
        $this->assertTrue(ReviewRequestAssetResource::shouldRegisterNavigation());
        $this->assertTrue(ReviewRequestCampaignResource::shouldRegisterNavigation());
    }

    public function test_compatibility_landing_still_links_to_sources_suggestions_posts(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $html = Livewire::test(GoogleContent::class)->html();

        $this->assertStringContainsString('location-content-ideas', $html);
        // Step 29A — the landing page now points at Content Ideas.
        $this->assertStringContainsString('content-ideas', $html);
        $this->assertStringNotContainsString('location-seo-suggestions', $html);
        $this->assertStringContainsString('google-posts', $html);
        $this->assertStringContainsString('location-content-ideas/create', $html);
        $this->assertStringContainsString('google-posts/create', $html);
        $this->assertStringContainsString('location-growth-plans', $html);
    }

    public function test_sources_page_has_no_duplicate_header_navigation(): void
    {
        foreach ([
            ListLocationContentIdeas::class,
            ListLocationSeoSuggestions::class,
            ListGooglePosts::class,
        ] as $pageClass) {
            $source = file_get_contents((new \ReflectionClass($pageClass))->getFileName());
            $this->assertStringNotContainsString('googleContentSubNavigation', $source);
        }

        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        Livewire::test(ListLocationContentIdeas::class)->assertOk();
    }

    public function test_direct_urls_still_work(): void
    {
        $routes = app('router')->getRoutes();

        foreach ([
            'filament.dashboard.resources.location-content-ideas.index',
            'filament.dashboard.resources.location-seo-suggestions.index',
            'filament.dashboard.resources.google-posts.index',
            'filament.dashboard.resources.location-growth-plans.index',
            'filament.dashboard.resources.location-seo-event-posts.index',
        ] as $name) {
            $this->assertTrue($routes->hasNamedRoute($name), "Missing route {$name}");
        }
    }

    public function test_summary_counts_are_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $userA = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'priority' => LocationContentIdea::PRIORITY_USE_SOON,
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
        ]);

        $tenantB = $this->createTenant();
        $userB = $this->createUser($tenantB, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationB->id,
        ]);

        $summaryA = app(GoogleContentSummaryService::class)->summary($tenantA, $userA);
        $summaryB = app(GoogleContentSummaryService::class)->summary($tenantB, $userB);

        $this->assertSame(1, $summaryA['sources']['available']);
        $this->assertSame(1, $summaryA['sources']['use_soon']);
        $this->assertSame(1, $summaryA['suggestions']['best']);
        $this->assertSame(0, $summaryB['suggestions']['best']);
        $this->assertSame(1, $summaryB['sources']['available']);
    }

    public function test_location_limited_user_counts_are_scoped(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);
        $visible = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible Location']);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden Location']);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
            'assignment_role' => 'location_manager',
        ]);

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
        ]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $hidden->id,
        ]);

        $summary = app(GoogleContentSummaryService::class)->summary($tenant, $user);

        $this->assertSame(1, $summary['sources']['available']);
    }

    public function test_landing_page_performs_no_provider_calls(): void
    {
        Http::preventStrayRequests();
        [$tenant, $user] = $this->dashboardActor();

        Livewire::test(GoogleContent::class)->assertOk();

        $this->assertEmpty(Http::recorded());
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
