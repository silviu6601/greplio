<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 24H.4 — Growth tidy-up.
 *
 * 1. Ideas & Sources is contextual inside Google Posts → Sources.
 * 2. One row, one owner: a suggestion that has been prepared into a post
 *    leaves the Suggestions opportunity queue and is owned by Google Posts.
 */
class GreplioGrowthOwnershipStep24H4Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_ideas_and_sources_leaves_primary_navigation_but_stays_routable(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->act($tenant, $admin);

        $this->assertFalse(LocationContentIdeaResource::shouldRegisterNavigation());
        $this->assertSame('Growth', LocationContentIdeaResource::getNavigationGroup());
        // Step 29A — the contextual surface is now "Content sources".
        $this->assertSame('Content sources', LocationContentIdeaResource::getNavigationLabel());

        $this->get(LocationContentIdeaResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
    }

    public function test_google_posts_exposes_a_contextual_sources_action(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/GooglePosts/Pages/ListGooglePosts.php'));

        $this->assertStringContainsString("Action::make('sources')", $source);
        $this->assertStringContainsString('LocationContentIdeaResource::getUrl', $source);

        [$tenant, $admin] = $this->tenantWithLocation();
        $this->act($tenant, $admin);

        $this->get(ListGooglePosts::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Content sources');
    }

    public function test_prepared_suggestions_leave_the_opportunity_queue(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->act($tenant, $admin);

        $fresh = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'status' => 'suggested',
            'metadata' => ['source' => 'test'],
        ]);

        $prepared = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'status' => 'suggested',
            'metadata' => ['prepared_as_post_id' => 123],
        ]);

        $ids = LocationSeoSuggestionResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($fresh->id, $ids, 'A fresh opportunity must stay in Suggestions.');
        $this->assertNotContains($prepared->id, $ids, 'A prepared opportunity must be owned by Google Posts.');
    }

    public function test_the_suggestions_query_enforces_the_ownership_rule(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php'));

        $this->assertStringContainsString("whereNull('metadata->prepared_as_post_id')", $source);
    }

    public function test_creating_a_post_from_a_suggestion_marks_the_source_as_prepared(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/GooglePosts/Pages/CreateGooglePost.php'));

        $this->assertStringContainsString("'prepared_as_post_id'", $source);
        $this->assertStringContainsString('post_source_record_id', $source);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function tenantWithLocation(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        return [$tenant, $admin, $location];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
