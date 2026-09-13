<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Widgets\GreplioReviewActivityChart;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GreplioDashboardMetricReconciliationStep24A21Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_risky_high_star_reviews_are_not_counted_as_low_star(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $location = $locations[0];

        $this->review($location, rating: 1, createdAt: now()->subDays(2));
        $this->review($location, rating: 2, createdAt: now()->subDays(3));
        // The Step 24A.2 discrepancy case: a 5★ review flagged as risky.
        $this->review($location, rating: 5, createdAt: now()->subDays(4), risky: true);

        $service = app(GreplioExecutiveDashboardService::class);
        $kpis = $service->kpis($tenant, $user, [$location->id], '30d');
        $lowStar = collect($kpis)->firstWhere('key', 'low_star');
        $distribution = $service->distribution($tenant, [$location->id], '30d');
        $row = $service->locations($tenant, $user, [$location->id], '30d')[0];

        $this->assertSame('2', $lowStar['value'], 'Only 1★+2★ reviews are low-star; risky 5★ rows are not.');
        $this->assertStringContainsString('67% of observed reviews', $lowStar['context']);
        $this->assertSame(67, $distribution['period_low_star_percent']);
        $this->assertSame(2, $row['low_star_reviews']);
    }

    public function test_low_star_numerator_and_denominator_are_identical_across_surfaces(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        foreach (range(1, 4) as $i) {
            $this->review($locations[0], rating: 1, createdAt: now()->subDays($i));
        }
        foreach (range(1, 6) as $i) {
            $this->review($locations[1], rating: 5, createdAt: now()->subDays($i));
        }
        $this->review($locations[1], rating: 2, createdAt: now()->subDays(2));

        $service = app(GreplioExecutiveDashboardService::class);
        $ids = collect($locations)->pluck('id')->all();
        $kpis = $service->kpis($tenant, $user, $ids, '30d');
        $distribution = $service->distribution($tenant, $ids, '30d');
        $rows = $service->locations($tenant, $user, $ids, '30d');

        $kpiLowStar = (int) collect($kpis)->firstWhere('key', 'low_star')['value'];
        $rowLowStar = collect($rows)->sum('low_star_reviews');

        $this->assertSame(5, $kpiLowStar);
        $this->assertSame($kpiLowStar, $rowLowStar, 'Portfolio low-star must equal the sum of location values.');
        $this->assertSame((int) round(($kpiLowStar / 11) * 100), $distribution['period_low_star_percent']);
    }

    public function test_period_totals_reconcile_between_portfolio_and_locations(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        $this->review($locations[0], rating: 5, createdAt: now()->subDays(1));
        $this->review($locations[0], rating: 1, createdAt: now()->subDays(2));
        $this->review($locations[1], rating: 4, createdAt: now()->subDays(3));
        $this->review($locations[2], rating: 2, createdAt: now()->subDays(4));

        $service = app(GreplioExecutiveDashboardService::class);
        $ids = collect($locations)->pluck('id')->all();
        $rows = $service->locations($tenant, $user, $ids, '30d');

        $this->assertSame(4, collect($rows)->sum('new_reviews'));
        $this->assertSame(2, collect($rows)->sum('low_star_reviews'));

        $activity = app(GreplioDashboardTrendService::class)->reviewActivity((int) $tenant->id, $ids, '30d');
        $this->assertSame(collect($rows)->sum('new_reviews'), $activity['total_count']);
        $this->assertSame(collect($rows)->sum('low_star_reviews'), $activity['low_star_count']);
    }

    public function test_owner_total_growth_card_and_locations_use_summed_owner_totals(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        // A: 100 → 110; B: 1000 → 1005. Summed: 1100 → 1115 (+15 / +1.4%).
        $this->ownerSnapshot($locations[0], reviewCount: 100, syncedAt: now()->subDays(40));
        $this->ownerSnapshot($locations[0], reviewCount: 110, syncedAt: now()->subMinutes(5));
        $this->ownerSnapshot($locations[1], reviewCount: 1000, syncedAt: now()->subDays(40));
        $this->ownerSnapshot($locations[1], reviewCount: 1005, syncedAt: now()->subMinutes(4));

        $service = app(GreplioExecutiveDashboardService::class);
        $ids = collect($locations)->pluck('id')->all();
        $growthCard = collect($service->kpis($tenant, $user, $ids, '30d'))->firstWhere('key', 'new_reviews');

        $this->assertSame('+15', $growthCard['value']);
        $this->assertSame('Total review growth', $growthCard['label']);
        $this->assertStringContainsString('+1.4%', $growthCard['context']);
        $this->assertSame('positive', $growthCard['semantic']);

        $rows = collect($service->locations($tenant, $user, $ids, '30d'));
        $this->assertSame(10, $rows->firstWhere('location_id', $locations[0]->id)['review_growth_absolute']);
        $this->assertSame(5, $rows->firstWhere('location_id', $locations[1]->id)['review_growth_absolute']);
        $this->assertSame(10.0, (float) $rows->firstWhere('location_id', $locations[0]->id)['review_growth_percent']);
        $this->assertSame(0.5, (float) $rows->firstWhere('location_id', $locations[1]->id)['review_growth_percent']);
    }

    public function test_period_boundary_is_canonical_start_of_day_in_app_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-13 12:00:00'));

        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $location = $locations[0];

        // Exactly at the 30-day start instant (2026-08-14 00:00:00).
        $this->review($location, rating: 1, createdAt: Carbon::parse('2026-08-14 00:00:00'));
        // One second before the boundary must be excluded.
        $this->review($location, rating: 1, createdAt: Carbon::parse('2026-08-13 23:59:59'));

        $service = app(GreplioExecutiveDashboardService::class);
        $lowStar = collect($service->kpis($tenant, $user, [$location->id], '30d'))->firstWhere('key', 'low_star');

        $this->assertSame('1', $lowStar['value']);
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_review_identity_is_deduped_by_provider_external_id(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $location = $locations[0];

        $externalId = 'dedupe-review-'.Str::random(6);
        $this->review($location, rating: 1, createdAt: now()->subDay(), externalId: $externalId);

        $duplicateBlocked = false;

        try {
            $this->review($location, rating: 1, createdAt: now()->subDay(), externalId: $externalId);
        } catch (UniqueConstraintViolationException) {
            $duplicateBlocked = true;
        }

        $this->assertTrue($duplicateBlocked, 'Canonical review identity must prevent duplicate rows.');
        $lowStar = collect(app(GreplioExecutiveDashboardService::class)->kpis($tenant, $user, [$location->id], '30d'))
            ->firstWhere('key', 'low_star');
        $this->assertSame('1', $lowStar['value']);
    }

    public function test_inaccessible_and_archived_locations_are_excluded_from_intelligence(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        // Another tenant's location is never accessible.
        [$otherTenant, , $otherLocations] = $this->liveTenantWithLocations(1);
        $this->review($otherLocations[0], rating: 1, createdAt: now()->subDay());

        // An archived location in the same tenant is excluded by the service.
        $archived = $this->location($tenant, 'Archived Location');
        $archived->update(['status' => LocationStatus::ARCHIVED]);
        $this->review($archived, rating: 1, createdAt: now()->subDay());

        $service = app(GreplioExecutiveDashboardService::class);
        $rows = $service->locations($tenant, $user, [$locations[0]->id, $archived->id], '30d');

        $this->assertCount(1, $rows);
        $this->assertSame($locations[0]->id, $rows[0]['location_id']);
        $this->assertNotContains($otherLocations[0]->id, collect($rows)->pluck('location_id')->all());
    }

    public function test_statuses_are_consistent_between_attention_block_and_table(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        // Highest-attention location: unanswered critical risk review.
        $review = $this->review($locations[0], rating: 1, createdAt: now()->subDay(), answered: false);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'critical',
        ]);

        $service = app(GreplioExecutiveDashboardService::class);
        $ids = collect($locations)->pluck('id')->all();
        $attention = $service->attention($tenant, $user, $ids, '30d');
        $rows = collect($service->locations($tenant, $user, $ids, '30d'));

        foreach ($attention['rows'] as $attentionRow) {
            $status = $rows->firstWhere('location_id', $attentionRow['location_id'])['status'];
            $this->assertNotSame('healthy', $status, 'A location surfaced as needing attention must not read Healthy in the table.');
        }

        $statuses = $rows->pluck('status', 'location_id');
        $this->assertSame('action_required', $statuses[$locations[0]->id] ?? null);
    }

    public function test_distribution_coverage_and_total_reconcile(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $this->ownerSnapshot($locations[0], reviewCount: 100, syncedAt: now()->subMinutes(5), distribution: [1 => 10, 2 => 5, 3 => 5, 4 => 20, 5 => 60]);
        // Location B has no owner distribution at all.
        BusinessProfileSnapshot::query()->where('location_id', $locations[1]->id)->delete();

        $distribution = app(GreplioExecutiveDashboardService::class)->distribution($tenant, collect($locations)->pluck('id')->all(), '30d');

        $this->assertSame(100, $distribution['total']);
        $this->assertSame(1, $distribution['coverage_locations']);
        $this->assertSame(2, $distribution['coverage_total']);
        $this->assertSame(100, collect($distribution['rows'])->sum('count'));
        $this->assertEqualsWithDelta(100.0, (float) collect($distribution['rows'])->sum('percent'), 0.1);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();
        $this->assertStringContainsString('Based on 1 of 2 locations with Google review distribution', $html);
    }

    public function test_location_detail_summary_no_longer_repeats_table_facts(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        preg_match('/<summary[^>]*>(.*?)<\/summary>/s', $html, $matches);
        $summary = trim((string) preg_replace('/\s+/', ' ', strip_tags($matches[1] ?? '')));

        $this->assertStringNotContainsString(' rating', $summary, 'The accordion summary must not repeat the rating line.');
        $this->assertStringNotContainsString(' reviews', $summary, 'The accordion summary must not repeat the review count line.');
        $this->assertStringContainsString('Show details', $summary);
    }

    public function test_top_contract_remains_frozen_and_charts_stay_compact(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertSame(4, substr_count($html, 'data-greplio-kpi='));
        $this->assertLessThanOrEqual(1, substr_count($html, 'data-greplio-primary-cta'));
        $this->assertStringContainsString('data-greplio-status-hero', $html);
        $this->assertStringContainsString('data-greplio-review-distribution', $html);
        $this->assertStringContainsString('data-greplio-all-locations', $html);
        $this->assertStringContainsString('Google rating trend', $html);
        $this->assertStringContainsString('Review activity', $html);
        $this->assertStringNotContainsString('data-greplio-all-locations-matrix-table', $html);

        $activity = new GreplioReviewActivityChart;
        $this->assertSame('190px', (fn (): ?string => $this->getMaxHeight())->call($activity));
        $getData = new \ReflectionMethod(GreplioReviewActivityChart::class, 'getData');
        $this->assertSame('Observed reviews', $getData->invoke(new GreplioReviewActivityChart)['datasets'][0]['label']);
    }

    public function test_dashboard_render_makes_no_ai_or_provider_calls_and_no_writes(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $counts = [
            'reviews' => DB::table('reviews')->count(),
            'locations' => DB::table('locations')->count(),
            'snapshots' => DB::table('business_profile_snapshots')->count(),
        ];

        $this->get(DashboardPage::getUrl(tenant: $tenant))->assertOk();

        Http::assertNothingSent();
        $this->assertSame($counts['reviews'], DB::table('reviews')->count());
        $this->assertSame($counts['locations'], DB::table('locations')->count());
        $this->assertSame($counts['snapshots'], DB::table('business_profile_snapshots')->count());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<int, Location>}
     */
    private function liveTenantWithLocations(int $count): array
    {
        $tenant = Tenant::factory()->create(['is_demo' => false]);
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(60)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(65)->toDateTimeString(),
        ]);
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = [];

        for ($i = 0; $i < $count; $i++) {
            $locations[] = $this->location($tenant, 'Reconcile Location '.Str::random(4).($i > 0 ? ' '.$i : ''));
        }

        return [$tenant, $user, $locations];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Testville',
            'state' => 'TX',
            'country' => 'US',
            'timezone' => 'UTC',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJ'.Str::random(20),
            'cid' => null,
            'last_verified_at' => now(),
        ]);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        $this->connectVerifiedGoogleDestination($location);
        $this->ownerSnapshot($location, reviewCount: 150, syncedAt: now()->subMinutes(20));

        return $location;
    }

    private function review(Location $location, int $rating, \DateTimeInterface $createdAt, bool $risky = false, bool $answered = true, ?string $externalId = null): Review
    {
        return Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'rating' => $rating,
            'is_risky' => $risky,
            'is_answered' => $answered,
            'has_owner_answer' => $answered,
            'external_review_id' => $externalId ?? 'ext-'.Str::random(12),
            'created_at' => $createdAt,
        ]);
    }

    /**
     * @param  array<int, int>|null  $distribution
     */
    private function ownerSnapshot(Location $location, int $reviewCount, \DateTimeInterface $syncedAt, ?array $distribution = null): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => $reviewCount,
            'rating_distribution' => $distribution ?? [1 => 2, 2 => 3, 3 => 10, 4 => 35, 5 => max(1, $reviewCount - 50)],
            'synced_at' => $syncedAt,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
