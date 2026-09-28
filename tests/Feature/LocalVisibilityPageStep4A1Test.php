<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Step 4A.1 — read-only Local Visibility page.
 *
 * Proves the page is factual, measurement-backed, empty-safe, permission
 * scoped, and completely inert: zero provider calls, zero AI calls, zero
 * writes on render. Competitors come from stored observations only.
 */
class LocalVisibilityPageStep4A1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_empty_state_renders_when_no_measurements_exist(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant));

        $response->assertOk();
        $html = (string) $response->getContent();

        // Step 31B.2 — the page is the portfolio view: every active location
        // renders with its measurement state, and a location with no data is
        // honestly "Not measured yet".
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringContainsString('Not measured yet', $html);
        $this->assertStringContainsString('Review details', $html);
        $this->assertStringNotContainsString('near_premises', $html);
        $this->assertStringNotContainsString('location_coordinate', $html);
        Http::assertNothingSent();
    }

    public function test_summary_and_query_table_from_measurements(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $found = $this->term($location, 'bars jersey city');
        $missing = $this->term($location, 'lounge bar jersey city');
        $this->snapshot($found, found: true, position: 3, hoursAgo: 1);
        $this->snapshot($missing, found: false, position: null, hoursAgo: 1);
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $user);
        $this->assertSame(2, $summary['tracked_searches']);
        $this->assertSame(1, $summary['found_searches']);
        $this->assertSame(3.0, $summary['average_observed_position']);

        $response = $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant));
        $response->assertOk();
        $html = (string) $response->getContent();

        // The two geographic views are reported separately on the portfolio row.
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringContainsString('Near your business', $html);
        $this->assertStringContainsString('Across your area', $html);
        $this->assertStringContainsString('Last checked', $html);
        // Internal origin roles/types are never customer-facing.
        $this->assertStringNotContainsString('near_premises', $html);
        $this->assertStringNotContainsString('market_reference', $html);
        $this->assertStringNotContainsString('location_coordinate', $html);
        Http::assertNothingSent();
    }

    public function test_trend_compares_like_for_like_snapshots_only(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $up = $this->term($location, 'bars jersey city');
        $down = $this->term($location, 'lounge bar jersey city');
        $mixed = $this->term($location, 'cocktail bar jersey city');

        $this->snapshot($up, found: true, position: 5, hoursAgo: 2);
        $this->snapshot($up, found: true, position: 3, hoursAgo: 1);

        $this->snapshot($down, found: true, position: 10, hoursAgo: 2, origin: 'market_reference');
        $this->snapshot($down, found: true, position: 12, hoursAgo: 1, origin: 'market_reference');

        $this->snapshot($mixed, found: true, position: 2, hoursAgo: 2);
        $this->snapshot($mixed, found: true, position: 1, hoursAgo: 1, origin: 'market_reference');

        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $rows = collect(app(LocalVisibilitySummaryService::class)->summary($tenant, $user)['rows'])
            ->keyBy('search');

        $this->assertSame(LocalVisibilitySummaryService::TREND_UP, $rows['bars jersey city']['trend']);
        $this->assertSame(LocalVisibilitySummaryService::TREND_DOWN, $rows['lounge bar jersey city']['trend']);
        $this->assertSame(LocalVisibilitySummaryService::TREND_INSUFFICIENT_HISTORY, $rows['cocktail bar jersey city']['trend']);

        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        // The page renders the canonical trend label as words, never arrows or
        // internal origin codes. The like-for-like comparison itself is asserted
        // above through the summary service.
        $this->assertStringContainsString('Trend', $html);
        $this->assertStringNotContainsString('▲', $html);
        $this->assertStringNotContainsString('▼', $html);
        $this->assertStringNotContainsString('near_premises', $html);
        Http::assertNothingSent();
    }

    public function test_legacy_step_4a_snapshots_count_as_near_premises_history(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        // Step 4A-era snapshot: no origin metadata (near-premises by
        // documented default).
        LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours(2),
            'search_origin_latitude' => 40.7157003,
            'search_origin_longitude' => -74.0337627,
            'search_origin_label' => '40.7157003,-74.0337627,14z',
            'target_found' => true,
            'target_position' => 5,
            'result_count' => 10,
            'metadata' => ['term_provenance' => 'legacy test snapshot'],
        ]);
        $this->snapshot($term, found: true, position: 3, hoursAgo: 1);

        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $rows = collect(app(LocalVisibilitySummaryService::class)->summary($tenant, $user)['rows'])->keyBy('search');

        $this->assertSame(LocalVisibilitySummaryService::TREND_UP, $rows['bars jersey city']['trend']);
        Http::assertNothingSent();
    }

    public function test_competitors_bounded_and_own_location_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');

        $competitorNames = ['Alpha Bar', 'Bravo Lounge', 'Charlie Club', 'Delta Tavern', 'Echo Rooftop', 'Foxtrot Pub'];

        foreach ([$termA, $termB] as $term) {
            $near = $this->snapshot($term, found: true, position: 1, hoursAgo: 3);
            $market = $this->snapshot($term, found: true, position: 4, hoursAgo: 2, origin: 'market_reference');
            foreach ([$near, $market] as $snapshot) {
                $this->createResult($snapshot, 1, (string) $location->name, 'target-place-id', isTarget: true);
                foreach ($competitorNames as $index => $name) {
                    $this->createResult($snapshot, $index + 2, $name, 'place-'.strtolower(str_replace(' ', '-', $name)));
                }
            }
        }

        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $user);
        $this->assertCount(5, $summary['competitors']);
        foreach ($summary['competitors'] as $row) {
            $this->assertNotSame((string) $location->name, $row['business_name']);
        }
        $this->assertTrue(collect($summary['competitors'])->pluck('business_name')->doesntContain('Foxtrot Pub'));

        // The portfolio page itself never lists every competitor; the bounded
        // set lives behind "Review details", and internal provenance never leaks.
        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringNotContainsString('test fixture provenance', $html);
        Http::assertNothingSent();
    }

    public function test_page_render_makes_no_provider_or_ai_calls_and_no_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, found: true, position: 2, hoursAgo: 1);
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $before = [
            'terms' => LocationVisibilityTerm::query()->count(),
            'snapshots' => LocationVisibilitySnapshot::query()->count(),
            'results' => LocationVisibilityResult::query()->count(),
        ];

        $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();

        $this->assertSame($before, [
            'terms' => LocationVisibilityTerm::query()->count(),
            'snapshots' => LocationVisibilitySnapshot::query()->count(),
            'results' => LocationVisibilityResult::query()->count(),
        ]);
        Http::assertNothingSent();
    }

    public function test_page_requires_view_locations_permission(): void
    {
        $tenant = $this->createTenant();
        $this->visibilityLocation($tenant);
        $user = $this->createUser($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        try {
            $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant));
            $this->fail('Expected the Local Visibility page to be forbidden for a user without view-locations permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_dashboard_unchanged_and_still_zero_provider_calls(): void
    {
        $tenant = $this->createTenant();
        $this->visibilityLocation($tenant);
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(Dashboard::getUrl(tenant: $tenant))->assertOk();
        Http::assertNothingSent();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function visibilityLocation(Tenant $tenant): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'address_line_1' => '1 Exchange Place',
            'formatted_address' => '1 Exchange Place, Jersey City, NJ',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJS41uHKlQwokRw7d-cj2eWew',
            'feature_id' => '0x1:0xtarget',
            'last_verified_at' => now(),
        ]);

        return $location;
    }

    private function term(Location $location, string $term): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => LocationVisibilityTerm::SOURCE_EXPLICIT,
            'metadata' => [
                'provenance' => 'test fixture provenance',
                'intent_class' => app(LocationVisibilityTermService::class)->classifyIntent($term, $location),
            ],
        ]);
    }

    private function snapshot(
        LocationVisibilityTerm $term,
        bool $found,
        ?int $position,
        int $hoursAgo,
        string $origin = 'near_premises',
    ): LocationVisibilitySnapshot {
        $originType = $origin === 'market_reference' ? 'location_name' : 'location_coordinate';
        $originLabel = $origin === 'market_reference'
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours($hoursAgo),
            'search_origin_latitude' => $origin === 'near_premises' ? 40.7157003 : null,
            'search_origin_longitude' => $origin === 'near_premises' ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'metadata' => [
                'origin_role' => $origin,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
            ],
        ]);
    }

    private function createResult(
        LocationVisibilitySnapshot $snapshot,
        int $position,
        string $name,
        string $placeId,
        bool $isTarget = false,
    ): LocationVisibilityResult {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'rating_value' => 4.5,
            'votes_count' => 100,
            'is_target' => $isTarget,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
    }
}
