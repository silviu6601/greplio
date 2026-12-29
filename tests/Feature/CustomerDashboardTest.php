<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\LocationContext;
use App\Services\OwnerAttention;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CustomerDashboardTest extends FeatureTest
{
    private const SCREENS = [
        'overview' => 'Where you can attract more customers', 'opportunities' => 'Growth Opportunities',
        'keywords' => 'Keyword Research', 'rankings' => 'Google Maps Rankings', 'competitors' => 'Competitor Intelligence',
        'business-profile' => 'Business Profile', 'categories' => 'Categories', 'services' => 'Services', 'products' => 'Products',
        'reviews' => 'Reviews', 'review-growth' => 'Get More Reviews', 'content' => 'Calendar', 'photos' => 'Photos',
        'guard' => 'Profile Protection', 'performance' => 'Customer actions', 'reports' => 'Weekly summaries',
    ];

    public function test_every_sidebar_feature_opens_for_the_selected_business(): void
    {
        [$tenant, $user, $location] = $this->workspace();

        foreach (self::SCREENS as $path => $text) {
            $this->actingAs($user)->get("/dashboard/{$tenant->uuid}/locations/{$location->id}/{$path}")
                ->assertOk()->assertSee($text);
        }

        $page = $this->get("/dashboard/{$tenant->uuid}/locations/{$location->id}/overview");
        foreach (['Keyword Research', 'Google Maps Rankings', 'Get More Reviews', 'Posts &amp; Calendar', 'Profile Protection', 'Businesses &amp; Locations', 'Add business'] as $label) {
            $page->assertSee($label, false);
        }
    }

    public function test_dashboard_opens_home_for_a_business_and_the_list_without_one(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $this->actingAs($user)->get('/dashboard')->assertRedirect("/dashboard/{$tenant->uuid}/locations/{$location->id}/overview");

        $empty = $this->createTenant();
        $newcomer = $this->createUser($empty);
        $this->actingAs($newcomer)->get('/dashboard')->assertRedirect("/dashboard/{$empty->uuid}/dashboard");
    }

    public function test_the_header_lists_what_waits_on_the_owner(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $url = "/dashboard/{$tenant->uuid}/locations/{$location->id}/overview";

        $this->actingAs($user)->get($url)->assertOk()->assertSee('Notifications')->assertSee('Nothing needs your decision right now.')
            ->assertSee('business-list', false)->assertSee('Competitor Intelligence');
    }

    public function test_waiting_items_include_open_protection_findings_and_only_for_managers(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $location->profileGuardScans()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'status' => 'completed', 'trigger_type' => 'manual', 'risk_level' => 'medium',
            'findings' => [['type' => 'phone', 'title' => 'Phone format'], ['type' => 'hours', 'title' => 'Hours']],
            'resolutions' => ['hours' => ['status' => 'dismissed']],
        ]);

        $this->actingAs($user);
        Filament::setTenant($tenant);
        $items = app(OwnerAttention::class)->items($location);
        $this->assertContains('1 profile protection finding needs review', array_column($items, 'text'));

        $viewer = $this->createUser($tenant);
        app(LocationAccessService::class)->assign($viewer, $location, LocationAccessLevel::VIEWER);
        $this->actingAs($viewer);
        $this->assertFalse(app(LocationAccessService::class)->canManage($viewer, $location));
        $this->assertSame([], app(OwnerAttention::class)->items($location));
    }

    public function test_the_chosen_business_is_kept_between_screens(): void
    {
        [$tenant, $user, $first] = $this->workspace();
        $second = $this->location($tenant, $user, 'Zephyr Dental');

        $this->actingAs($user)->get("/dashboard/{$tenant->uuid}/locations/{$second->id}/keywords")->assertOk();
        $this->assertSame($second->id, app(LocationContext::class)->current($user, $tenant)->id);

        // A screen with no business in its address keeps the last choice.
        $this->get(Dashboard::getUrl(tenant: $tenant))->assertOk()
            ->assertSee("locations/{$second->id}/keywords", false)
            ->assertDontSee("locations/{$first->id}/keywords", false);
    }

    public function test_another_workspaces_business_is_refused_and_never_listed(): void
    {
        [$tenant, $user] = $this->workspace();
        [, , $foreign] = $this->workspace('Somebody Elses Bakery');

        $this->withExceptionHandling();
        foreach (['overview', 'keywords', 'categories', 'performance'] as $path) {
            $status = $this->actingAs($user)->get("/dashboard/{$tenant->uuid}/locations/{$foreign->id}/{$path}")->status();
            $this->assertContains($status, [403, 404], $path);
        }
        $this->get(Dashboard::getUrl(tenant: $tenant))->assertDontSee('Somebody Elses Bakery');
    }

    public function test_a_member_only_sees_businesses_assigned_to_them(): void
    {
        [$tenant, , $location] = $this->workspace();
        $member = $this->createUser($tenant);

        $this->assertNull(app(LocationContext::class)->current($member, $tenant));
        $this->withExceptionHandling();
        $this->assertContains($this->actingAs($member)->get("/dashboard/{$tenant->uuid}/locations/{$location->id}/overview")->status(), [403, 404]);
    }

    public function test_performance_shows_only_figures_google_reported(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $url = "/dashboard/{$tenant->uuid}/locations/{$location->id}/performance";

        $this->actingAs($user)->get($url)->assertOk()->assertDontSee('Website clicks');

        $location->profileSnapshots()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'provider' => 'bundle_social', 'status' => 'completed',
            'identity_match_status' => 'matched', 'capability_matrix' => [], 'captured_at' => now(), 'expires_at' => now()->addDay(), 'content_hash' => 'h',
            'normalized' => ['performance' => ['calls' => 31, 'website_clicks' => 182, 'start' => '2026-11-27', 'end' => '2026-12-27']],
        ]);

        $this->get($url)->assertOk()->assertSee('Website clicks')->assertSee('182')->assertSee('Not reported');
    }

    public function test_a_real_profile_read_keeps_the_performance_google_reported(): void
    {
        [$tenant, , $location] = $this->workspace();
        $location->forceFill(['bundle_team_id' => 'team-1', 'google_location_id' => 'accounts/1/locations/2', 'google_connection_status' => 'connected'])->save();
        config(['services.bundle_social.enabled' => true, 'services.bundle_social.api_key' => 'test-key']);
        Http::fake([
            '*analytics/social-account/raw*' => Http::response(['items' => [['createdAt' => now()->toIso8601String(), 'data' => ['summary' => ['callClicks' => 31], 'range' => ['start' => '2026-11-27', 'end' => '2026-12-27']]]]]),
            '*' => Http::response(['title' => 'Harbor Cafe', 'channel' => ['id' => 'accounts/1/locations/2', 'name' => 'Harbor Cafe']]),
        ]);

        $snapshot = app(GoogleProfileReadService::class)->refresh($location, force: true);

        $this->assertSame(31, $snapshot->normalized['performance']['calls'] ?? null);
        $this->assertArrayNotHasKey('directions', $snapshot->normalized['performance']);
    }

    /** @return array{Tenant, User, Location} */
    private function workspace(string $name = 'Harbor Cafe'): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));

        return [$tenant, $user, $this->location($tenant, $user, $name)];
    }

    private function location(Tenant $tenant, User $user, string $name): Location
    {
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name]);
        app(LocationAccessService::class)->assign($user, $location);

        return $location;
    }
}
