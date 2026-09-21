<?php

namespace Tests\Feature;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Models\BusinessProfileSnapshot;
use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 31B — the all-location Local Visibility experience.
 *
 * Deterministic states only; no provider call and no AI call on render.
 */
class LocalVisibilityStep31BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.local_visibility.vnext_enabled', true);
    }

    public function test_every_active_location_appears_even_without_measurements(): void
    {
        [$tenant, $user] = $this->actor();
        $measured = $this->location($tenant, 'RoofTop at Exchange Place');
        $term = $this->term($measured);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($measured, $term, ['target_found' => true, 'target_position' => $position]);
            $this->snapshot($measured, $term, ['target_found' => true, 'target_position' => $position, 'market_reference' => true]);
        }

        $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->location($tenant, 'La Umbreluțe');

        $portfolio = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user);

        $this->assertCount(3, $portfolio['rows']);
        $names = array_column($portfolio['rows'], 'location');
        $this->assertContains('Dental Clinic Demo Postify', $names);
        $this->assertContains('La Umbreluțe', $names);
        $this->assertSame(3, $portfolio['summary']['locations_total']);
        $this->assertSame(1, $portfolio['summary']['with_enough_data']);
        $this->assertSame(2, $portfolio['summary']['gathering_data']);
    }

    public function test_near_and_area_views_are_reported_separately(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Split Location');
        $term = $this->term($location);

        /* Strong near the business, weak across the area. */
        foreach ([1, 1, 2] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        foreach ([1, 2, 3, 4] as $index) {
            $this->snapshot($location, $term, ['target_found' => false, 'target_position' => null, 'market_reference' => true]);
        }

        $row = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows'][0];

        $this->assertSame(LocalVisibilityPortfolioService::STATE_STRONG, $row['near_state']);
        $this->assertSame(LocalVisibilityPortfolioService::STATE_WEAK, $row['area_state']);
        $this->assertSame('Strong', $row['near_label']);
        $this->assertSame('Needs attention', $row['area_label']);
    }

    public function test_thin_data_is_honest_and_gets_no_invented_opportunity(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Thin Location');
        $term = $this->term($location);
        $this->snapshot($location, $term, ['target_found' => true, 'target_position' => 4]);

        $row = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows'][0];

        $this->assertTrue($row['near_state'] === LocalVisibilityPortfolioService::STATE_NOT_ENOUGH_DATA);
        $this->assertSame(LocalVisibilityPortfolioService::STATE_NOT_MEASURED, $row['area_state']);
        $this->assertSame('Not enough data yet', $row['near_label']);
        $this->assertSame('Not measured yet', $row['area_label']);
        $this->assertNull($row['biggest_opportunity']);
        $this->assertSame([], $row['what_i_found']);
        $this->assertSame('Not enough history', $row['trend_label']);
        /*
         * Step 31C.1 — gathering more data is Greplio's job, so the customer's
         * next step is plain monitoring copy and the maintenance is secondary.
         */
        $this->assertSame(GreplioLocalVisibilityActionKind::MONITORING, $row['next_step']['kind']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::GATHERING_DATA, $row['customer_status']);
        $this->assertSame('Nothing to do right now', $row['next_step']['title']);
        $this->assertNull($row['next_step']['system_action']);
        $this->assertContains(
            GreplioLocalVisibilitySystemAction::WAIT_FOR_MORE_DATA,
            array_column($row['system_work'], 'action'),
        );
        $this->assertNull($row['next_step']['url']);
        $this->assertNull($row['next_step']['customer_action']);
    }

    public function test_a_measurement_failure_is_not_reported_as_not_found(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Failing Location');
        $term = $this->term($location);

        LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'provider' => 'dataforseo',
            'target_found' => false,
            'target_position' => null,
            'result_count' => 0,
            'status' => 'provider_error',
            'error_class' => 'provider_error',
        ]);

        $row = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows'][0];

        $this->assertSame(1, $row['measurement_failures']);
        $this->assertSame('Could not measure — Greplio will retry', $row['measurement_failure_notice']);
        $this->assertSame(0, $row['observations']);
    }

    public function test_competitors_are_limited_to_the_recent_window_and_bounded_to_three(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Competitor Location');
        $term = $this->term($location);

        /* Recent competitor appearances. */
        foreach (range(1, 3) as $index) {
            $snapshot = $this->snapshot($location, $term, ['target_found' => true, 'target_position' => 5]);
            $this->observedResult($snapshot, 1, 'Recent Rival');
        }

        /* An old competitor must not dominate the default list. */
        $old = $this->snapshot($location, $term, [
            'target_found' => true,
            'target_position' => 6,
            'searched_at' => now()->subDays(LocalVisibilityPortfolioService::COMPETITOR_RECURRENCE_WINDOW_DAYS + 10),
        ]);

        foreach (range(1, 20) as $position) {
            $this->observedResult($old, $position, 'Ancient Rival');
        }

        foreach (['Second Recent', 'Third Recent', 'Fourth Recent'] as $position => $name) {
            $this->observedResult($this->snapshot($location, $term, ['target_found' => true, 'target_position' => 7]), $position + 2, $name);
        }

        $row = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user)['rows'][0];
        $names = array_column($row['competitors'], 'name');

        $this->assertLessThanOrEqual(3, count($row['competitors']));
        $this->assertContains('Recent Rival', $names);
        $this->assertNotContains('Ancient Rival', $names);
    }

    public function test_the_page_renders_all_locations_without_provider_or_ai_calls(): void
    {
        [$tenant, $user] = $this->actor();
        $measured = $this->location($tenant, 'RoofTop at Exchange Place');
        $thin = $this->location($tenant, 'Dental Clinic Demo Postify');
        $term = $this->term($measured);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($measured, $term, ['target_found' => true, 'target_position' => $position]);
        }

        $this->snapshot($thin, $this->term($thin), ['target_found' => true, 'target_position' => 3]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(LocalVisibility::class)
            ->assertOk()
            ->assertSee('RoofTop at Exchange Place')
            ->assertSee('Dental Clinic Demo Postify')
            ->assertSee('Near your business')
            ->assertSee('Across your area')
            ->assertSee('Biggest opportunity')
            ->assertSee('Next step')
            ->assertSee('Last checked')
            /* Raw technical vocabulary never reaches the customer. */
            ->assertDontSee('near_premises')
            ->assertDontSee('market_reference')
            ->assertDontSee('generic_market')
            ->assertDontSee('distinctive_name_overlap')
            ->assertDontSee('40.7157');

        /*
         * Step 31B.2 — the detail uses the same right slide-over pattern as
         * Google Profile Health: the 4xl slide-over action is mounted from the
         * row and receives the location id as its argument.
         */
        $action = LocalVisibility::reviewLocationAction();
        $this->assertSame('reviewLocation', $action->getName());
        $this->assertSame('4xl', $action->getModalWidth());

        $row = LocalVisibility::rowFromArguments(['locationId' => $measured->id]);
        $this->assertNotNull($row);
        $this->assertSame('RoofTop at Exchange Place', $row['location']);
        /* Everything the drawer renders comes from this one row contract. */
        foreach (['near_label', 'area_label', 'trend_label', 'searches', 'competitors', 'next_step', 'last_checked_label', 'opportunity_unavailable'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }

        /* Every portfolio row offers the detail affordance. */
        $html = Livewire::test(LocalVisibility::class)->html();
        /* Each row exposes the detail affordance in the table and the mobile card. */
        $this->assertGreaterThanOrEqual(4, substr_count($html, "mountAction('reviewLocation'"));

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Http::assertNothingSent();
    }

    /**
     * Step 31B.3 — the drawer is customer copy only.
     *
     * Filament falls back to the schema key when a label is empty ("lv_found"
     * → "Lv found"), so hiding the label is what removes the internal wording.
     */
    public function test_the_drawer_never_renders_an_internal_field_label(): void
    {
        [$tenant, $user] = $this->actor();

        /* Enough data: facts, meaning, searches and a recurring competitor exist. */
        $measured = $this->location($tenant, 'RoofTop at Exchange Place');
        $term = $this->term($measured);

        foreach ([1, 2, 1] as $position) {
            $this->observedResult($this->snapshot($measured, $term, ['target_found' => true, 'target_position' => $position]), 3, 'Recent Rival');
            $this->snapshot($measured, $term, ['target_found' => true, 'target_position' => $position, 'market_reference' => true]);
        }

        $this->storedAnalysis($measured, [
            'headline' => 'Rooftop searches are strong near your business.',
            'what_i_found' => ['You appeared near your business in every sampled search this week.'],
            'what_it_means' => 'People close to you find you easily; the wider area still lags.',
            'biggest_opportunity' => 'Improve the wider-area result for rooftop searches.',
        ]);

        /* Insufficient data: the honest gathering-data copy. */
        $thin = $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->snapshot($thin, $this->term($thin), ['target_found' => true, 'target_position' => 4]);

        /* No tracked search: both empty states ("no tracked searches" / "no
         * recurring competitor") render in the same drawer. */
        $untracked = $this->location($tenant, 'La Umbreluțe');

        /* Location information needs review: measurements are paused. */
        $conflicted = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Conflicted Location',
            'city' => 'Miami',
            'state' => 'IS',
            'country' => 'RO',
            'latitude' => 47.1814853,
            'longitude' => 27.5722627,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $conflicted->id,
            'business_name' => 'Conflicted Location',
            'address' => 'Strada Sărărie 212, 700452 Iași',
            'primary_category' => 'restaurant',
            'synced_at' => now(),
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        /* The exact wording the schema keys used to leak into the drawer. */
        $internalLabels = [
            'Lv ',
            'lv_',
            'Lv found',
            'Lv meaning',
            'Lv opportunity',
            'Lv step title',
            'Lv step why',
            'Lv step note',
            'Lv searches',
            'Lv competitors',
            'Lv near',
            'Lv area',
            'Lv trend',
            'Lv details',
            'Lv truth',
        ];

        Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $measured->id])
            /* Useful customer labels and the measured evidence stay. */
            ->assertMountedActionModalSee([
                'Near your business',
                'Across your area',
                'Trend',
                'What Greplio found',
                'You appeared near your business in every sampled search this week.',
                'People close to you find you easily; the wider area still lags.',
                'Biggest opportunity',
                'Improve the wider-area result for rooftop searches.',
                'What to do next',
                'Searches to watch',
                'Competitors to watch',
                'Recent Rival',
            ])
            /* No schema key, DTO field or internal action name reaches the customer. */
            ->assertMountedActionModalDontSee($internalLabels);

        Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $thin->id])
            ->assertMountedActionModalSee([
                'Near your business',
                'Not enough data yet',
                'We need a few more measurements before identifying a reliable visibility opportunity.',
            ])
            ->assertMountedActionModalDontSee($internalLabels);

        Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $conflicted->id])
            ->assertMountedActionModalSee([
                'Location needs review',
                'Location information needs review',
                'Greplio pauses measurements here until the market is confirmed.',
            ])
            ->assertMountedActionModalDontSee($internalLabels);

        Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $untracked->id])
            ->assertMountedActionModalSee([
                'Greplio has no tracked searches for this location yet.',
                'No recurring competitor in the recent sample.',
            ])
            ->assertMountedActionModalDontSee($internalLabels);
    }

    public function test_the_rollback_switch_restores_the_previous_report(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rollback Location');
        $this->snapshot($location, $this->term($location), ['target_found' => true, 'target_position' => 2]);

        config()->set('services.greplio.local_visibility.vnext_enabled', false);
        $this->assertFalse(LocalVisibility::vnextEnabled());

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(LocalVisibility::class)->assertOk()->assertSee('Local Visibility');

        config()->set('services.greplio.local_visibility.vnext_enabled', true);
        $this->assertTrue(LocalVisibility::vnextEnabled());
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

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            /* The pinned coordinates are Jersey City: keep the market coherent. */
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);
    }

    private function term(Location $location, string $term = 'rooftop bar jersey city'): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => 'business_profile_category',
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
            'search_origin_label' => $market ? 'market_reference:location_name:Jersey City' : 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => 1,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    private function observedResult(LocationVisibilitySnapshot $snapshot, int $position, string $name): LocationVisibilityResult
    {
        return LocationVisibilityResult::query()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'rating_value' => 4.4,
            'votes_count' => 500,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storedAnalysis(Location $location, array $payload): LocalVisibilityIntelligence
    {
        /* Step 31C — only an analysis whose context still matches is rendered. */
        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);

        return LocalVisibilityIntelligence::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'context_fingerprint' => app(LocalVisibilityIntelligenceEngine::class)->fingerprint($metrics),
            'status' => LocalVisibilityIntelligenceEngine::STATUS_OK,
            'payload' => $payload,
            'raw' => $payload,
            'generated_at' => now(),
        ]);
    }
}
