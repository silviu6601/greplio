<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Constants\TenancyPermissionConstants;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManager;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManagerEvidence;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionRelevanceGate;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Step 31C.2 — the Action Relevance Gate.
 *
 * A customer business action may only appear when the whole chain is
 * defensible: measured problem → verified condition → action addressing it →
 * playbook basis → existing target → verification plan.
 */
class LocalVisibilityStep31C2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_a_prepared_google_post_is_not_surfaced_without_a_supported_reason(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York', rating: 4.5, reviews: 199);
        $this->measuredProblem($location);

        /* A prepared Google Post exists, and Profile Health has the post issue. */
        $issue = $this->googlePostIssue($location);
        $this->preparedGooglePost($location);
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Share the prepared Google Post',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNull($row['business_action']);
        $this->assertSame(LocalVisibilityActionRelevanceGate::TARGET_PROFILE_HEALTH_ISSUE, $row['action_relevance']['target_type']);
        $this->assertSame('issue_is_not_a_visibility_remedy', $row['action_relevance']['action_relevance_reason']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $row['customer_status']);
        $this->assertSame('Nothing to change right now', $row['primary_customer_message']);
        $this->assertNull($row['next_step']['url']);
    }

    public function test_a_review_campaign_without_reputation_evidence_is_not_surfaced(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Strong Reputation', 'Iași', 47.1585, 27.6014);
        /* We are stronger than every recurring competitor. */
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 4.9, reviews: 900);
        $this->measuredProblem($location, competitorRating: 4.2, competitorReviews: 40);
        $this->preparedReviewCampaign($location);
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNull($row['business_action']);
        $this->assertSame('no_supported_reputation_gap', $row['action_relevance']['action_relevance_reason']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $row['customer_status']);
    }

    public function test_a_verified_discoverability_issue_with_a_supported_relation_is_surfaced(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);

        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number');
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNotNull($row['business_action']);
        $this->assertSame('SUPPORTED', $row['business_action']['action_relevance_status']);
        $this->assertSame(LocalVisibilityActionRelevanceGate::TARGET_PROFILE_HEALTH_ISSUE, $row['business_action']['target_type']);
        $this->assertSame((string) $issue->id, (string) $row['business_action']['target_id']);
        $this->assertNotSame('', (string) $row['business_action']['playbook_basis']);
        $this->assertNotSame([], (array) $row['business_action']['action_evidence_refs']);
        $this->assertSame('Add a phone number', $row['primary_customer_message']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $row['customer_status']);
        $this->assertNotNull($row['next_step']['url']);
    }

    public function test_a_supported_review_growth_action_has_a_valid_target_id(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 3.8, reviews: 41);
        $this->measuredProblem($location, competitorRating: 4.9, competitorReviews: 63);
        $campaign = $this->preparedReviewCampaign($location);
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNotNull($row['business_action']);
        $this->assertSame('SUPPORTED', $row['business_action']['action_relevance_status']);
        $this->assertSame(LocalVisibilityActionRelevanceGate::TARGET_REVIEW_REQUEST_CAMPAIGN, $row['business_action']['target_type']);
        $this->assertSame((string) $campaign->id, (string) $row['business_action']['target_id']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $row['customer_status']);
        $this->assertNotNull($row['next_step']['url']);
    }

    public function test_a_resolved_or_verified_fixed_target_cannot_be_surfaced(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);

        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number', [
            'status' => GoogleProfileHealthIssueStatus::RESOLVED,
            'resolution_source' => 'verified',
            'verification' => ['result' => 'verified_fixed', 'exists' => false, 'source' => 'verified_profile.phone'],
        ]);

        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNull($row['business_action']);
        $this->assertSame('profile_issue_no_longer_open', $row['action_relevance']['action_relevance_reason']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function causationPhrases(): array
    {
        return [
            'ranking' => ['will improve your ranking'],
            'boost' => ['this will boost visibility'],
            'cause' => ['this caused the decline'],
            'competitor' => ['competitor x ranks because'],
        ];
    }

    #[DataProvider('causationPhrases')]
    public function test_unsupported_causation_wording_is_never_produced(string $phrase): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);
        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number');
        $payload = $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        );
        /* Even if the model produced such wording, it must not reach the customer. */
        $payload['headline'] = $phrase;
        $payload['plain_language_problem'] = $phrase;
        $payload['recommended_experiment']['why_now'] = $phrase;
        $this->storeActionManagerDecision($location, $payload);

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);
        $customerCopy = mb_strtolower(implode(' ', array_filter([
            (string) $row['primary_customer_message'],
            (string) $row['next_step']['why'],
            (string) $row['next_step']['title'],
            (string) $row['secondary_greplio_status'],
        ])));

        $this->assertStringNotContainsString($phrase, $customerCopy);
        /* The verified issue title and profile basis are what the customer sees. */
        foreach (['improve your ranking', 'boost visibility', 'caused the decline', 'ranks because'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $customerCopy);
        }
    }

    public function test_system_maintenance_never_outranks_a_supported_action(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);
        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number');
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        /* The analysis refresh is pending (no stored analysis) and stays secondary. */
        $this->assertContains(
            GreplioLocalVisibilitySystemAction::REFRESH_ANALYSIS,
            array_column($row['system_work'], 'action'),
        );
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $row['customer_status']);
        $this->assertSame('Add a phone number', $row['next_step']['title']);
        $this->assertFalse(str_starts_with((string) $row['next_step']['title'], 'Greplio '));
    }

    public function test_no_supported_action_renders_nothing_to_change_right_now(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche', 'Iași', 47.1814853, 27.5722627);
        $this->profile($location, 'restaurant', 'Strada Sărărie 212, 700452 Iași', rating: 4.4, reviews: 420);
        $this->measuredProblem($location, competitorRating: 4.3, competitorReviews: 300, category: 'restaurant');

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertNull($row['business_action']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $row['customer_status']);
        $this->assertSame('Nothing to change right now', $row['primary_customer_message']);
        $this->assertNull($row['next_step']['url']);
        $this->assertNotNull($row['secondary_greplio_status']);
    }

    public function test_malformed_and_retired_searches_remain_excluded_after_the_gate(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'dental clinic', 'Strada Palas 7, 700032 Iași');

        $good = $this->term($location, 'dental clinic iași', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $bad = $this->term($location, 'dental dental clinic iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);

        foreach ([2, 3, 2] as $position) {
            $this->snapshot($location, $good, $position);
            $this->snapshot($location, $bad, $position);
        }

        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number');
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);
        $json = (string) json_encode($row);

        $this->assertStringNotContainsString('dental dental', $json);
        $this->assertSame(['dental clinic iași'], array_column($row['searches'], 'term'));
        $this->assertFalse($row['comparison_available']);
    }

    public function test_the_verification_baseline_contains_only_eligible_measurements(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $terms = $this->measuredProblem($location);
        $this->retiredPublicSearch($location, $terms[0]);

        $issue = $this->profileIssue($location, 'missing_phone', 'Add a phone number');
        $this->storeActionManagerDecision($location, $this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add the missing phone number',
        ));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);
        $visibility = (string) json_encode($row['searches']);

        $this->assertStringNotContainsString('retired public search', $visibility);
        $this->assertCount(2, $row['searches']);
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

    private function profile(Location $location, string $category, string $address, float $rating = 4.6, int $reviews = 120): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => (string) $location->name,
            'primary_category' => $category,
            'address' => $address,
            'phone' => '+40 232 000 000',
            'website' => 'https://example.test',
            'rating' => $rating,
            'review_count' => $reviews,
            'is_claimed' => true,
            'synced_at' => now(),
        ]);
    }

    /**
     * A measured weak/strong comparison plus recurring competitors with the
     * given rating/review base.
     *
     * @return array<int, LocationVisibilityTerm>
     */
    private function measuredProblem(Location $location, float $competitorRating = 4.6, int $competitorReviews = 150, string $category = 'bar'): array
    {
        $strong = $this->term($location, 'rooftop '.$category.' '.$this->cityToken($location), LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $weak = $this->term($location, $category.' '.$this->cityToken($location), LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $strong, $position);
        }

        foreach ([18, 22, 20] as $position) {
            $this->snapshot($location, $weak, $position);
        }

        /* Recurring competitor appearances inside the same samples. */
        for ($index = 0; $index < 6; $index++) {
            $snapshot = $this->snapshot($location, $weak, 22);
            $this->observedResult($snapshot, 1, 'Recurring Rival', $competitorRating, $competitorReviews);
        }

        return [$strong, $weak];
    }

    private function cityToken(Location $location): string
    {
        return strtolower((string) $location->city);
    }

    private function retiredPublicSearch(Location $location, LocationVisibilityTerm $term): LocationVisibilityTerm
    {
        $retired = $this->term($location, 'retired public search', LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY, active: false);
        $this->snapshot($location, $retired, 3);

        return $retired;
    }

    private function profileIssue(Location $location, string $key, string $title, array $overrides = []): GoogleProfileHealthIssue
    {
        return GoogleProfileHealthIssue::query()->create($overrides + [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => $key,
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => $title,
            'why_it_matters' => 'Customers cannot find or understand the business as well without it.',
            'how_to_fix_summary' => 'Add the missing information.',
            'action_capability' => 'OPEN_GOOGLE',
            'action_type' => 'fix_in_google',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'fact_basis' => 'verified_profile.phone',
            'verification' => ['trust' => 'high', 'exists' => true, 'result' => 'still_present', 'source' => 'verified_profile.phone'],
            'first_detected_at' => now()->subDays(3),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function googlePostIssue(Location $location): GoogleProfileHealthIssue
    {
        return GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'publish_google_post',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'Share a current Google Post',
            'why_it_matters' => 'A recent post keeps the profile current.',
            'how_to_fix_summary' => 'Publish a post.',
            'action_capability' => 'GREPLIO_CAN_DO',
            'action_type' => 'create_google_post',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'fact_basis' => 'greplio_observed.latest_observed_post_at',
            'verification' => ['trust' => 'medium', 'exists' => true, 'result' => 'still_present', 'source' => 'greplio_observed.latest_observed_post_at'],
            'first_detected_at' => now()->subDays(3),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function preparedGooglePost(Location $location): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'priority' => 'medium',
            'publish_status' => 'draft',
            'title' => 'Share a service-and-atmosphere focused update',
            'summary' => 'Prepared post waiting for approval.',
        ]);
    }

    private function preparedReviewCampaign(Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'name' => 'Review growth — '.$location->name,
            'channel' => 'email',
            'status' => 'draft',
            'total_recipients' => 0,
            'eligible_recipients_count' => 0,
            'sent_count' => 0,
        ]);
    }

    /**
     * A stored (cached) Action Manager decision whose fingerprint matches the
     * current context, so the AI-free read path can use it.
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

    /**
     * @return array<string, mixed>
     */
    private function decisionPayload(
        string $decision,
        string $actionType,
        string $capability,
        ?string $workflowId,
        string $title,
    ): array {
        return [
            'decision' => $decision,
            'headline' => $title,
            'plain_language_problem' => 'A measured visibility weakness exists for this location.',
            'evidence' => ['One measured search is weaker than the strongest one.'],
            'recommended_experiment' => [
                'action_type' => $actionType,
                'title' => $title,
                'why_now' => 'A verified condition supports this action.',
                'capability' => $capability,
                'destination' => $actionType,
                'preparation_allowed' => false,
                'existing_workflow_id' => $workflowId,
            ],
            'greplio_doing_now' => [],
            'needs_customer' => true,
            'verification_plan' => [
                'recheck_after_cycles' => 2,
                'what_will_be_compared' => 'the same eligible searches after the action',
                'baseline_summary' => 'the current eligible measured positions',
            ],
            'confidence_state' => 'ENOUGH_EVIDENCE',
        ];
    }

    private function term(Location $location, string $term, string $sourceType, bool $active = true): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'is_active' => $active,
            'metadata' => ['provenance' => 'test fixture'],
        ]);
    }

    private function snapshot(Location $location, LocationVisibilityTerm $term, int $position): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'search_origin_latitude' => (float) $location->latitude,
            'search_origin_longitude' => (float) $location->longitude,
            'search_origin_label' => 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => $position,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    private function observedResult(LocationVisibilitySnapshot $snapshot, int $position, string $name, float $rating, int $reviews): LocationVisibilityResult
    {
        return LocationVisibilityResult::query()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'rating_value' => $rating,
            'votes_count' => $reviews,
        ]);
    }
}
