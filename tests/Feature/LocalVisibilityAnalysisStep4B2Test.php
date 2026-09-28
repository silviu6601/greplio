<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 4B.2 — Bounded AI Visibility Explanation + Recommendation.
 *
 * The deterministic manager owns the decision; the AI explains a bounded
 * evidence packet through ONE manager_reasoning call, output is validated
 * deterministically, accepted analyses are persisted and fingerprinted, page
 * render never calls AI, and every failure falls back to the deterministic
 * Step 4B.1 language. DeepSeek is mocked; zero paid calls.
 */
class LocalVisibilityAnalysisStep4B2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks.manager_reasoning.max_output_tokens', 1600);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_deterministic_decision_required_before_ai(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_BLOCKED, $result['status']);
        $this->assertSame('insufficient_data', $result['reason']);
        $this->assertSame(0, $result['ai_calls']);
        Http::assertNothingSent();
    }

    public function test_decision_service_still_owns_priority_competitors_and_recommendation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);
        $evidence = $this->analysis()->evidencePacket($location, $decision);

        $this->assertSame('bars jersey city', $decision['priority_query']);
        $this->assertSame($decision['priority_query'], $evidence['priority_query']);
        $this->assertSame($decision['relevant_competitors'], $evidence['relevant_competitors']);
        $this->assertSame($decision['recommendation_type'], $evidence['recommendation_type']);
        $this->assertSame($decision['near_position'], $evidence['near_position']);
        $this->assertSame($decision['market_position'], $evidence['market_position']);
    }

    public function test_manager_reasoning_task_used_through_deepseek_responses(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_PREPARED, $result['status']);
        $this->assertSame(1, $result['ai_calls']);
        Http::assertSent(function ($request): bool {
            return str_contains((string) $request->url(), 'https://deepseek.test/responses')
                && isset($request['model'])
                && $request['model'] === 'deepseek-v4-flash'
                && isset($request['input']);
        });
    }

    public function test_no_silent_openai_fallback(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.api_key', null);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertSame('provider_not_configured', $result['failure_code']);
        Http::assertNothingSent();
    }

    public function test_bounded_evidence_packet_no_raw_provider_data(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $evidence = $this->analysis()->evidencePacket($location, $this->decision($location));

        $this->assertArrayNotHasKey('tasks', $evidence);
        $this->assertArrayNotHasKey('check_url', $evidence);
        $this->assertArrayNotHasKey('raw_payload', $evidence);
        $this->assertArrayHasKey('priority_query', $evidence);
        $this->assertArrayHasKey('relevant_competitors', $evidence);
        $this->assertArrayHasKey('cross_manager_facts', $evidence);
        $this->assertSame('bars jersey city', $evidence['priority_query']);
    }

    public function test_unrelated_tenant_data_excluded(): void
    {
        $tenantA = $this->createTenant();
        $locationA = $this->rooftopFixture($tenantA);
        $tenantB = $this->createTenant();
        $this->rooftopFixture($tenantB);

        $evidence = $this->analysis()->evidencePacket($locationA, $this->decision($locationA));

        $this->assertSame((int) $locationA->id, $evidence['location_id']);
        $this->assertSame('Rooftop At Exchange Place', $evidence['location_name']);
        $json = json_encode($evidence);
        $this->assertStringNotContainsString('Tom Toe', $json);
    }

    public function test_structured_output_normalized_and_persisted(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_PREPARED, $result['status']);
        $row = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('status', 'accepted')
            ->latest('generated_at')
            ->firstOrFail();
        $this->assertSame('accepted', $row->status);
        $this->assertSame('deepseek', $row->provider);
        $this->assertSame('deepseek-v4-flash', $row->model);
        $this->assertNotNull($row->summary);
        $this->assertSame($result['analysis']['decision_fingerprint'], $row->decision_fingerprint);
    }

    public function test_malformed_output_rejected_and_falls_back(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse('not json at all'))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        /*
         * The shared AI router rejects a non-JSON structured response as an
         * unusable (empty) provider response before the analysis validator runs,
         * so the failure is categorised as a provider failure while the
         * deterministic manager stays intact and nothing is accepted.
         */
        $this->assertSame('provider_empty_response', $result['failure_code']);
        $this->assertTrue($result['deterministic_manager_intact']);
        $this->assertSame(0, LocalVisibilityManagerAnalysis::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('status', 'accepted')->count());
        $this->assertSame(1, LocalVisibilityManagerAnalysis::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('status', 'failed')->count());
    }

    public function test_causal_claim_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['summary'] = 'You rank #31 because competitors have more reviews.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertStringStartsWith('validation_', $result['failure_code']);
    }

    public function test_ranking_guarantee_rejected_but_disclaimer_allowed(): void
    {
        $output = $this->acceptingOutput();
        $output['recommendation'] = 'Posting weekly will move you to #1.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $this->analysis()->prepare($tenant, $location)['status']);
    }

    public function test_disclaimer_phrase_allowed(): void
    {
        $ok = $this->acceptingOutput();
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($ok))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $second = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_PREPARED, $second['status']);
    }

    public function test_keyword_stuffing_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['recommendation'] = "Put 'bars jersey city' everywhere on your profile.";
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);
        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
    }

    public function test_unsupported_category_change_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['recommendation'] = 'Change your Google category to bar to fix this.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
    }

    public function test_review_advice_respects_actual_review_advantage(): void
    {
        $output = $this->acceptingOutput();
        $output['recommendation'] = 'Get more reviews, because competitors have more reviews.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertStringContainsString('validation_', $result['failure_code']);
    }

    public function test_invented_position_and_metric_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['summary'] = 'You are #25 at the market reference with 9,999 reviews.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertStringContainsString('validation_', $result['failure_code']);
    }

    public function test_invented_priority_query_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['summary'] = 'Your priority is "wine tastings jersey city": #1 near vs #31 market.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
    }

    public function test_rating_difference_not_exaggerated(): void
    {
        $output = $this->acceptingOutput();
        $output['why_it_matters'] = 'Your rating is much worse, which is why you rank lower.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
    }

    public function test_ai_does_not_execute_future_action(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $postsBefore = LocationSeoSuggestion::query()->count();

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_PREPARED, $result['status']);
        $this->assertSame($postsBefore, LocationSeoSuggestion::query()->count());
    }

    public function test_existing_content_manager_work_reflected_and_not_duplicated(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $this->managerPreparedPost($location);

        $evidence = $this->analysis()->evidencePacket($location, $this->decision($location));
        $this->assertTrue($evidence['cross_manager_facts']['content_manager_prepared_post']);

        $output = $this->acceptingOutput();
        $output['greplio_next_step'] = 'Greplio should prepare another post for this location.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertStringContainsString('duplicate_content_recommendation', $result['failure_code']);
    }

    public function test_fingerprint_stable_and_unchanged_evidence_reuses_analysis(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $first = $this->analysis()->prepare($tenant, $location);
        $second = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_PREPARED, $first['status']);
        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame(0, $second['new_analyses']);
        $this->assertSame(1, LocalVisibilityManagerAnalysis::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('status', 'accepted')->count());
    }

    public function test_changed_evidence_produces_new_fingerprint(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $before = $this->fingerprintOf($location);

        // Market position changes from #31 to #10.
        $term = LocationVisibilityTerm::query()->where('location_id', $location->id)->where('term', 'bars jersey city')->firstOrFail();
        $snapshot = LocationVisibilitySnapshot::query()
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', 'market_reference')
            ->latest('searched_at')
            ->firstOrFail();
        $snapshot->forceFill(['target_found' => true, 'target_position' => 10])->save();

        $after = $this->fingerprintOf($location);
        $this->assertNotSame($before, $after);
    }

    public function test_changed_cross_manager_state_new_fingerprint(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $before = $this->fingerprintOf($location);

        $this->managerPreparedPost($location);
        $after = $this->fingerprintOf($location);

        $this->assertNotSame($before, $after);
    }

    public function test_stale_race_prevents_persistence(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $term = LocationVisibilityTerm::query()->where('location_id', $location->id)->where('term', 'bars jersey city')->firstOrFail();

        Http::fake([
            'https://deepseek.test/responses' => function () use ($term) {
                // Evidence changes DURING the AI call.
                $snapshot = LocationVisibilitySnapshot::query()
                    ->where('tracked_term_id', $term->id)
                    ->where('metadata->origin_role', 'market_reference')
                    ->latest('searched_at')
                    ->firstOrFail();
                $snapshot->forceFill(['target_found' => true, 'target_position' => 10])->save();

                return Http::response($this->aiResponse($this->acceptingOutput()));
            },
        ]);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_STALE, $result['status']);
        $this->assertSame(0, LocalVisibilityManagerAnalysis::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('status', 'accepted')->count());
    }

    public function test_provider_failure_falls_back_to_deterministic_manager(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response('', 500)]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);

        $result = $this->analysis()->prepare($tenant, $location);

        $this->assertSame(LocalVisibilityManagerAnalysisService::STATUS_FAILED, $result['status']);
        $this->assertStringStartsWith('provider_', $result['failure_code']);
        $this->assertTrue($result['deterministic_manager_intact']);
        $this->assertSame('bars jersey city', $this->decision($location)['priority_query']);
    }

    public function test_page_uses_persisted_accepted_analysis_with_zero_calls(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $user = $this->adminFor($tenant);
        $this->analysis()->prepare($tenant, $location);
        Http::assertSentCount(1);

        $this->actingAsDashboardUser($user, $tenant);
        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        // The accepted analysis is persisted and the page render adds no further
        // AI call; the internal "Local Visibility Manager" wording is never
        // rendered on the customer page.
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringNotContainsString('Local Visibility Manager', $html);
        Http::assertSentCount(1);
    }

    public function test_page_render_makes_no_db_writes(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $user = $this->adminFor($tenant);
        $this->analysis()->prepare($tenant, $location);
        $this->actingAsDashboardUser($user, $tenant);
        $before = LocalVisibilityManagerAnalysis::query()->count();

        $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();

        $this->assertSame($before, LocalVisibilityManagerAnalysis::query()->count());
    }

    public function test_dashboard_remains_concise_deterministic_signal(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $user = $this->adminFor($tenant);
        $this->analysis()->prepare($tenant, $location);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertTrue($brief['metrics']['visibility_signal_present']);
        $this->assertSame('local_visibility', $brief['next_opportunity']['link']);
        $this->assertStringNotContainsString('does not guarantee', $brief['next_opportunity']['text']);
    }

    public function test_command_requires_tenant_and_dry_run_does_not_call_ai(): void
    {
        Http::fake();
        $this->artisan('greplio:local-visibility:prepare-manager-analysis')
            ->assertExitCode(1);
        Http::assertNothingSent();

        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $this->artisan('greplio:local-visibility:prepare-manager-analysis', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $location->id,
            '--dry-run' => true,
        ])->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_tenant_isolation_of_analysis(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenantA = $this->createTenant();
        $locationA = $this->rooftopFixture($tenantA);
        $this->analysis()->prepare($tenantA, $locationA);

        $tenantB = $this->createTenant();
        $locationB = $this->rooftopFixture($tenantB);

        $this->assertNull($this->analysis()->latestAccepted((int) $tenantB->id, (int) $locationB->id));
        $this->assertNotNull($this->analysis()->latestAccepted((int) $tenantA->id, (int) $locationA->id));
    }

    private function analysis(): LocalVisibilityManagerAnalysisService
    {
        return app(LocalVisibilityManagerAnalysisService::class);
    }

    private function decision(Location $location): array
    {
        return app(LocalVisibilityManagerDecisionService::class)->decisionFor($location);
    }

    private function fingerprintOf(Location $location): string
    {
        return $this->analysis()->fingerprint($this->analysis()->evidencePacket($location, $this->decision($location)));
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

    /**
     * RoofTop-like dual-origin fixture: bars (near #1, market #31, trend
     * DOWN from #29) + rooftop terms strong at both origins + competitors.
     */
    private function rooftopFixture(Tenant $tenant): Location
    {
        $location = $this->visibilityLocation($tenant);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => $this->placeId(),
            'last_verified_at' => now(),
        ]);
        $this->profile($location);
        $this->dualSnapshots($this->term($location, 'bars jersey city'), near: 1, market: 31, previousMarket: 29, competitors: true);
        $this->dualSnapshots($this->term($location, 'rooftop bar jersey city'), near: 1, market: 1);
        $this->dualSnapshots($this->term($location, 'rooftop lounge jersey city'), near: 1, market: 1);

        return $location;
    }

    private function profile(Location $location): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 3627,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'website' => 'https://rooftopxp.com',
            'phone' => '+1551-256-7850',
            'work_hours' => ['timetable' => []],
            'description' => 'Rooftop lounge.',
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ]);
    }

    private function dualSnapshots(
        LocationVisibilityTerm $term,
        int $near,
        int $market,
        ?int $previousMarket = null,
        bool $competitors = false,
    ): void {
        if ($previousMarket !== null) {
            $previous = $this->snapshot($term, 'market_reference', found: true, position: $previousMarket, hoursAgo: 25);
            $this->createResult($previous, $previousMarket, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        }
        $nearSnapshot = $this->snapshot($term, 'near_premises', found: true, position: $near, hoursAgo: 2);
        $marketSnapshot = $this->snapshot($term, 'market_reference', found: true, position: $market, hoursAgo: 1);
        $this->createResult($nearSnapshot, $near, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        $this->createResult($marketSnapshot, $market, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);

        if ($competitors) {
            $this->createResult($marketSnapshot, 1, 'The Junto: Attic Bar', 'place-junto', rating: 4.4, votes: 242);
            $this->createResult($marketSnapshot, 2, 'Pint', 'place-pint', rating: 4.4, votes: 466);
            $this->createResult($marketSnapshot, 3, 'No 75 Cocktail Bar', 'place-no75', rating: 4.2, votes: 44);
            $this->createResult($nearSnapshot, 2, 'The Junto: Attic Bar', 'place-junto', rating: 4.4, votes: 242);
        }
    }

    private function snapshot(
        LocationVisibilityTerm $term,
        string $originRole,
        bool $found,
        ?int $position,
        int $hoursAgo,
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
            'metadata' => [
                'origin_role' => $originRole,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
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

    private function managerPreparedPost(Location $location): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'title' => 'Prepared manager post',
            'suggestion_type' => 'google_post',
            'publish_status' => 'ready',
            'metadata' => [
                'manager' => ['prepared_by' => 'greplio_content_manager'],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function acceptingOutput(): array
    {
        return [
            'summary' => "Your rooftop-specific searches are strong, but your broader 'bars jersey city' visibility is much weaker away from the venue: #1 near your location vs #31 at the market reference.",
            'why_it_matters' => 'Customers close to the venue find you easily, while broader Jersey City discovery is less consistent.',
            'recommendation' => 'One controllable area Greplio can see is content freshness around broader bar discovery. Improving it does not guarantee a ranking change.',
            'greplio_next_step' => 'Greplio can prepare relevant content around this broader customer intent in a later step.',
            'caveat' => 'Observed positions are a local search sample, not your exact Google ranking.',
        ];
    }

    /**
     * @param  array<string, mixed>|string  $structured
     * @return array<string, mixed>
     */
    private function aiResponse(array|string $structured): array
    {
        $content = is_array($structured) ? json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $structured;

        return [
            'id' => 'resp_deepseek_4b2',
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => $content,
                ]],
            ]],
            'usage' => [
                'input_tokens' => 512,
                'output_tokens' => 640,
                'output_tokens_details' => [
                    'reasoning_tokens' => 420,
                ],
            ],
        ];
    }
}
