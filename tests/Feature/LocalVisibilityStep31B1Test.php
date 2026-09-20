<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Dto\LocalVisibilityOrigin;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityLocationTruthService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 31B.1 — location truth, wrong-market exclusion, readiness truth and cost
 * arithmetic. No provider call is made anywhere in this suite.
 */
class LocalVisibilityStep31B1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_a_city_that_contradicts_the_verified_profile_is_a_conflict(): void
    {
        [$tenant] = $this->actor();
        /* The stored city says Miami while the verified profile says Iași. */
        $location = $this->location($tenant, 'Berăria Veche', 'Miami');
        $this->profile($location, 'Strada Sărărie 212, 700452 Iași');

        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);

        $this->assertSame(LocalVisibilityLocationTruthService::STATE_CONFLICT, $truth['state']);
        $this->assertSame('miami', $truth['stored_city']);
        $this->assertSame('iasi', $truth['verified_city']);
        /* The verified profile wins: this is the market Greplio may measure. */
        $this->assertSame('iasi', $truth['trusted_city']);
        $this->assertSame('Location information needs review', $truth['customer_message']);
    }

    public function test_a_conflict_cannot_generate_searches_or_measure(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Conflicted Location', 'Miami');
        $this->profile($location, 'Strada Sărărie 212, 700452 Iași');

        $this->assertSame([], app(LocationVisibilityTermService::class)->deriveTerms($location));

        $outcome = app(LocalVisibilityScanService::class)->scan(
            $tenant,
            $location,
            [],
            3,
            false,
            LocalVisibilityOrigin::nearPremises((float) $location->latitude, (float) $location->longitude, '14z'),
        );

        $this->assertSame('blocked', $outcome['status']);
        $this->assertSame('location_context_CONFLICT', $outcome['reason']);
        $this->assertSame(0, $outcome['provider_requests']);
        $this->assertSame(0, LocationVisibilityTerm::query()->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_a_trusted_location_derives_searches_from_its_verified_market(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche', 'Iași');
        $this->profile($location, 'Strada Sărărie 212, 700452 Iași');

        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);
        $terms = app(LocationVisibilityTermService::class)->deriveTerms($location);

        $this->assertSame(LocalVisibilityLocationTruthService::STATE_TRUSTED, $truth['state']);
        $this->assertNotSame([], $terms);

        foreach ($terms as $term) {
            $this->assertStringContainsString('iasi', $term['term']);
            $this->assertStringNotContainsString('miami', $term['term']);
        }

        /* The market reference follows the trusted geography. */
        $this->assertSame(
            'Iași,Romania',
            app(LocalVisibilityMarketReferenceService::class)->resolveFor($location)?->locationName,
        );
    }

    public function test_wrong_market_observations_never_enter_canonical_metrics(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Trusted Location', 'Iași');
        $this->profile($location, 'Strada Neculau 2, 700522 Iași');
        $term = $this->term($location, 'restaurant iasi');

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        /* A wrong-market search and observation after the Step 31B.1 repair. */
        $wrongTerm = $this->term($location, 'restaurant miami');
        $wrongTerm->forceFill(['is_active' => false])->save();
        $wrong = $this->snapshot($location, $wrongTerm, ['target_found' => false, 'target_position' => null]);
        $wrong->forceFill([
            'invalidated_at' => now(),
            'invalidated_reason' => 'wrong_market_measurement:stored_city_contradicts_verified_profile',
        ])->save();

        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);
        $row = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows'][0];

        $this->assertSame(3, $metrics['observations_count'], 'Invalidated measurements are excluded.');
        $this->assertSame(3, $metrics['found_observations']);
        $this->assertNotContains('restaurant miami', array_column($metrics['searches'], 'term'));
        $this->assertSame(LocalVisibilityPortfolioService::STATE_STRONG, $row['near_state']);
    }

    public function test_changing_the_trusted_geography_invalidates_the_fingerprint(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Fingerprint Location', 'Iași');
        $this->profile($location, 'Strada Neculau 2, 700522 Iași');
        $term = $this->term($location, 'restaurant iasi');

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);
        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $before = $engine->fingerprint($metrics);

        /* Same measurements, different trusted market. */
        $changed = $metrics;
        $changed['trusted_geography'] = 'cluj-napoca';
        $after = $engine->fingerprint($changed);

        $this->assertNotSame($before, $after);
    }

    public function test_portfolio_readiness_counts_reflect_both_views(): void
    {
        [$tenant, $user] = $this->actor();

        $full = $this->location($tenant, 'Both Views', 'Iași');
        $this->profile($full, 'Strada Neculau 2, 700522 Iași');
        $term = $this->term($full, 'restaurant iasi');

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($full, $term, ['target_found' => true, 'target_position' => $position]);
            $this->snapshot($full, $term, ['target_found' => true, 'target_position' => $position, 'market_reference' => true]);
        }

        $nearOnly = $this->location($tenant, 'Near Only', 'Iași');
        $this->profile($nearOnly, 'Strada Necarilor 1, 700522 Iași');
        $nearTerm = $this->term($nearOnly, 'restaurant iasi');

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($nearOnly, $nearTerm, ['target_found' => true, 'target_position' => $position]);
        }

        $conflict = $this->location($tenant, 'Conflicted', 'Miami');
        $this->profile($conflict, 'Strada Sărărie 212, 700452 Iași');

        $summary = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['summary'];

        $this->assertSame(3, $summary['locations_total']);
        $this->assertSame(2, $summary['near_view_ready']);
        $this->assertSame(1, $summary['area_view_ready']);
        $this->assertSame(1, $summary['full_visibility_ready']);
        $this->assertSame(2, $summary['gathering_data']);
        $this->assertSame(1, $summary['location_review_needed']);
        $this->assertGreaterThanOrEqual(0, $summary['trend_ready']);
    }

    public function test_cost_projection_arithmetic_is_explicit(): void
    {
        config()->set('services.greplio.local_visibility.max_terms_per_location', 3);

        [$tenant, $user] = $this->actor();
        $trusted = $this->location($tenant, 'Costed Location', 'Iași');
        $this->profile($trusted, 'Strada Neculau 2, 700522 Iași');

        $conflict = $this->location($tenant, 'Conflicted Cost', 'Miami');
        $this->profile($conflict, 'Strada Sărărie 212, 700452 Iași');

        $cost = app(LocalVisibilityPortfolioService::class)->costProjection(
            collect(app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows']),
        );

        /* 1 eligible location × 3 searches × 2 views = 6 calls/week. */
        $this->assertSame(1, $cost['eligible_locations']);
        $this->assertSame(3, $cost['searches_per_location']);
        $this->assertSame(2, $cost['views']);
        $this->assertSame(6, $cost['max_calls_per_week']);
        $this->assertSame(6, $cost['current_expected_calls_per_week']);
        $this->assertSame(0.012, $cost['cost_per_week']);
        $this->assertSame(4.35, $cost['runs_per_month']);
        $this->assertSame(round(0.012 * 4.35, 4), $cost['projected_monthly_cost']);
        $this->assertStringContainsString('eligible_locations × searches_per_location × views', $cost['formula']);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name, string $city): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => $city,
            'state' => 'IS',
            'country' => 'RO',
            'latitude' => 47.1814853,
            'longitude' => 27.5722627,
        ]);
    }

    private function profile(Location $location, string $address): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => (string) $location->name,
            'address' => $address,
            'primary_category' => 'restaurant',
            'synced_at' => now(),
        ]);
    }

    private function term(Location $location, string $term): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => 'explicit',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function snapshot(Location $location, LocationVisibilityTerm $term, array $attributes = []): LocationVisibilitySnapshot
    {
        $market = (bool) ($attributes['market_reference'] ?? false);
        unset($attributes['market_reference']);

        return LocationVisibilitySnapshot::query()->create($attributes + [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'search_origin_latitude' => $market ? null : (float) $location->latitude,
            'search_origin_longitude' => $market ? null : (float) $location->longitude,
            'search_origin_label' => $market ? 'market_reference:location_name:Iași,Romania' : 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => 1,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }
}
