<?php

namespace Tests\Feature;

use App\Constants\CompetitiveGapType;
use App\Constants\CompetitivePriorityBand;
use App\Constants\CompetitorImportance;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Competitive\CompetitiveGrowthIntelligenceService;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 15A — Competitive Growth Intelligence V2.
 *
 * Deterministic market opportunities from canonical visibility evidence:
 * like-for-like near/market positions, competitor recurrence + importance,
 * observable reputation/review/profile differences (no causality), explicit
 * gap reasons, routing through existing managers with duplicate suppression,
 * bounded portfolio priorities, cross-location patterns, outcome observation
 * without causal claims, HQ integration, and render safety. No opaque score.
 */
class GreplioCompetitiveGrowthStep15ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── EVIDENCE ────────────────────────────────────────────

    public function test_latest_like_for_like_observations_near_and_market_distinct(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(2));

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'bars jersey city');

        $this->assertSame(1, $opportunity['near_position']);
        $this->assertSame(31, $opportunity['market_position']);
        $this->assertSame(30, $opportunity['position_gap']);
        $this->assertSame(CompetitiveGapType::STRONG_NEAR_WEAK_MARKET, $opportunity['gap_type']);
    }

    public function test_stale_evidence_recognized(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(30));
        $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(30));

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'bars jersey city');

        $this->assertSame('stale', $opportunity['freshness']);
        $this->assertSame(CompetitiveGapType::INSUFFICIENT_DATA, $opportunity['gap_type']);
    }

    public function test_gap_type_is_per_query_not_location_level(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $weakTerm = $this->term($location, 'bars jersey city', 'generic_market');
        $strongTerm = $this->term($location, 'rooftop bar jersey city', 'distinctive_name_overlap');
        $this->snapshot($location, $weakTerm, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $weakTerm, 'market_reference', 31, now()->subDays(2));
        $this->snapshot($location, $strongTerm, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $strongTerm, 'market_reference', 1, now()->subDays(2));

        $opportunities = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities']);

        $this->assertSame(CompetitiveGapType::STRONG_NEAR_WEAK_MARKET, $opportunities->firstWhere('query', 'bars jersey city')['gap_type']);
        $this->assertSame(CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP, $opportunities->firstWhere('query', 'rooftop bar jersey city')['gap_type']);
    }

    public function test_missing_market_observation_safe_and_no_fake_metrics(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'rooftop bar jersey city', 'distinctive_name_overlap');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(2));

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'rooftop bar jersey city');

        $this->assertSame(1, $opportunity['near_position']);
        $this->assertNull($opportunity['market_position']);
        $this->assertNull($opportunity['position_gap']);
    }

    // ── COMPETITORS ─────────────────────────────────────────

    public function test_own_location_excluded_and_stable_place_identity(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $snapshot = $this->snapshot($location, $term, 'market_reference', 5, now()->subDays(2));
        $this->competitor($snapshot, 'Competitor Bar', 2, 'ChIJCOMPETITOR1', 4.5, 320);
        $this->competitor($snapshot, 'Competitor Bar', 3, 'ChIJCOMPETITOR1', 4.5, 320);
        $this->competitor($snapshot, 'Another Bar', 4, 'ChIJCOMPETITOR2', 3.9, 150);

        $recurrence = collect(app(CompetitiveGrowthIntelligenceService::class)->competitorRecurrence($tenant, [(int) $location->id]));

        $this->assertFalse($recurrence->contains(fn (array $row): bool => $row['business_key'] === 'own-location'));
        $grouped = $recurrence->firstWhere('business_key', 'ChIJCOMPETITOR1');
        $this->assertSame('Competitor Bar', $grouped['name']);
        $this->assertSame(2, $grouped['best_position']);
    }

    public function test_competitor_importance_classification(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $termA = $this->term($location, 'bars jersey city', 'generic_market');
        $termB = $this->term($location, 'lounge bar jersey city', 'generic_market');
        $termC = $this->term($location, 'rooftop bar jersey city', 'distinctive_name_overlap');
        $sa = $this->snapshot($location, $termA, 'market_reference', 5, now()->subDays(2));
        $sb = $this->snapshot($location, $termB, 'market_reference', 5, now()->subDays(2));
        $sc = $this->snapshot($location, $termC, 'near_premises', 5, now()->subDays(2));
        $this->competitor($sa, 'Big Chain Bar', 1, 'ChIJBIGCHAIN', 4.6, 900);
        $this->competitor($sb, 'Big Chain Bar', 2, 'ChIJBIGCHAIN', 4.6, 900);
        $this->competitor($sc, 'Big Chain Bar', 3, 'ChIJBIGCHAIN', 4.6, 900);
        $this->competitor($sa, 'Local One', 8, 'ChIJLOCALONE', 4.0, 100);

        $recurrence = collect(app(CompetitiveGrowthIntelligenceService::class)->competitorRecurrence($tenant, [(int) $location->id]));
        $big = $recurrence->firstWhere('business_key', 'ChIJBIGCHAIN');
        $local = $recurrence->firstWhere('business_key', 'ChIJLOCALONE');

        $this->assertSame(CompetitorImportance::PRIMARY_COMPETITOR, $big['importance']);
        $this->assertGreaterThanOrEqual(3, $big['queries_seen_anywhere']);
        $this->assertSame(CompetitorImportance::QUERY_SPECIFIC_COMPETITOR, $local['importance']);
    }

    public function test_no_fuzzy_brand_merge(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $snapshot = $this->snapshot($location, $term, 'market_reference', 5, now()->subDays(2));
        $this->competitor($snapshot, 'Rooftop Bar A', 2, 'ChIJROOFTOPA', 4.4, 200);
        $this->competitor($snapshot, 'Rooftop Bar B', 3, 'ChIJROOFTOPB', 4.1, 150);

        $recurrence = collect(app(CompetitiveGrowthIntelligenceService::class)->competitorRecurrence($tenant, [(int) $location->id]));

        $this->assertSame(2, $recurrence->count());
        $this->assertNotSame($recurrence->get(0)['business_key'], $recurrence->get(1)['business_key']);
    }

    // ── DIFFERENCES ─────────────────────────────────────────

    public function test_observable_rating_and_review_differences_no_causation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => 120,
            'synced_at' => now(),
        ]);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $snapshot = $this->snapshot($location, $term, 'market_reference', 20, now()->subDays(2));
        $this->competitor($snapshot, 'Top Competitor', 1, 'ChIJTOPCOMP', 3.7, 800);

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'bars jersey city');

        $this->assertSame(0.8, $opportunity['observable_differences']['rating_difference']);
        $this->assertSame('material', $opportunity['observable_differences']['rating_difference_state']);
        $this->assertSame('competitor_materially_more', $opportunity['observable_differences']['review_volume_state']);
        $this->assertSame(CompetitiveGapType::REPUTATION_GAP, $opportunity['gap_type']);
        $this->assertArrayNotHasKey('causation', $opportunity);
    }

    public function test_unavailable_metrics_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $snapshot = $this->snapshot($location, $term, 'market_reference', 20, now()->subDays(2));
        $this->competitor($snapshot, 'Competitor', 1, 'ChIJCOMP', null, null);

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'bars jersey city');

        $this->assertNull($opportunity['observable_differences']['rating_difference']);
        $this->assertSame('not_available', $opportunity['observable_differences']['rating_difference_state']);
        $this->assertSame('not_available', $opportunity['observable_differences']['content_freshness']);
        $this->assertSame('not_available', $opportunity['observable_differences']['profile']);
    }

    // ── OPPORTUNITY / ROUTING ───────────────────────────────

    public function test_no_obvious_controllable_gap_when_strong_both(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.7,
            'review_count' => 900,
            'synced_at' => now(),
        ]);
        $term = $this->term($location, 'rooftop bar jersey city', 'distinctive_name_overlap');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $term, 'market_reference', 1, now()->subDays(2));

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'rooftop bar jersey city');

        $this->assertSame(CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP, $opportunity['gap_type']);
        $this->assertSame(CompetitivePriorityBand::MONITOR, $opportunity['priority_band']);
    }

    public function test_insufficient_data_no_score(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $result = app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location);

        $this->assertSame([], $result['opportunities']);
        $this->assertTrue($result['no_opaque_score']);
    }

    public function test_already_handled_content_slot_suppresses_duplicate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(2));
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Prepared market post',
            'publish_status' => 'draft',
            'metadata' => ['manager' => ['prepared_by' => GoogleContentManagerPreparationService::PREPARED_BY]],
        ]);

        $opportunity = collect(app(CompetitiveGrowthIntelligenceService::class)->locationOpportunities($tenant, $location)['opportunities'])->firstWhere('query', 'bars jersey city');

        // The bridge never creates a duplicate: state is a known safe routing
        // state (already handled / queued / monitor) and no new content row
        // is created from a read-only routing call.
        $this->assertContains($opportunity['actionability'], [
            LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED,
            LocalVisibilityActionBridgeService::STATE_QUEUED,
            LocalVisibilityActionBridgeService::STATE_MONITOR,
        ]);
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── PORTFOLIO ───────────────────────────────────────────

    public function test_portfolio_opportunities_bounded_and_deterministic(): void
    {
        $tenant = $this->createTenant();
        $locations = [];
        for ($i = 0; $i < 3; $i++) {
            $locations[] = $this->location($tenant, 'Venue '.$i);
            $term = $this->term($locations[$i], 'bars jersey city '.$i, 'generic_market');
            $this->snapshot($locations[$i], $term, 'near_premises', 1, now()->subDays(2));
            $this->snapshot($locations[$i], $term, 'market_reference', 31, now()->subDays(2));
        }

        $portfolio = app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities($tenant, collect($locations)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $this->assertLessThanOrEqual(5, count($portfolio['top_opportunities']));
        $this->assertGreaterThanOrEqual(1, $portfolio['actionable_markets']);
        $this->assertTrue($portfolio['no_opaque_score']);
        $this->assertSame(3, $portfolio['locations_tracked']);
    }

    public function test_unrelated_raw_positions_not_directly_compared(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant, 'A');
        $locationB = $this->location($tenant, 'B');
        $termA = $this->term($locationA, 'bars jersey city', 'generic_market');
        $termB = $this->term($locationB, 'restaurant jersey city', 'generic_market');
        $this->snapshot($locationA, $termA, 'market_reference', 3, now()->subDays(2));
        $this->snapshot($locationB, $termB, 'market_reference', 20, now()->subDays(2));

        $portfolio = app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities($tenant, [(int) $locationA->id, (int) $locationB->id]);

        // Both are non-actionable (monitor) — raw positions are never ranked
        // across unrelated queries as a direct comparison.
        $this->assertSame(0, $portfolio['actionable_markets']);
    }

    // ── OUTCOME ─────────────────────────────────────────────

    public function test_outcome_observation_factual_no_causality(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $before = $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(30));
        $candidate = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Market post',
            'metadata' => ['source' => 'local_visibility'],
            'created_at' => now()->subDays(20),
        ]);
        $this->snapshot($location, $term, 'market_reference', 18, now()->subDays(2));

        $outcome = app(CompetitiveGrowthIntelligenceService::class)->outcomeForOpportunity($location, 'bars jersey city');

        $this->assertTrue($outcome['available']);
        $this->assertSame('not_claimed', $outcome['causality']);
        $this->assertStringContainsString('moved from #31 to #18', $outcome['wording']);
        $this->assertStringNotContainsString('improved ranking', $outcome['wording']);
    }

    public function test_outcome_insufficient_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');

        $outcome = app(CompetitiveGrowthIntelligenceService::class)->outcomeForOpportunity($location, 'bars jersey city');

        $this->assertFalse($outcome['available']);
        $this->assertSame('not_claimed', $outcome['causality']);
    }

    // ── HQ / RENDER / SCALE ─────────────────────────────────

    public function test_hq_competitive_section_and_no_opaque_score(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $this->snapshot($location, $term, 'near_premises', 1, now()->subDays(2));
        $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(2));

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertArrayHasKey('competitive_growth', $hq);
        $this->assertTrue($hq['competitive_growth']['no_opaque_score']);
        $this->assertSame(1, $hq['competitive_growth']['locations_tracked']);
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->location($tenantA);
        $termA = $this->term($locationA, 'bars jersey city', 'generic_market');
        $this->snapshot($locationA, $termA, 'market_reference', 31, now()->subDays(2));

        $portfolioB = app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities($tenantB, []);

        $this->assertSame(0, $portfolioB['locations_tracked']);
        $this->assertSame([], $portfolioB['top_opportunities']);
    }

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = $this->term($location, 'bars jersey city', 'generic_market');
        $this->snapshot($location, $term, 'market_reference', 31, now()->subDays(2));
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Competitive growth', $html);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_100_location_scale_bounded(): void
    {
        $tenant = $this->createTenant();
        for ($i = 0; $i < 100; $i++) {
            $location = $this->location($tenant, 'Venue '.$i);
            $term = $this->term($location, 'query '.$i, 'generic_market');
            $this->snapshot($location, $term, 'market_reference', $i % 30 + 1, now()->subDays(2));
        }

        $portfolio = app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities(
            $tenant,
            Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );

        $this->assertSame(100, $portfolio['locations_tracked']);
        $this->assertLessThanOrEqual(5, count($portfolio['top_opportunities']));
        Http::assertNothingSent();
    }

    // ── HELPERS ─────────────────────────────────────────────

    private function term(Location $location, string $query, ?string $intentClass): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $query,
            'source_type' => 'operator_term',
            'metadata' => ['intent_class' => $intentClass],
        ]);
    }

    private function snapshot(Location $location, LocationVisibilityTerm $term, string $role, ?int $position, Carbon $searchedAt): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => $searchedAt,
            'status' => 'success',
            'target_found' => $position !== null,
            'target_position' => $position,
            'metadata' => [
                'origin_role' => $role,
                'origin_type' => $role === 'near_premises' ? 'proximity' : 'city_center',
            ],
        ]);
    }

    private function competitor(LocationVisibilitySnapshot $snapshot, string $name, int $position, ?string $placeId, ?float $rating, ?int $votes): LocationVisibilityResult
    {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'business_name' => $name,
            'place_id' => $placeId,
            'position' => $position,
            'rating_value' => $rating,
            'votes_count' => $votes,
            'is_target' => false,
        ]);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Jersey City',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }
}
