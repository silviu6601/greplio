<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityEvidenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 4B.1 — Competitor + Local Visibility Manager decision layer.
 *
 * The manager is deterministic, consumes stored observations only, makes
 * zero provider/AI calls and zero writes, picks AT MOST ONE priority
 * opportunity per location, names current competitors, compares only
 * supported facts, and never claims ranking causation. DataForSEO is mocked
 * and no provider call is ever made in these tests.
 */
class LocalVisibilityManagerStep4B1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.tenant_allowlist', []);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_manager_uses_stored_data_only_no_provider_or_ai_calls(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 1, previousMarket: 29);

        $decision = $this->decision($location);

        $this->assertSame('bars jersey city', $decision['priority_query']);
        Http::assertNothingSent();
    }

    public function test_highest_priority_query_chosen_deterministically(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $strong = $this->term($location, 'rooftop bar jersey city');
        $weak = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($strong, near: 1, market: 1);
        $this->dualSnapshots($weak, near: 1, market: 31);

        $decision = $this->decision($location);

        $this->assertSame('bars jersey city', $decision['priority_query']);
        $this->assertSame(LocalVisibilityManagerDecisionService::REASON_STRONG_NEAR_WEAK_MARKET, $decision['priority_reason_code']);
        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_OPPORTUNITY, $decision['state']);
        $this->assertSame(1, $decision['near_position']);
        $this->assertSame(31, $decision['market_position']);
        $this->assertSame(30, $decision['position_gap']);
    }

    public function test_market_not_found_prioritized_above_gap(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $missing = $this->term($location, 'cocktail bar jersey city');
        $gap = $this->term($location, 'bars jersey city');
        $this->snapshot($missing, 'market_reference', found: false, position: null, hoursAgo: 1);
        $this->snapshot($missing, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $this->dualSnapshots($gap, near: 1, market: 31);

        $decision = $this->decision($location);

        $this->assertSame('cocktail bar jersey city', $decision['priority_query']);
        $this->assertSame(LocalVisibilityManagerDecisionService::REASON_MARKET_NOT_FOUND, $decision['priority_reason_code']);
        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_NEEDS_ATTENTION, $decision['state']);
    }

    public function test_downward_market_trend_considered(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'lounge bar jersey city');
        $this->dualSnapshots($term, near: 1, market: 8, marketHoursAgo: 1, previousMarket: 4);

        $decision = $this->decision($location);

        $this->assertSame(LocalVisibilityManagerDecisionService::REASON_MARKET_DECLINING, $decision['priority_reason_code']);
        $this->assertSame(LocalVisibilityEvidenceService::TREND_DOWN, $decision['market_trend']);
        $this->assertSame(4, $decision['previous_market_position']);
    }

    public function test_strong_both_not_mislabeled_weak(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'rooftop bar jersey city');
        $this->dualSnapshots($term, near: 1, market: 1);

        $decision = $this->decision($location);

        $this->assertSame(LocalVisibilityManagerDecisionService::REASON_STRONG_BOTH, $decision['priority_reason_code']);
        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_HEALTHY, $decision['state']);
        $this->assertSame(LocalVisibilityManagerDecisionService::RECOMMENDATION_MONITOR, $decision['recommendation_type']);
    }

    public function test_primary_category_provenance_affects_selection(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $primary = $this->term($location, 'lounge bar jersey city', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $explicit = $this->term($location, 'cocktail bar jersey city', LocationVisibilityTerm::SOURCE_EXPLICIT);
        $this->dualSnapshots($primary, near: 1, market: 12);
        $this->dualSnapshots($explicit, near: 1, market: 14);

        $decision = $this->decision($location);

        $this->assertSame('lounge bar jersey city', $decision['priority_query']);
    }

    public function test_deterministic_tie_breaking_by_term_id(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $first = $this->term($location, 'lounge bar jersey city');
        $second = $this->term($location, 'cocktail bar jersey city');
        $this->dualSnapshots($first, near: 1, market: 12);
        $this->dualSnapshots($second, near: 1, market: 13);

        $decision = $this->decision($location);

        $this->assertSame($first->term, $decision['priority_query']);
    }

    public function test_priority_competitors_from_priority_query_market_evidence(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $market = $this->snapshot($term, 'market_reference', found: true, position: 31, hoursAgo: 1);
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $this->createResult($market, 31, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($market, 1, 'The Junto: Attic Bar', 'place-junto', rating: 4.4, votes: 242);
        $this->createResult($market, 2, 'Pint', 'place-pint', rating: 4.4, votes: 466);
        $this->createResult($market, 3, 'No 75 Cocktail Bar', 'place-no75', rating: 4.7, votes: 44);
        $this->createResult($market, 4, 'Franklin Social', 'place-franklin', rating: 4.2, votes: 567);
        $this->createResult($market, 5, 'Fifth Business', 'place-fifth', rating: 4.1, votes: 10);

        $decision = $this->decision($location);
        $competitors = $decision['relevant_competitors'];

        $this->assertCount(3, $competitors);
        $this->assertSame(['The Junto: Attic Bar', 'Pint', 'No 75 Cocktail Bar'], array_column($competitors, 'business_name'));
        $this->assertSame([1, 2, 3], array_column($competitors, 'market_observed_position'));
        $this->assertTrue(array_column($competitors, 'place_id') !== []);
        $this->assertTrue(array_column($competitors, 'business_name') !== [(string) $location->name]);
    }

    public function test_current_recurrence_considered_in_competitor_brief(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');
        foreach ([$termA, $termB] as $term) {
            $near = $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 3);
            $market = $this->snapshot($term, 'market_reference', found: true, position: 5, hoursAgo: 2);
            $this->createResult($near, 1, (string) $location->name, $this->placeId(), isTarget: true);
            $this->createResult($near, 2, 'Recurring Rival', 'place-recurring');
            $this->createResult($market, 1, (string) $location->name, $this->placeId(), isTarget: true);
            $this->createResult($market, 2, 'Recurring Rival', 'place-recurring');
        }

        $decision = $this->decision($location);
        $competitor = $decision['relevant_competitors'][0];

        $this->assertSame('Recurring Rival', $competitor['business_name']);
        $this->assertSame(2, $competitor['current_tracked_term_recurrence']);
    }

    public function test_historical_only_competitor_does_not_appear_in_brief(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $oldMarket = $this->snapshot($term, 'market_reference', found: true, position: 31, hoursAgo: 120);
        $this->createResult($oldMarket, 31, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($oldMarket, 1, 'Ancient Rival', 'place-ancient');
        $market = $this->snapshot($term, 'market_reference', found: true, position: 31, hoursAgo: 1);
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $this->createResult($market, 31, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($market, 1, 'Current Rival', 'place-current');

        $competitors = $this->decision($location)['relevant_competitors'];

        $this->assertSame(['Current Rival'], array_column($competitors, 'business_name'));
    }

    public function test_review_and_rating_differences_factual(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $market = $this->snapshot($term, 'market_reference', found: true, position: 31, hoursAgo: 1);
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);
        $this->profile($location, rating: 4.2, reviews: 3627);
        $this->createResult($market, 31, (string) $location->name, $this->placeId(), isTarget: true);
        $this->createResult($market, 1, 'No 75 Cocktail Bar', 'place-no75', rating: 4.7, votes: 44);
        $this->createResult($market, 2, 'The Junto: Attic Bar', 'place-junto', rating: 4.4, votes: 242);

        $decision = $this->decision($location);
        $differences = $decision['controllable_differences'];
        $review = collect($differences)->firstWhere('type', 'review_count_difference');
        $rating = collect($differences)->firstWhere('type', 'rating_difference');

        $this->assertSame(3627, $review['our_business']);
        $this->assertSame(44, $review['competitor_value']);
        $this->assertSame(3583, $review['difference']);
        $this->assertSame(4.2, $rating['our_business']);
        $this->assertSame(4.7, $rating['competitor_value']);
        $this->assertTrue($rating['significant']);
        $juntoRating = collect($differences)->first(fn (array $d): bool => $d['type'] === 'rating_difference' && $d['competitor'] === 'The Junto: Attic Bar');
        $this->assertFalse($juntoRating['significant']);
    }

    public function test_no_causal_ranking_claim_or_keyword_stuffing(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 1, previousMarket: 29);

        $decision = $this->decision($location);
        $texts = implode(' ', [
            $decision['recommendation_text'],
            $decision['priority_reason'],
            $decision['why_it_matters'],
            implode(' ', $decision['findings']),
        ]);

        foreach (['because', 'outrank', 'ranks above', 'beats you', 'put \'', 'everywhere', 'caused your'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, strtolower($texts), "Forbidden phrase: {$forbidden}");
        }
    }

    public function test_recommendation_type_bounded_and_no_clear_action_safe(): void
    {
        $allowed = [
            LocalVisibilityManagerDecisionService::RECOMMENDATION_MONITOR,
            LocalVisibilityManagerDecisionService::RECOMMENDATION_REVIEW_GROWTH_OPPORTUNITY,
            LocalVisibilityManagerDecisionService::RECOMMENDATION_PROFILE_COMPLETENESS_OPPORTUNITY,
            LocalVisibilityManagerDecisionService::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY,
            LocalVisibilityManagerDecisionService::RECOMMENDATION_CATEGORY_REVIEW_REQUIRED,
            LocalVisibilityManagerDecisionService::RECOMMENDATION_NO_CLEAR_ACTION,
        ];

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31);
        $this->profile($location, rating: 4.2, reviews: 3627, complete: true);

        $decision = $this->decision($location);
        $this->assertContains($decision['recommendation_type'], $allowed);

        $noData = $this->decision($this->visibilityLocation($this->createTenant()));
        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA, $noData['state']);
        $this->assertSame(LocalVisibilityManagerDecisionService::RECOMMENDATION_NO_CLEAR_ACTION, $noData['recommendation_type']);
    }

    public function test_can_prepare_action_does_not_execute_work(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31);
        $this->profile($location, rating: 4.2, reviews: 3627, complete: true);
        // Stale posting cadence makes CONTENT_RELEVANCE supportable.
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'days_since_latest_post' => 120,
            'synced_at' => now(),
        ]);

        $before = LocationSeoSuggestion::query()->count();
        $decision = $this->decision($location);

        $this->assertSame(LocalVisibilityManagerDecisionService::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY, $decision['recommendation_type']);
        $this->assertTrue($decision['can_greplio_prepare_action']);
        $this->assertSame('content_preparation', $decision['future_action_type']);
        $this->assertSame($before, LocationSeoSuggestion::query()->count());
        Http::assertNothingSent();
    }

    public function test_partial_origin_data_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'near_premises', found: true, position: 1, hoursAgo: 1);

        $decision = $this->decision($location);

        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA, $decision['state']);
        $this->assertNull($decision['market_position']);
        $this->assertNull($decision['position_gap']);
    }

    public function test_provider_failure_state_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->snapshot($term, 'market_reference', found: false, position: null, hoursAgo: 1, status: LocationVisibilitySnapshot::STATUS_PROVIDER_ERROR);

        $decision = $this->decision($location);

        $this->assertSame(LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA, $decision['state']);
        $this->assertNull($decision['position_gap']);
        $this->assertStringNotContainsString('Not found', $decision['priority_reason']);
    }

    public function test_stale_observations_do_not_produce_current_claims(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 24 * 20, previousMarket: 29);

        $decision = $this->decision($location);
        $this->assertSame(LocalVisibilityManagerDecisionService::FRESHNESS_STALE, $decision['observation_freshness']);

        $signal = app(LocalVisibilityManagerDecisionService::class)->dashboardSignal($tenant, $this->userFor($tenant), [(int) $location->id]);
        $this->assertNull($signal);
    }

    public function test_dashboard_single_meaningful_signal(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 1, previousMarket: 29);
        $user = $this->adminFor($tenant);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertTrue($brief['metrics']['visibility_signal_present']);
        $this->assertSame('bars jersey city', $brief['metrics']['visibility_priority_query']);
        $this->assertSame('local_visibility', $brief['next_opportunity']['link']);
    }

    public function test_dashboard_no_signal_when_only_strong_both(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'rooftop bar jersey city');
        $this->dualSnapshots($term, near: 1, market: 1);
        $user = $this->adminFor($tenant);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertFalse($brief['metrics']['visibility_signal_present']);
        $this->assertNull($brief['next_opportunity']);
    }

    public function test_dashboard_signal_does_not_duplicate_stronger_customer_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 1, previousMarket: 29);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);
        $user = $this->adminFor($tenant);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertNotSame('local_visibility', $brief['next_opportunity']['link'] ?? null);
    }

    public function test_page_shows_manager_above_existing_evidence(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31, marketHoursAgo: 1, previousMarket: 29);
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        // Step 31B.2 — the page is the portfolio view; the manager detail lives
        // in the "Review details" slide-over. The two geographic views are named
        // in customer language, never internal origin roles.
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringContainsString('Near your business', $html);
        $this->assertStringContainsString('Across your area', $html);
        $this->assertStringNotContainsString('Local Visibility Manager', $html);
        $this->assertStringNotContainsString('near_premises', $html);
        Http::assertNothingSent();
    }

    public function test_tenant_and_location_access_isolation(): void
    {
        $tenantA = $this->createTenant();
        $locationA = $this->visibilityLocation($tenantA);
        $termA = $this->term($locationA, 'bars jersey city');
        $this->dualSnapshots($termA, near: 1, market: 31);

        $tenantB = $this->createTenant();
        $locationB = $this->visibilityLocation($tenantB);
        $termB = $this->term($locationB, 'cocktail bar jersey city');
        $this->dualSnapshots($termB, near: 1, market: 8);

        $service = app(LocalVisibilityManagerDecisionService::class);
        $decisionsA = $service->decisionsForLocations($tenantA, [(int) $locationA->id, (int) $locationB->id]);
        $this->assertSame([$locationA->id], $decisionsA->pluck('location_id')->all());

        $restricted = $this->createUser($tenantA);
        $signal = $service->dashboardSignal($tenantA, $restricted, [(int) $locationA->id]);
        $this->assertNull($signal);
    }

    public function test_empty_tenant_safe(): void
    {
        $tenant = $this->createTenant();
        $brief = app(LocalVisibilityManagerDecisionService::class)->briefFor($tenant, $this->adminFor($tenant), []);

        $this->assertSame([], $brief['decisions']);
        $this->assertSame(0, $brief['locations_with_sufficient_data']);
        Http::assertNothingSent();
    }

    public function test_manager_never_writes_to_existing_systems(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31);
        $this->profile($location, rating: 4.2, reviews: 3627, complete: true);

        $before = [
            'posts' => LocationSeoSuggestion::query()->count(),
            'reviews' => Review::query()->count(),
            'snapshots' => LocationVisibilitySnapshot::query()->count(),
        ];

        $this->decision($location);
        $this->assertSame($before, [
            'posts' => LocationSeoSuggestion::query()->count(),
            'reviews' => Review::query()->count(),
            'snapshots' => LocationVisibilitySnapshot::query()->count(),
        ]);
        Http::assertNothingSent();
    }

    private function decision(Location $location): array
    {
        return app(LocalVisibilityManagerDecisionService::class)->decisionFor($location);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function userFor(Tenant $tenant): User
    {
        return $this->adminFor($tenant);
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function visibilityLocation(Tenant $tenant): Location
    {
        return Location::factory()->create([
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
    }

    private function placeId(): string
    {
        return 'ChIJS41uHKlQwokRw7d-cj2eWew';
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

    private function dualSnapshots(
        LocationVisibilityTerm $term,
        int $near,
        int $market,
        int $marketHoursAgo = 1,
        ?int $previousMarket = null,
    ): void {
        if ($previousMarket !== null) {
            $previous = $this->snapshot($term, 'market_reference', found: true, position: $previousMarket, hoursAgo: $marketHoursAgo + 24);
            $this->createResult($previous, $previousMarket, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        }
        $nearSnapshot = $this->snapshot($term, 'near_premises', found: true, position: $near, hoursAgo: $marketHoursAgo + 1);
        $marketSnapshot = $this->snapshot($term, 'market_reference', found: true, position: $market, hoursAgo: $marketHoursAgo);
        $this->createResult($nearSnapshot, $near, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        $this->createResult($marketSnapshot, $market, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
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
        ?float $rating = null,
        ?int $votes = null,
    ): LocationVisibilityResult {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'rating_value' => $rating,
            'votes_count' => $votes,
            'is_target' => $isTarget,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
    }

    private function profile(Location $location, float $rating, int $reviews, bool $complete = true): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => $rating,
            'review_count' => $reviews,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'website' => $complete ? 'https://example.com' : null,
            'phone' => $complete ? '+1551-256-7850' : null,
            'work_hours' => $complete ? ['timetable' => []] : null,
            'description' => $complete ? 'Rooftop lounge.' : null,
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ]);
    }
}
