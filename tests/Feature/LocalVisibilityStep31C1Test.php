<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManager;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManagerEvidence;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySearchQuality;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 31C.1 — eligible-search truth and customer-value arbitration.
 *
 * The Dental duplicated-query fixture ("dental dental clinic iași") is the
 * regression case: it must never reach metrics, opportunities, AI evidence,
 * verification baselines or the rendered customer UI, and a supported business
 * action must never be masked by Greplio's own maintenance.
 */
class LocalVisibilityStep31C1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_an_invalid_search_is_excluded_from_strongest_and_weakest_metrics(): void
    {
        [$tenant] = $this->actor();
        [$location] = $this->dentalFixture($tenant);

        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);

        $this->assertSame(1, $metrics['eligible_searches']);
        $this->assertFalse($metrics['comparison_available']);
        $this->assertNull($metrics['strongest_search']);
        $this->assertNull($metrics['weakest_search']);
        $this->assertSame(['dental clinic iași'], array_column($metrics['search_set'], 'term'));
        /* Only the eligible search feeds the canonical dataset. */
        $this->assertSame(
            ['dental clinic iași'],
            array_column($metrics['searches'], 'term'),
        );
    }

    public function test_an_invalid_search_is_excluded_from_the_opportunity(): void
    {
        [$tenant] = $this->actor();
        [$location] = $this->dentalFixture($tenant);

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNull($row['biggest_opportunity']);
        $this->assertNull($row['strongest_search']);
        $this->assertNull($row['weakest_search']);
        $this->assertFalse($row['comparison_available']);
        $this->assertSame(
            'A broader search comparison is not available yet — Greplio keeps measuring this location.',
            $row['opportunity_unavailable'],
        );
        $this->assertStringNotContainsString('dental dental', (string) json_encode($row));
    }

    public function test_an_invalid_search_is_excluded_from_the_ai_evidence_packet(): void
    {
        [$tenant] = $this->actor();
        [$location] = $this->dentalFixture($tenant);

        $packet = app(LocalVisibilityActionManagerEvidence::class)->packet($location);
        $json = (string) json_encode($packet);

        $this->assertStringNotContainsString('dental dental', $json);
        $this->assertSame(['dental clinic iași'], $packet['search_quality']['valid']);
        $this->assertSame(1, $packet['search_quality']['rejected_count']);
        $this->assertTrue($packet['search_quality']['replacement_pending']);
        $this->assertArrayHasKey(LocalVisibilitySearchQuality::REASON_DUPLICATED_WORDS, $packet['search_quality']['rejected_reasons']);
        $this->assertFalse($packet['visibility']['comparison_available']);
        $this->assertTrue($packet['visibility']['single_valid_search_only']);
    }

    public function test_an_invalid_search_is_excluded_from_the_verification_baseline(): void
    {
        [$tenant] = $this->actor();
        [$location] = $this->dentalFixture($tenant);

        /*
         * The verification baseline is derived from the evidence packet: the
         * model must never see the retired phrase in the request it baseline
         * against.
         */
        $seen = null;

        $this->mock(GreplioAiRouter::class, function ($mock) use (&$seen): void {
            $mock->shouldReceive('run')
                ->once()
                ->andReturnUsing(function (string $task, array $input, array $options = []) use (&$seen) {
                    $seen = $input;

                    return new GreplioAiResult(
                        task: $task,
                        provider: 'deepseek',
                        model: 'deepseek-v4-pro',
                        protocol: 'responses',
                        content: '{}',
                        structured: [
                            'decision' => 'NO_ACTION_MONITOR',
                            'headline' => 'Nothing to change yet.',
                            'plain_language_problem' => 'Only one search is eligible.',
                            'evidence' => ['One eligible tracked search is measured.'],
                            'recommended_experiment' => [
                                'action_type' => 'NONE',
                                'title' => 'Nothing to change yet',
                                'why_now' => 'No comparison is available yet.',
                                'capability' => 'NO_ACTION',
                                'destination' => 'NO_ACTION',
                                'preparation_allowed' => false,
                                'existing_workflow_id' => null,
                            ],
                            'greplio_doing_now' => [],
                            'needs_customer' => false,
                            'verification_plan' => [
                                'recheck_after_cycles' => 1,
                                'what_will_be_compared' => 'the next measurement of the eligible search',
                                'baseline_summary' => 'the current eligible search position',
                            ],
                            'confidence_state' => 'EARLY_SIGNAL',
                        ],
                    );
                });
        });

        app(LocalVisibilityActionManager::class)->decide($location);

        $this->assertNotNull($seen);
        $request = (string) json_encode($seen);

        /* The prompt the baseline is derived from carries the eligible search only. */
        $this->assertStringNotContainsString('dental dental', $request);
        $this->assertStringContainsString('dental clinic ia', $request);
        $this->assertStringContainsString('rejected_count', $request);
    }

    public function test_a_business_action_outranks_system_maintenance(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');

        /* A real measured problem: one strong search, one weak search. */
        $strong = $this->term($location, 'rooftop bar new york', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $weak = $this->term($location, 'bar new york', LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $strong, $position);
        }

        foreach ([18, 22, 20] as $position) {
            $this->snapshot($location, $weak, $position);
        }

        /* A verified, still-present discoverability issue. */
        $issue = GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'missing_phone',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'Add a phone number',
            'why_it_matters' => 'Customers cannot call the business.',
            'how_to_fix_summary' => 'Add the number.',
            'action_capability' => 'OPEN_GOOGLE',
            'action_type' => 'fix_in_google',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'fact_basis' => 'verified_profile.phone',
            'verification' => ['trust' => 'high', 'exists' => true, 'result' => 'still_present', 'source' => 'verified_profile.phone'],
            'first_detected_at' => now()->subDays(2),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->storeActionManagerDecision($location, [
            'decision' => GreplioLocalVisibilityDecision::FIX_PROFILE,
            'headline' => 'Add the missing phone number',
            'plain_language_problem' => 'The verified profile has no phone number.',
            'evidence' => ['One measured search is weaker than the strongest one.'],
            'recommended_experiment' => [
                'action_type' => 'PROFILE_HEALTH',
                'title' => 'Add the missing phone number',
                'why_now' => 'The verified profile is missing a phone number.',
                'capability' => GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
                'destination' => 'PROFILE_HEALTH_ISSUE_ID',
                'preparation_allowed' => false,
                'existing_workflow_id' => (string) $issue->id,
            ],
            'greplio_doing_now' => [],
            'needs_customer' => true,
            'verification_plan' => ['recheck_after_cycles' => 2, 'what_will_be_compared' => 'the eligible searches', 'baseline_summary' => 'today'],
            'confidence_state' => 'EARLY_SIGNAL',
        ]);

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(GreplioLocalVisibilityDecision::FIX_PROFILE, $row['business_decision']);
        /* The customer reads the verified issue's own concept. */
        $this->assertSame('Add a phone number', $row['primary_customer_message']);
        $this->assertSame('Add a phone number', $row['next_step']['title']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $row['customer_status']);
        $this->assertSame(GreplioLocalVisibilityActionKind::CUSTOMER_BUSINESS_ACTION, $row['next_step']['kind']);
        $this->assertNull($row['next_step']['system_action']);
        $this->assertNotNull($row['next_step']['url']);

        /* The maintenance work is still reported — as secondary context only. */
        $actions = array_column($row['system_work'], 'action');
        $this->assertContains(GreplioLocalVisibilitySystemAction::REFRESH_ANALYSIS, $actions);
        $this->assertContains(GreplioLocalVisibilitySystemAction::ADD_MISSING_AREA_MEASUREMENT, $actions);
        $this->assertNotSame('', (string) $row['secondary_greplio_status']);
        $this->assertStringNotContainsString('Greplio is', (string) $row['primary_customer_message']);
    }

    public function test_a_content_action_never_outranks_system_maintenance_or_becomes_the_customer_step(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $term = $this->term($location, 'bar new york', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);

        foreach ([2, 3, 2] as $position) {
            $this->snapshot($location, $term, $position);
        }

        $this->storeActionManagerDecision($location, [
            'decision' => GreplioLocalVisibilityDecision::PREPARE_CONTENT,
            'headline' => 'Prepare a grounded post about rooftop drinks',
            'plain_language_problem' => 'Broader discovery for bar searches is weaker.',
            'recommended_experiment' => [
                'action_type' => 'CONTENT_IDEA',
                'title' => 'Prepare a post about rooftop drinks',
                'why_now' => 'A grounded content gap exists for this topic.',
                'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
                'destination' => 'CONTENT_IDEA_TOPIC',
                'preparation_allowed' => true,
                'existing_workflow_id' => 'rooftop',
            ],
        ]);

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        /*
         * Step 31C.2 — content / Google Post work needs a playbook-defensible
         * connection to the measured weakness. The gate has none, so the
         * proposal is suppressed and the maintenance stays secondary.
         */
        $this->assertNull($row['business_action']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $row['customer_status']);
        $this->assertSame('Nothing to change yet', $row['primary_customer_message']);
        $this->assertContains(
            GreplioLocalVisibilitySystemAction::ADD_MISSING_AREA_MEASUREMENT,
            array_column($row['system_work'], 'action'),
        );
        $this->assertStringNotContainsString('Prepare a post', (string) $row['primary_customer_message']);
    }

    public function test_no_supported_action_gives_the_customer_a_nothing_to_do_state(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași');
        $term = $this->term($location, 'bar iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $term, $position);
            $this->snapshot($location, $term, $position, market: true);
        }

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(GreplioLocalVisibilityDecision::NO_ACTION_MONITOR, $row['business_decision']);
        $this->assertNull($row['business_action']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $row['customer_status']);
        $this->assertSame('Nothing to change yet', $row['primary_customer_message']);
        $this->assertSame(GreplioLocalVisibilityActionKind::MONITORING, $row['next_step']['kind']);
        $this->assertNull($row['next_step']['url']);
    }

    public function test_the_stored_analysis_is_invalidated_by_an_eligible_search_set_change(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'dental clinic', 'Strada Palas 7, 700032 Iași');

        $primary = $this->term($location, 'dental clinic iași', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $second = $this->term($location, 'dental cabinet iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);

        foreach ([2, 3, 2] as $position) {
            $this->snapshot($location, $primary, $position);
            $this->snapshot($location, $second, $position + 1);
        }

        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);

        LocalVisibilityIntelligence::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'context_fingerprint' => $engine->fingerprint($metrics),
            'status' => LocalVisibilityIntelligenceEngine::STATUS_OK,
            'payload' => ['headline' => 'Current analysis.'],
            'raw' => [],
            'generated_at' => now(),
        ]);

        $this->assertSame(LocalVisibilityIntelligenceEngine::STATE_CURRENT, $engine->storedState($location, $metrics));

        /* Retiring an eligible search changes the canonical eligible set. */
        LocationVisibilityTerm::query()
            ->where('location_id', $location->id)
            ->where('term', 'dental cabinet iași')
            ->update(['is_active' => false]);

        $moved = app(LocalVisibilityMetricsService::class)->forLocation($location);
        $this->assertNotSame($metrics['eligibility_signature'], $moved['eligibility_signature']);
        $this->assertNotSame($engine->fingerprint($metrics), $engine->fingerprint($moved));
        $this->assertSame(LocalVisibilityIntelligenceEngine::STATE_STALE, $engine->storedState($location, $moved));

        /* A malformed search never enters the eligible set in the first place. */
        $this->term($location, 'dental dental clinic iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);
        $this->assertSame($moved['eligibility_signature'], app(LocalVisibilityMetricsService::class)->forLocation($location)['eligibility_signature']);
    }

    public function test_the_rendered_customer_ui_never_shows_the_malformed_query(): void
    {
        [$tenant, $user] = $this->actor();
        [$location] = $this->dentalFixture($tenant);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $page = Livewire::test(LocalVisibility::class);
        $page->assertOk();
        $pageHtml = $page->html();
        $this->assertStringNotContainsString('dental dental', $pageHtml);

        $drawer = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $location->id]);

        $modal = $drawer->getMountedActionModalHtml();

        $this->assertStringNotContainsString('dental dental', $modal);
        $this->assertStringContainsString('Nothing to do right now', $modal);
        $this->assertStringContainsString('A broader search comparison is not available yet', $modal);
        $drawer->assertMountedActionModalSee('Greplio replaced an invalid search and will measure the new one next week.');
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

    /**
     * The exact Step 31C Dental acceptance fixture: one valid search and the
     * duplicated malformed query, both measured.
     *
     * @return array{0: Location, 1: LocationVisibilityTerm, 2: LocationVisibilityTerm}
     */
    private function dentalFixture(Tenant $tenant): array
    {
        $location = $this->location($tenant, 'Dental Clinic Demo Postify', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'dental clinic', 'Strada Palas 7, 700032 Iași');

        $good = $this->term($location, 'dental clinic iași', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $bad = $this->term($location, 'dental dental clinic iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);

        foreach ([2, 3, 2, 2, 3] as $position) {
            $this->snapshot($location, $good, $position);
        }

        foreach ([1, 1, 1, 1, 1] as $position) {
            $this->snapshot($location, $bad, $position);
        }

        return [$location, $good, $bad];
    }

    /**
     * A stored shadow Action Manager decision whose fingerprint matches the
     * current context, so the (cached, AI-free) read path can use it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function storeActionManagerDecision(Location $location, array $payload): LocalVisibilityActionDecision
    {
        $manager = app(LocalVisibilityActionManager::class);
        $fingerprint = $manager->fingerprint(app(LocalVisibilityActionManagerEvidence::class)->packet($location));

        return LocalVisibilityActionDecision::query()->updateOrCreate(
            ['tenant_id' => $location->tenant_id, 'location_id' => $location->id],
            [
                'prompt_version' => LocalVisibilityActionManager::PROMPT_VERSION,
                'playbook_version' => 'test',
                'context_fingerprint' => $fingerprint,
                'status' => LocalVisibilityActionDecision::STATUS_OK,
                'decision' => (string) $payload['decision'],
                'capability' => (string) $payload['recommended_experiment']['capability'],
                'payload' => $payload,
                'generated_at' => now(),
            ],
        );
    }

    private function location(Tenant $tenant, string $name, string $city, float $latitude, float $longitude): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => $city,
            'state' => 'IS',
            'country' => 'RO',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
    }

    private function profile(Location $location, string $category, string $address): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => (string) $location->name,
            'primary_category' => $category,
            'address' => $address,
            'rating' => 4.6,
            'review_count' => 120,
            'is_claimed' => true,
            'synced_at' => now(),
        ]);
    }

    private function term(Location $location, string $term, string $sourceType): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'is_active' => true,
            'metadata' => ['provenance' => 'test fixture'],
        ]);
    }

    private function snapshot(Location $location, LocationVisibilityTerm $term, int $position, bool $market = false): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'search_origin_latitude' => $market ? null : (float) $location->latitude,
            'search_origin_longitude' => $market ? null : (float) $location->longitude,
            'search_origin_label' => $market ? 'market_reference:location_name:Market' : 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => $position,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }
}
