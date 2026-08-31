<?php

namespace Tests\Feature;

use App\Dto\LocalVisibilityOrigin;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Order;
use App\Models\Review;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityEvidenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Step 4A.1 — Market-Position Validity & Search-Origin Bias.
 *
 * Calibrates the Step 4A evidence semantics: origin role is first-class
 * evidence (near_premises vs market_reference), term intent classification
 * is deterministic, market-reference scans are distinguished without
 * reclassifying history, and position deltas/competitor co-occurrence stay
 * like-for-like. DataForSEO is mocked; zero paid calls in tests.
 */
class LocalVisibilityStep4A1Test extends FeatureTest
{
    private const MAPS_ENDPOINT = 'https://api.dataforseo.test/v3/serp/google/maps/live/advanced';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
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

    public function test_existing_near_premises_snapshots_remain_valid(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        // A Step 4A-era snapshot WITHOUT origin metadata is still valid
        // near-premises evidence and must keep working.
        $snapshot = LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHour(),
            'search_origin_latitude' => 40.7157003,
            'search_origin_longitude' => -74.0337627,
            'target_found' => true,
            'target_position' => 1,
            'metadata' => ['rank_semantics' => 'provider_result_position_in_selected_google_maps_result_set'],
        ]);

        $position = app(LocalVisibilityEvidenceService::class)->positionFor($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);

        $this->assertSame(1, $position);
        $snapshot->refresh();
        $this->assertArrayNotHasKey('origin_role', $snapshot->metadata);
    }

    public function test_market_reference_snapshot_distinguished(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            $this->mapsItem(2, 'Competitor A', 'place-a'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $origin = LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, $origin);

        $this->assertSame('market_reference', $result['origin_role']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame('market_reference', $snapshot->metadata['origin_role'] ?? null);
        $this->assertSame('location_name', $snapshot->metadata['origin_type'] ?? null);
        $this->assertSame('Jersey City,New Jersey,United States', $snapshot->metadata['origin_location_name'] ?? null);
        $this->assertStringContainsString('market_reference:location_name:Jersey City', (string) $snapshot->search_origin_label);
        $this->assertNull($snapshot->search_origin_latitude);
        $this->assertNull($snapshot->search_origin_longitude);
    }

    public function test_historical_snapshots_are_not_reclassified(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $old = LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHour(),
            'target_found' => true,
            'target_position' => 1,
            'metadata' => ['rank_semantics' => 'provider_result_position_in_selected_google_maps_result_set'],
        ]);

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $old->refresh();
        $this->assertArrayNotHasKey('origin_role', $old->metadata);
        $this->assertSame(2, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
    }

    public function test_generic_intent_classification_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $service = app(LocationVisibilityTermService::class);

        $this->assertSame('generic_market', $service->classifyIntent('bars jersey city', $location));
        $this->assertSame('generic_market', $service->classifyIntent('lounge bar jersey city', $location));
        $this->assertSame('generic_market', $service->classifyIntent('bars jersey city', $location));
    }

    public function test_distinctive_name_overlap_classification_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $service = app(LocationVisibilityTermService::class);

        $this->assertSame('distinctive_name_overlap', $service->classifyIntent('rooftop bar jersey city', $location));
        $this->assertSame('distinctive_name_overlap', $service->classifyIntent('rooftop lounge jersey city', $location));
    }

    public function test_term_provenance_required(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $terms = app(LocationVisibilityTermService::class)->resolveTerms($location, ['bars jersey city'], 3);

        $this->assertCount(1, $terms);
        $term = $terms->first();
        $this->assertSame('explicit', $term->source_type);
        $this->assertNotSame('', $term->metadata['provenance'] ?? '');
        $this->assertSame('generic_market', $term->metadata['intent_class'] ?? null);
    }

    public function test_unsupported_keyword_rejected(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, ['near me'], 3);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_max_terms_enforced(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $result = app(LocalVisibilityScanService::class)->scan(
            $tenant,
            $location,
            ['bars jersey city', 'lounge bar jersey city', 'cocktail bar jersey city', 'restaurant jersey city'],
            5,
        );

        $this->assertSame(4, $result['terms_checked']);
        $this->assertSame(4, $result['provider_requests']);
    }

    public function test_hard_cap_of_five_active_tracked_terms(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $result = app(LocalVisibilityScanService::class)->scan(
            $tenant,
            $location,
            ['bars jersey city', 'lounge bar jersey city', 'cocktail bar jersey city', 'restaurant jersey city', 'dinner spot jersey city', 'pub crawl jersey city'],
            5,
        );

        $this->assertSame(5, $result['terms_checked']);
        $this->assertSame(5, $result['provider_requests']);
    }

    public function test_maximum_origin_set_enforced(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $origin = new LocalVisibilityOrigin('grid_point_5', 'location_coordinate', 40.7, -74.0);

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, ['bars jersey city'], 3, false, $origin);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('unsupported_origin_role', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_market_reference_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $service = app(LocalVisibilityMarketReferenceService::class);

        $origin = $service->resolveFor($location);
        $this->assertNotNull($origin);
        $this->assertSame('market_reference', $origin->role);
        $this->assertSame('Jersey City,New Jersey,United States', $origin->locationName);
        $this->assertSame($origin->label(), $service->resolveFor($location)?->label());

        $unknown = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Some Place',
            'city' => 'Nowhereville',
            'latitude' => 40.0,
            'longitude' => -74.0,
        ]);
        $this->assertNull($service->resolveFor($unknown));
    }

    public function test_target_matching_remains_place_id_first(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-a'),
            $this->mapsItem(2, 'Rooftop At Exchange Place', $this->placeId()),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertTrue((bool) $snapshot->target_found);
        $this->assertSame(2, (int) $snapshot->target_position);
        $this->assertSame('exact_place_id', $snapshot->metadata['match_method'] ?? null);
    }

    public function test_no_name_only_match(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Rooftop At Exchange Place', 'place-other', address: '999 Harbor Blvd, Hoboken, NJ'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertFalse((bool) $snapshot->target_found);
        $this->assertNull($snapshot->target_position);
    }

    public function test_positions_retained_separately_by_origin(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES, found: true, position: 1, hoursAgo: 2);
        $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: true, position: 7, hoursAgo: 1);

        $evidence = app(LocalVisibilityEvidenceService::class);
        $this->assertSame(1, $evidence->positionFor($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES));
        $this->assertSame(7, $evidence->positionFor($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE));
    }

    public function test_not_found_remains_null_position(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: false, position: null, hoursAgo: 1);

        $this->assertNull(app(LocalVisibilityEvidenceService::class)->positionFor($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE));
    }

    public function test_position_delta_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES, found: true, position: 1, hoursAgo: 2);
        $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: true, position: 7, hoursAgo: 1);

        $compare = app(LocalVisibilityEvidenceService::class)->compare($location, $term);

        $this->assertSame(1, $compare['near_premises_position']);
        $this->assertSame(7, $compare['market_reference_position']);
        $this->assertSame(6, $compare['position_delta']);

        $term2 = $this->term($location, 'lounge bar jersey city');
        $this->snapshotFor($tenant, $location, $term2, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: false, position: null, hoursAgo: 1);
        $this->assertNull(app(LocalVisibilityEvidenceService::class)->compare($location, $term2)['position_delta']);
    }

    public function test_competitor_cooccurrence_across_origins(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'rooftop bar jersey city');
        $near = $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES, found: true, position: 1, hoursAgo: 2);
        $market = $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: true, position: 3, hoursAgo: 1);
        $this->createResult($near, 2, 'Greene Hook Bar & Kitchen', 'place-a');
        $this->createResult($market, 2, 'Greene Hook Bar & Kitchen', 'place-a');

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]));

        $this->assertCount(1, $candidates);
        $row = $candidates->first();
        $this->assertSame('Greene Hook Bar & Kitchen', $row['business_name']);
        $this->assertSame(2, $row['active_query_origin_pairs_seen']);
        $this->assertSame(2, $row['origin_cooccurrence_count']);
        $this->assertSame(2, $row['best_position']);
    }

    public function test_weak_one_off_result_not_promoted(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $market = $this->snapshotFor($tenant, $location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, found: true, position: 1, hoursAgo: 1);
        $this->createResult($market, 83, 'Far Away Business', 'place-far');

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$term]));

        $this->assertTrue($candidates->isEmpty());
    }

    public function test_own_rating_truth_remains_canonical_profile_data(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId(), rating: ['value' => 4.1, 'votes_count' => 3630, 'rating_max' => 5]),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $profile = $this->profileSnapshot($location, ['rating' => 4.2, 'review_count' => 3625]);
        $term = $this->term($location, 'bars jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $profile->refresh();
        $this->assertSame(4.2, (float) $profile->rating);
        $this->assertSame(3625, (int) $profile->review_count);
    }

    public function test_competitor_metric_source_remains_explicit(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-a', rating: ['value' => 4.8, 'votes_count' => 812, 'rating_max' => 5]),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $row = LocationVisibilityResult::query()->first();
        $this->assertSame('provider_reported_google_maps_result', $row->metadata['metric_source'] ?? null);
    }

    public function test_append_only_persistence_across_origins(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $service = app(LocalVisibilityScanService::class);

        $service->scan($tenant, $location, [$term->term], 3);
        $service->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $snapshots = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->orderBy('id')->get();
        $this->assertCount(2, $snapshots);
        $this->assertSame('near_premises', $snapshots[0]->metadata['origin_role'] ?? null);
        $this->assertSame('market_reference', $snapshots[1]->metadata['origin_role'] ?? null);
    }

    public function test_no_ai_calls_and_no_google_writes(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::MAPS_ENDPOINT);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai') || str_contains($request->url(), 'deepseek'));
    }

    public function test_no_recurring_scheduler(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString('greplio:local-visibility:scan', $scheduleSource);
    }

    public function test_tenant_and_location_isolation(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other')]))]);

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->visibilityLocation($tenantA);
        $this->term($locationA, 'bars jersey city');
        $locationB = $this->visibilityLocation($tenantB, 'Other Business');
        $this->term($locationB, 'other term');

        app(LocalVisibilityScanService::class)->scan($tenantA, $locationA, ['bars jersey city'], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $this->assertSame(1, LocationVisibilitySnapshot::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('location_id', $locationB->id)->count());
    }

    public function test_command_scoping_safe_and_market_reference_guard(): void
    {
        Http::fake();

        $this->artisan('greplio:local-visibility:scan')
            ->expectsOutputToContain('Refusing to run without explicit tenant scope')
            ->assertExitCode(1);

        $tenant = $this->createTenant();
        $unknownCity = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Nowhere',
            'city' => 'Nowhereville',
            'latitude' => 40.0,
            'longitude' => -74.0,
        ]);
        $this->artisan('greplio:local-visibility:scan', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $unknownCity->id,
            '--origin' => 'market-reference',
        ])
            ->expectsOutputToContain('No deterministic market reference is configured')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_provider_failure_safe_with_origin_metadata(): void
    {
        $response = $this->mapsResponse([]);
        data_set($response, 'tasks.0.status_code', 40401);
        Http::fake([self::MAPS_ENDPOINT => Http::response($response)]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $this->assertSame(1, $result['failed']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame('provider_error', $snapshot->status);
        $this->assertSame('market_reference', $snapshot->metadata['origin_role'] ?? null);
        $this->assertStringContainsString('market_reference', (string) $snapshot->search_origin_label);
    }

    public function test_step_4a_behavior_remains_valid_default_origin(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3);

        $this->assertSame('near_premises', $result['origin_role']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertTrue((bool) $snapshot->target_found);
        $this->assertSame(1, (int) $snapshot->target_position);
        $this->assertSame('near_premises', $snapshot->metadata['origin_role'] ?? null);
    }

    public function test_no_regressions_to_content_manager_reviews_profile_dashboard_billing(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId())]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $profile = $this->profileSnapshot($location);
        $term = $this->term($location, 'bars jersey city');

        $decisionBefore = app(GoogleContentManagerDecisionService::class)->needsContent($location);
        $reviewCountBefore = Review::query()->where('tenant_id', $tenant->id)->count();
        $billingBefore = [
            Subscription::query()->count(),
            Order::query()->count(),
            Transaction::query()->count(),
        ];

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [$term->term], 3, false, LocalVisibilityOrigin::marketReferenceByName('Jersey City,New Jersey,United States'));

        $decisionAfter = app(GoogleContentManagerDecisionService::class)->needsContent($location);
        $this->assertSame($decisionBefore['state'], $decisionAfter['state']);
        $this->assertSame($reviewCountBefore, Review::query()->where('tenant_id', $tenant->id)->count());
        $profile->refresh();
        $this->assertSame(4.2, (float) $profile->rating);
        $this->assertSame($billingBefore, [
            Subscription::query()->count(),
            Order::query()->count(),
            Transaction::query()->count(),
        ]);
    }

    private function visibilityLocation(Tenant $tenant, ?string $name = null, string $status = 'active'): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => $status,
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

    private function profileSnapshot(Location $location, array $overrides = []): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create(array_merge([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 3625,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ], $overrides));
    }

    private function term(Location $location, string $term, string $sourceType = LocationVisibilityTerm::SOURCE_EXPLICIT): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'metadata' => [
                'provenance' => 'test fixture provenance',
                'intent_class' => app(LocationVisibilityTermService::class)->classifyIntent($term, $location),
            ],
        ]);
    }

    private function snapshotFor(
        Tenant $tenant,
        Location $location,
        LocationVisibilityTerm $term,
        string $originRole,
        bool $found,
        ?int $position,
        int $hoursAgo,
    ): LocationVisibilitySnapshot {
        $originType = $originRole === LocalVisibilityOrigin::ROLE_MARKET_REFERENCE ? 'location_name' : 'location_coordinate';
        $originLabel = $originRole === LocalVisibilityOrigin::ROLE_MARKET_REFERENCE
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours($hoursAgo),
            'search_origin_latitude' => $originRole === LocalVisibilityOrigin::ROLE_NEAR_PREMISES ? 40.7157003 : null,
            'search_origin_longitude' => $originRole === LocalVisibilityOrigin::ROLE_NEAR_PREMISES ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'metadata' => [
                'origin_role' => $originRole,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
                'origin_location_name' => $originRole === LocalVisibilityOrigin::ROLE_MARKET_REFERENCE ? 'Jersey City,New Jersey,United States' : null,
            ],
        ]);
    }

    private function createResult(LocationVisibilitySnapshot $snapshot, int $position, string $name, string $placeId): LocationVisibilityResult
    {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'rating_value' => 4.5,
            'votes_count' => 100,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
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
                    'datetime' => '2026-08-30 12:00:00 +00:00',
                    'se_results_count' => count($items),
                    'items_count' => count($items),
                    'items' => $items,
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $rating
     * @return array<string, mixed>
     */
    private function mapsItem(
        int $position,
        string $title,
        ?string $placeId = null,
        ?string $address = null,
        ?array $rating = null,
    ): array {
        $item = [
            'type' => 'maps_search',
            'rank_group' => $position,
            'rank_absolute' => $position,
            'title' => $title,
            'place_id' => $placeId,
            'address' => $address,
            'category' => 'Lounge bar',
        ];

        if ($rating !== null) {
            $item['rating'] = $rating;
        }

        return array_filter($item, fn (mixed $value): bool => $value !== null);
    }
}
