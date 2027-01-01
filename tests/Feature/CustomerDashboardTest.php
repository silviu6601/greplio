<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\LocationOnboardingStatus;
use App\Filament\Dashboard\Pages\BusinessNeeded;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Livewire\AttentionBell;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\LocationAccessService;
use App\Services\LocationContext;
use App\Services\OwnerAttention;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileQuestionService;
use App\Services\ReviewManager\ReviewIngestionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;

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

    public function test_a_recommendation_and_its_short_question_are_not_double_counted(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $this->actingAs($user);
        Filament::setTenant($tenant);

        $this->mock(BusinessRecommendations::class, function (MockInterface $mock): void {
            $mock->shouldReceive('open')->andReturn(collect([
                ['topic' => 'opening_hours', 'title' => 'Confirm opening hours', 'why' => '', 'priority' => 'high', 'state' => 'new', 'label' => '', 'url' => '/x', 'found_at' => now()],
                ['topic' => 'website', 'title' => 'Review website', 'why' => '', 'priority' => 'medium', 'state' => 'new', 'label' => '', 'url' => '/x', 'found_at' => now()],
            ]));
        });
        $this->mock(ProfileQuestionService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('questions')->andReturn(collect([
                ['key' => 'confirm:regular_hours', 'area' => 'regular_hours'],
            ]));
        });

        $texts = array_column(app(OwnerAttention::class)->items($location), 'text');

        $this->assertContains('1 short question about your business', $texts);
        $this->assertContains('1 recommendation needs your answer', $texts);
    }

    public function test_add_business_stays_in_the_page_header_while_a_setup_is_unfinished(): void
    {
        [$tenant, $user] = $this->workspace();
        $this->actingAs($user);
        Filament::setTenant($tenant);
        LocationOnboarding::query()->create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'status' => LocationOnboardingStatus::STARTED->value]);

        Livewire::actingAs($user)->test(Dashboard::class)->assertSee('wire:click="resumeOnboarding"', false)->assertSee('wire:click="connectGoogleBusiness"', false)->assertSee('Setup in progress');
    }

    public function test_reviews_show_no_figures_until_they_have_been_read(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $location->forceFill(['bundle_team_id' => 'team-reviews-'.$location->id, 'google_location_id' => 'accounts/9/locations/'.$location->id, 'google_connection_status' => 'connected'])->save();
        config(['services.bundle_social.enabled' => true, 'services.bundle_social.api_key' => 'test-key']);
        $url = "/dashboard/{$tenant->uuid}/locations/{$location->id}/reviews";

        $this->actingAs($user)->get($url)->assertOk()->assertSee('I have not synchronized your reviews yet.')->assertDontSee('Imported reviews');

        Http::fake([
            '*reviews/import*' => Http::sequence()->push(['importId' => 'i-1', 'status' => 'pending'])->push(['status' => 'pending'])->push(['status' => 'completed']),
            '*' => Http::response(['reviews' => []]),
        ]);

        // Listing alone says nothing: the provider only lists what an import brought in.
        app(ReviewIngestionService::class)->refresh($location);
        $this->get($url)->assertOk()->assertSee('I have not synchronized your reviews yet.')->assertDontSee('Imported reviews');

        app(ReviewIngestionService::class)->synchronize($location);
        $this->get($url)->assertOk()->assertSee('I am still importing your reviews')->assertDontSee('Imported reviews');

        app(ReviewIngestionService::class)->synchronize($location);
        $this->get($url)->assertOk()->assertSee('Google returned no reviews when I last checked')->assertSee('Imported reviews');
    }

    public function test_a_review_import_finishes_from_the_answers_the_provider_really_sends(): void
    {
        [, , $location] = $this->workspace();
        $location->forceFill(['bundle_team_id' => 'team-real-'.$location->id, 'google_location_id' => 'accounts/8/locations/'.$location->id, 'google_connection_status' => 'connected'])->save();
        config(['services.bundle_social.enabled' => true, 'services.bundle_social.api_key' => 'test-key']);
        Http::fake([
            '*reviews/import*' => Http::sequence()
                ->push(['id' => 'imp-9', 'status' => 'RATE_LIMITED'])
                ->push(['id' => 'imp-9', 'status' => 'COMPLETED', 'reviewsImported' => 2, 'error' => null])
                ->push(['id' => 'imp-9', 'status' => 'COMPLETED', 'reviewsImported' => 2, 'error' => null]),
            '*google-business/reviews?*' => Http::sequence()->push([], 500)->push(['reviews' => [
                ['id' => 'r1', 'externalReviewId' => 'x1', 'starRating' => 'FIVE', 'comment' => 'Great'],
                ['id' => 'r2', 'externalReviewId' => 'x2', 'starRating' => 'TWO', 'comment' => 'Slow'],
            ]]),
        ]);
        $reviews = app(ReviewIngestionService::class);

        // The list fails once: the import must not count as completed until its reviews are stored.
        try {
            $reviews->synchronize($location);
        } catch (\Throwable) {
        }
        $this->assertSame(['rate_limited'], $location->businessReviewImports()->pluck('status')->all());

        $import = $reviews->synchronize($location);

        $this->assertSame(['imp-9', 'completed', 2], [$import->provider_import_id, $import->status, $import->imported_count]);
        $this->assertSame([2, 5], $location->businessReviews()->orderBy('rating')->pluck('rating')->all());
    }

    public function test_the_bell_stays_quiet_when_its_business_has_gone(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $this->actingAs($user);
        Filament::setTenant($tenant);
        $bell = Livewire::test(AttentionBell::class, ['locationId' => $location->id]);

        $location->delete();

        $bell->call('reload')->assertOk()->assertDontSee('Waiting on you');
    }

    public function test_no_feature_navigation_is_shown_before_the_first_business(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $location->delete();
        $this->actingAs($user);

        $home = $this->get(Dashboard::getUrl(tenant: $tenant))->assertOk()
            ->assertSee('Connect Google Business Profile');

        foreach (BusinessNeeded::FEATURES as $feature => [$label]) {
            $url = BusinessNeeded::getUrl(['feature' => $feature], tenant: $tenant);
            $home->assertDontSee($url, false);
            // An old link still explains itself instead of failing.
            $this->get($url)->assertOk()->assertSee($label)->assertSee('Connect your business first');
        }

        $this->get("/dashboard/{$tenant->uuid}")->assertRedirect(Dashboard::getUrl(tenant: $tenant));
        $this->withExceptionHandling()->get("/dashboard/{$tenant->uuid}/start/unknown")->assertNotFound();
    }

    public function test_the_empty_screens_give_way_once_a_business_exists(): void
    {
        [$tenant, $user] = $this->workspace();

        $this->actingAs($user)->get(BusinessNeeded::getUrl(['feature' => 'reviews'], tenant: $tenant))
            ->assertRedirect(Dashboard::getUrl(tenant: $tenant));
    }

    public function test_protection_offers_a_check_only_for_a_connected_business(): void
    {
        [$tenant, $user, $location] = $this->workspace();

        $this->actingAs($user)->get("/dashboard/{$tenant->uuid}/locations/{$location->id}/guard")->assertOk()
            ->assertSee('Connect this business to Google')->assertDontSee('Check Profile Guard now');
    }

    public function test_the_header_and_sidebar_do_not_repeat_their_queries(): void
    {
        [$tenant, $user, $location] = $this->workspace();
        $this->actingAs($user);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->get("/dashboard/{$tenant->uuid}/locations/{$location->id}/keywords")->assertOk();

        $lists = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from `locations`') && str_contains($sql, 'order by `name`'));
        $this->assertCount(1, $lists);
        // One of these reads the stored profile recommendations the attention list counts.
        // The extra query is the shared catalogue-pending count so Home, Services and the
        // header never disagree about a Google-catalogue suggestion without a persisted row.
        $this->assertLessThanOrEqual(61, count($queries));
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
