<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Dto\LocalVisibilityOrigin;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Jobs\Greplio\RunLocalVisibilitySnapshotForLocationJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityEvidenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Http;

/**
 * Step 4A.2 — Dual-Origin Local Visibility Calibration.
 *
 * Proves the two canonical origins (near_premises + market_reference) are
 * measured with the SAME tracked terms, persisted with origin metadata,
 * never averaged into a hidden score, compared only like-for-like, and
 * exposed with truthful gaps/states. Competitors retain origin context and
 * current recurrence drives the current list without conflating history.
 * DataForSEO is mocked; zero paid calls in tests.
 */
class LocalVisibilityStep4A2Test extends FeatureTest
{
    private const MAPS_ENDPOINT = 'https://api.dataforseo.test/v3/serp/google/maps/live/advanced';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.tenant_allowlist', []);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.maps_live_depth', 100);
        config()->set('services.greplio.local_visibility.maps_live_zoom', '14z');
        config()->set('services.greplio.local_visibility.search_this_area', true);
        config()->set('services.greplio.local_visibility.search_places', false);
        config()->set('services.greplio.local_visibility.language_name', 'English');
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_same_tracked_terms_observed_at_both_origins(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            ])),
        ]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $pairs = LocationVisibilitySnapshot::query()
            ->where('location_id', $location->id)
            ->get()
            ->map(fn (LocationVisibilitySnapshot $snapshot): string => (string) $snapshot->tracked_term_id.':'.$this->originRole($snapshot))
            ->sort()
            ->values()
            ->all();

        $this->assertSame([
            $termA->id.':market_reference',
            $termA->id.':near_premises',
            $termB->id.':market_reference',
            $termB->id.':near_premises',
        ], $pairs);
        $this->assertSame(4, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
    }

    public function test_only_two_canonical_origin_roles_supported(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');

        $result = app(LocalVisibilityScanService::class)->scan(
            $tenant,
            $location,
            origin: new LocalVisibilityOrigin('grid_point_5', 'location_coordinate', 40.7, -74.0),
        );

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('unsupported_origin_role', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_near_premises_uses_actual_business_coordinates(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location);

        Http::assertSent(function ($request): bool {
            $payload = data_get($request->data(), '0');

            return str_contains((string) $payload['location_coordinate'], '40.7157003,-74.0337627');
        });
    }

    public function test_market_reference_uses_validated_provider_location_name(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');
        $market = app(LocalVisibilityMarketReferenceService::class)->resolveFor($location);

        $this->assertNotNull($market);
        app(LocalVisibilityScanService::class)->scan($tenant, $location, origin: $market);

        Http::assertSent(function ($request): bool {
            $payload = data_get($request->data(), '0');

            return ($payload['location_name'] ?? null) === 'Jersey City,New Jersey,United States'
                && ! isset($payload['location_coordinate']);
        });
    }

    public function test_unknown_market_target_is_safe_without_provider_call(): void
    {
        config()->set('services.greplio.local_visibility.market_references', []);
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');

        $market = app(LocalVisibilityMarketReferenceService::class)->resolveFor($location);
        $this->assertNull($market);

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $this->assertSame(1, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        Http::assertSentCount(1);
    }

    public function test_origin_metadata_persisted_on_snapshots(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: true, position: 4, hoursAgo: 1);

        $snapshots = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->get();

        foreach ($snapshots as $snapshot) {
            $this->assertSame($this->originRole($snapshot), $snapshot->metadata['origin_role']);
            $this->assertNotNull($snapshot->metadata['origin_type']);
            $this->assertNotNull($snapshot->metadata['origin_label']);
        }
    }

    public function test_no_hidden_composite_visibility_score(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: true, position: 29, hoursAgo: 1);

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant));

        $this->assertArrayHasKey('near_position', $summary['rows'][0]);
        $this->assertArrayHasKey('market_position', $summary['rows'][0]);
        $this->assertArrayNotHasKey('visibility_score', $summary);
        $this->assertArrayNotHasKey('composite_score', $summary);
    }

    public function test_per_query_positions_remain_separate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: true, position: 29, hoursAgo: 1);

        $row = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant))['rows'][0];

        $this->assertSame(1, $row['near_position']);
        $this->assertSame(29, $row['market_position']);
        $this->assertSame(28, $row['position_gap']);
    }

    public function test_origin_gap_only_when_both_positions_numeric(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $foundBoth = $this->term($location, 'bars jersey city');
        $nearOnly = $this->term($location, 'lounge bar jersey city');
        $this->snapshot($foundBoth, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($foundBoth, 'market_reference', found: true, position: 8, hoursAgo: 1);
        $this->snapshot($nearOnly, 'near_premises', found: true, position: 1, hoursAgo: 1);

        $rows = collect(app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant))['rows'])->keyBy('search');

        $this->assertSame(7, $rows['bars jersey city']['position_gap']);
        $this->assertSame('numeric', $rows['bars jersey city']['gap_state']);
        $this->assertNull($rows['lounge bar jersey city']['position_gap']);
        $this->assertSame('insufficient_data', $rows['lounge bar jersey city']['gap_state']);
    }

    public function test_not_found_does_not_fabricate_gap(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: false, position: null, hoursAgo: 1);

        $row = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant))['rows'][0];

        $this->assertNull($row['position_gap']);
        $this->assertSame('market_not_found', $row['gap_state']);
        $this->assertSame(LocalVisibilityEvidenceService::STATE_NOT_FOUND_MARKET, $row['state']);
    }

    public function test_trend_matches_origin_and_gap_is_not_a_trend(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 5, hoursAgo: 2);
        $this->snapshot($term, 'near_premises', found: true, position: 3, hoursAgo: 1);
        $this->snapshot($term, 'market_reference', found: true, position: 10, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: true, position: 12, hoursAgo: 1);

        $row = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant))['rows'][0];

        $this->assertSame(LocalVisibilitySummaryService::TREND_UP, $row['near_trend']);
        $this->assertSame(LocalVisibilitySummaryService::TREND_DOWN, $row['market_trend']);
        $this->assertSame(LocalVisibilitySummaryService::TREND_DOWN, $row['trend']);
        $this->assertSame(9, $row['position_gap']);
        $this->assertSame(LocalVisibilityEvidenceService::STATE_STRONG_NEAR_WEAKER_MARKET, $row['state']);
    }

    public function test_provider_failure_distinct_from_not_found(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: false, position: null, hoursAgo: 1, status: LocationVisibilitySnapshot::STATUS_PROVIDER_ERROR);

        $row = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant))['rows'][0];

        $this->assertSame(LocationVisibilitySnapshot::STATUS_PROVIDER_ERROR, $row['market_status']);
        $this->assertNull($row['market_found']);
        $this->assertNull($row['market_position']);
        $this->assertNull($row['position_gap']);
        $this->assertSame('measurement_failed', $row['gap_state']);
        $this->assertSame(LocalVisibilityEvidenceService::STATE_MEASUREMENT_FAILED, $row['state']);
    }

    public function test_competitors_retain_origin_context(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $market = $this->snapshot($term, 'market_reference', found: true, position: 1, hoursAgo: 1);
        $this->createResult($near, 1, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($near, 2, 'Near Only Rival', 'place-near-only');
        $this->createResult($market, 1, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($market, 2, 'Market Only Rival', 'place-market-only');

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]))
            ->keyBy('business_name');

        $this->assertSame(1, $candidates['Near Only Rival']['current_terms_seen_near']);
        $this->assertSame(0, $candidates['Near Only Rival']['current_terms_seen_market']);
        $this->assertSame(0, $candidates['Market Only Rival']['current_terms_seen_near']);
        $this->assertSame(1, $candidates['Market Only Rival']['current_terms_seen_market']);
    }

    public function test_own_location_excluded_at_both_origins(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $market = $this->snapshot($term, 'market_reference', found: true, position: 1, hoursAgo: 1);

        foreach ([$near, $market] as $snapshot) {
            $this->createResult($snapshot, 1, (string) $location->name, $this->placeId(), isTarget: true);
            $this->createResult($snapshot, 2, 'Rival', 'place-rival');
        }

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]));

        $this->assertSame(['Rival'], $candidates->pluck('business_name')->values()->all());
        $this->assertTrue($candidates->pluck('business_name')->doesntContain((string) $location->name));
    }

    public function test_current_recurrence_drives_list_and_history_not_conflated(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        // Ancient historical appearances only (5 days ago).
        $oldNear = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 120);
        $oldMarket = $this->snapshot($term, 'market_reference', found: true, position: 3, hoursAgo: 120);
        $this->createResult($oldNear, 1, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($oldNear, 2, 'Ancient Rival', 'place-ancient');
        $this->createResult($oldMarket, 1, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($oldMarket, 2, 'Ancient Rival', 'place-ancient');

        // Current observations without the ancient rival, with a current one.
        $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $market = $this->snapshot($term, 'market_reference', found: true, position: 4, hoursAgo: 1);
        foreach ([$near, $market] as $snapshot) {
            $this->createResult($snapshot, 1, (string) $location->name, $this->placeId(), isTarget: true);
            $this->createResult($snapshot, 2, 'Current Rival', 'place-current');
        }

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]));

        $this->assertSame(['Current Rival'], $candidates->pluck('business_name')->values()->all());
        $this->assertTrue($candidates->pluck('business_name')->doesntContain('Ancient Rival'));
    }

    public function test_historical_observations_retained(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        $oldNear = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 120);
        $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $market = $this->snapshot($term, 'market_reference', found: true, position: 4, hoursAgo: 1);
        $this->createResult($oldNear, 1, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($oldNear, 2, 'Persistent Rival', 'place-persistent');
        foreach ([$near, $market] as $snapshot) {
            $this->createResult($snapshot, 1, (string) $location->name, $this->placeId(), isTarget: true);
            $this->createResult($snapshot, 2, 'Persistent Rival', 'place-persistent');
        }

        $candidate = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]))->first();

        $this->assertSame('Persistent Rival', $candidate['business_name']);
        $this->assertSame(2, $candidate['active_query_origin_pairs_seen']);
        $this->assertSame(3, $candidate['historical_observations']);
    }

    public function test_competitor_presence_never_exceeds_tracked_terms(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');

        foreach ([$termA, $termB] as $term) {
            $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 3);
            $market = $this->snapshot($term, 'market_reference', found: true, position: 4, hoursAgo: 2);
            foreach ([$near, $market] as $snapshot) {
                $this->createResult($snapshot, 1, (string) $location->name, $this->placeId(), isTarget: true);
                $this->createResult($snapshot, 2, 'Repeated Rival', 'place-repeated');
            }
        }

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant));

        foreach ($summary['competitors'] as $row) {
            $this->assertLessThanOrEqual($row['tracked_terms'], $row['near_presence']);
            $this->assertLessThanOrEqual($row['tracked_terms'], $row['market_presence']);
            $this->assertLessThanOrEqual($row['tracked_terms'], $row['seen_anywhere']);
        }
    }

    public function test_max_observations_per_location_bounded_at_ten(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        foreach ([
            'bars jersey city',
            'lounge bar jersey city',
            'cocktail bar jersey city',
            'wine bar jersey city',
            'pub jersey city',
        ] as $term) {
            $this->term($location, $term);
        }

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $this->assertLessThanOrEqual(10, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        Http::assertSentCount(10);
    }

    public function test_duplicate_scheduler_invocation_protected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $job = new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame(
            'greplio:local-visibility:location:'.$tenant->id.':'.$location->id.':'.now()->toDateString(),
            $job->uniqueId(),
        );
        $source = file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString("Schedule::command('greplio:local-visibility:weekly')", $source);
        $this->assertStringContainsString('withoutOverlapping()', $source);
    }

    public function test_partial_origin_data_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->userFor($tenant));
        $row = $summary['rows'][0];

        $this->assertSame(1, $summary['near_premises_tracked']);
        $this->assertSame(0, $summary['market_reference_tracked']);
        $this->assertSame(1, $row['near_position']);
        $this->assertNull($row['market_status']);
        $this->assertNull($row['market_found']);
        $this->assertNull($row['position_gap']);
        $this->assertSame(LocalVisibilityEvidenceService::STATE_INSUFFICIENT_DATA, $row['state']);
    }

    public function test_page_renders_dual_origin_with_zero_calls(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 2);
        $this->snapshot($term, 'market_reference', found: true, position: 8, hoursAgo: 1);

        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        // The two canonical geographic views are rendered separately in
        // customer language ("Near your business" / "Across your area").
        $this->assertStringContainsString('Near your business', $html);
        $this->assertStringContainsString('Across your area', $html);
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringNotContainsString('near_premises', $html);
        $this->assertStringNotContainsString('market_reference', $html);
        Http::assertNothingSent();
    }

    private function userFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function visibilityLocation(Tenant $tenant): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'address_line_1' => '1 Exchange Place',
            'formatted_address' => '1 Exchange Place, Jersey City, NJ',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => $this->placeId(),
            'feature_id' => '0x1:0xtarget',
            'last_verified_at' => now(),
        ]);

        return $location;
    }

    private function placeId(): string
    {
        return 'ChIJS41uHKlQwokRw7d-cj2eWew';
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
        string $originRole,
        bool $found,
        ?int $position,
        int $hoursAgo,
        string $status = LocationVisibilitySnapshot::STATUS_SUCCESS,
    ): LocationVisibilitySnapshot {
        $originType = $originRole === 'market_reference' ? 'location_name' : 'location_coordinate';
        $originLabel = $originRole === 'market_reference'
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours($hoursAgo),
            'search_origin_latitude' => $originRole === 'near_premises' ? 40.7157003 : null,
            'search_origin_longitude' => $originRole === 'near_premises' ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'status' => $status,
            'metadata' => [
                'origin_role' => $originRole,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
                'origin_location_name' => $originRole === 'market_reference' ? 'Jersey City,New Jersey,United States' : null,
            ],
        ]);
    }

    private function createResult(
        LocationVisibilitySnapshot $snapshot,
        int $position,
        string $name,
        ?string $placeId = null,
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

    private function originRole(LocationVisibilitySnapshot $snapshot): string
    {
        return (string) ($snapshot->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function mapsResponse(array $items): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [[
                'id' => 'task-uuid',
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'cost' => 0.002,
                'result_count' => count($items),
                'result' => [[
                    'keyword' => 'bars jersey city',
                    'type' => 'maps',
                    'check_url' => 'https://google.com/maps/search/test',
                    'datetime' => '2026-08-31 12:00:00 +00:00',
                    'se_results_count' => count($items),
                    'items_count' => count($items),
                    'items' => $items,
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapsItem(int $position, string $title, ?string $placeId = null): array
    {
        return [
            'type' => 'maps_search',
            'rank_group' => $position,
            'rank_absolute' => $position,
            'title' => $title,
            'place_id' => $placeId,
            'feature_id' => $placeId !== null ? '0x1:0x'.strtolower((string) $placeId) : null,
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
            'rating' => ['value' => 4.2, 'votes_count' => 3625, 'rating_max' => 5],
            'address' => '1 Exchange Place, Jersey City, NJ',
        ];
    }
}
