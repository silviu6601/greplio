<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioAiTask;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManager;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManagerValidator;
use Illuminate\Support\Facades\Http;
use Mockery;

/**
 * Step 31C — the shadow Action Manager contract: one decision per location,
 * every target grounded in existing state, no ranking-causation language, no
 * invented numbers, fingerprint reuse, last-good behaviour and no writes to
 * customer workflows.
 */
class LocalVisibilityActionManagerStep31CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_a_reused_fingerprint_costs_no_ai_call(): void
    {
        $location = $this->readyLocation();
        $payload = $this->monitorPayload();

        $this->mock(GreplioAiRouter::class, function ($mock) use ($payload): void {
            $mock->shouldReceive('run')->once()->andReturn($this->aiResult($payload));
        });

        $manager = app(LocalVisibilityActionManager::class);
        $first = $manager->decide($location);
        $second = $manager->decide($location);

        $this->assertSame(LocalVisibilityActionManager::STATUS_OK, $first['status']);
        $this->assertSame(1, $first['ai_calls']);
        $this->assertSame(LocalVisibilityActionManager::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame($first['payload']['decision'], $second['payload']['decision']);
    }

    public function test_a_changed_search_set_forces_a_new_decision(): void
    {
        $location = $this->readyLocation();

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->twice()->andReturn($this->aiResult($this->monitorPayload()));
        });

        $manager = app(LocalVisibilityActionManager::class);
        $first = $manager->decide($location);

        $term = LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => 'rooftop drinks jersey city',
            'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY,
            'is_active' => true,
            'metadata' => ['provenance' => 'test'],
        ]);
        $this->snapshot($location, $term, 4);

        $second = $manager->decide($location);

        $this->assertNotSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame(LocalVisibilityActionManager::STATUS_OK, $second['status']);
    }

    public function test_there_is_no_ai_call_without_measurement_evidence(): void
    {
        $location = $this->location('No Evidence Yet');

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->never();
        });

        $result = app(LocalVisibilityActionManager::class)->decide($location);

        $this->assertSame(LocalVisibilityActionManager::STATUS_BLOCKED, $result['status']);
        $this->assertSame(0, $result['ai_calls']);
        $this->assertSame(GreplioLocalVisibilityDecision::NO_ACTION_MONITOR, $result['payload']['decision']);
        $this->assertSame('NO_ACTION', $result['would_prepare']['target']);
    }

    public function test_one_action_maximum_is_enforced(): void
    {
        $validator = app(LocalVisibilityActionManagerValidator::class);
        $output = $this->monitorPayload();
        $output['additional_experiments'] = ['second action'];

        $validation = $validator->validate($this->evidence(), $output);

        $this->assertFalse($validation['ok']);
        $this->assertContains('more_than_one_action', $validation['errors']);
    }

    public function test_a_profile_action_requires_an_existing_verified_issue(): void
    {
        $validator = app(LocalVisibilityActionManagerValidator::class);
        $output = $this->payload([
            'decision' => GreplioLocalVisibilityDecision::FIX_PROFILE,
            'action_type' => 'PROFILE_HEALTH',
            'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
            'existing_workflow_id' => '999999',
        ]);

        $validation = $validator->validate($this->evidence(openIssueIds: []), $output);

        $this->assertFalse($validation['ok']);
        $this->assertContains('profile_action_without_verified_issue', $validation['errors']);

        /* The same action is valid against the issue that actually exists. */
        $linked = $output;
        $linked['recommended_experiment']['existing_workflow_id'] = '42';
        $valid = $validator->validate($this->evidence(openIssueIds: [42]), $linked);
        $this->assertTrue($valid['ok'], implode(',', $valid['errors']));
        $this->assertSame(42, $valid['destination']['value']);
        $this->assertSame('PROFILE_HEALTH_ISSUE_ID', $valid['destination']['target']);
    }

    public function test_a_content_action_needs_a_grounded_topic_and_no_prepared_idea(): void
    {
        $validator = app(LocalVisibilityActionManagerValidator::class);
        $output = $this->payload([
            'decision' => GreplioLocalVisibilityDecision::PREPARE_CONTENT,
            'action_type' => 'CONTENT_IDEA',
            'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
            'existing_workflow_id' => 'rooftop',
            'title' => 'Rooftop drinks in Jersey City',
        ]);

        $this->assertTrue(
            $validator->validate($this->evidence(), $output)['ok'],
            implode(',', $validator->validate($this->evidence(), $output)['errors']),
        );

        /* Invented services are not grounded in verified context. */
        $invented = $output;
        $invented['recommended_experiment']['existing_workflow_id'] = 'helicopter tours';
        $invented['recommended_experiment']['title'] = 'Helicopter tours';
        $this->assertContains(
            'content_topic_not_grounded',
            $validator->validate($this->evidence(), $invented)['errors'],
        );

        /* Similar content already prepared means no second idea. */
        $this->assertContains(
            'content_idea_already_prepared',
            $validator->validate($this->evidence(similarIdeaPrepared: true), $output)['errors'],
        );
    }

    public function test_review_growth_requires_a_supported_prominence_gap(): void
    {
        $validator = app(LocalVisibilityActionManagerValidator::class);
        $output = $this->payload([
            'decision' => GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'action_type' => 'REVIEW_REQUEST',
            'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
        ]);

        $this->assertContains(
            'review_action_without_supported_gap',
            $validator->validate($this->evidence(supportedGap: false), $output)['errors'],
        );

        $valid = $validator->validate($this->evidence(supportedGap: true), $output);
        $this->assertTrue($valid['ok'], implode(',', $valid['errors']));
        $this->assertSame('REVIEW_REQUEST_WORKFLOW', $valid['destination']['target']);
    }

    public function test_ranking_causation_language_and_invented_numbers_are_rejected(): void
    {
        $validator = app(LocalVisibilityActionManagerValidator::class);

        $causation = $this->monitorPayload();
        $causation['plain_language_problem'] = 'Posting more content will improve your ranking.';
        $this->assertContains('ranking_causation_language', $validator->validate($this->evidence(), $causation)['errors']);

        $invented = $this->monitorPayload();
        $invented['headline'] = 'You moved from position 17 to position 4.';
        $this->assertContains('unsupported_number:17', $validator->validate($this->evidence(), $invented)['errors']);
    }

    public function test_a_provider_failure_keeps_the_last_good_decision(): void
    {
        $location = $this->readyLocation();

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->once()->andReturn($this->aiResult($this->monitorPayload()));
        });
        $manager = app(LocalVisibilityActionManager::class);
        $good = $manager->decide($location);
        $this->assertSame(LocalVisibilityActionManager::STATUS_OK, $good['status']);

        /* The provider now fails on a forced refresh. */
        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->once()->andThrow(GreplioAiException::unsupportedTask('boom'));
        });
        $replacement = app(LocalVisibilityActionManager::class);

        $failed = $replacement->decide($location, ['refresh' => true]);

        $this->assertSame(LocalVisibilityActionManager::STATUS_FAILED, $failed['status']);
        $this->assertNotEmpty($failed['errors']);
        $this->assertSame($good['payload']['decision'], $failed['payload']['decision']);
    }

    public function test_a_shadow_content_decision_creates_no_customer_workflow(): void
    {
        $location = $this->readyLocation();

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->once()->andReturn($this->aiResult($this->payload([
                'decision' => GreplioLocalVisibilityDecision::PREPARE_CONTENT,
                'action_type' => 'CONTENT_IDEA',
                'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
                'existing_workflow_id' => 'rooftop',
                'title' => 'Rooftop drinks in Jersey City',
            ])));
        });

        $result = app(LocalVisibilityActionManager::class)->decide($location);

        $this->assertSame(LocalVisibilityActionManager::STATUS_OK, $result['status']);
        $this->assertSame('CONTENT_IDEA_TOPIC', $result['would_prepare']['target']);
        $this->assertSame('rooftop', $result['would_prepare']['value']);
        $this->assertFalse($result['payload']['prepared_in_shadow']);

        /* Shadow: nothing is created for the customer. */
        $this->assertSame(0, LocationSeoSuggestion::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function aiResult(?array $payload): GreplioAiResult
    {
        return new GreplioAiResult(
            task: GreplioAiTask::LOCAL_VISIBILITY_ACTION_MANAGER,
            provider: 'deepseek',
            model: 'deepseek-v4-pro',
            protocol: 'responses',
            content: (string) json_encode($payload),
            structured: $payload,
            requestId: 'test-request',
            inputTokens: 1200,
            outputTokens: 300,
            reasoningTokens: 100,
            latencyMs: 4200.0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function monitorPayload(): array
    {
        return $this->payload([
            'decision' => GreplioLocalVisibilityDecision::NO_ACTION_MONITOR,
            'action_type' => 'NONE',
            'capability' => GreplioLocalVisibilityCapability::NO_ACTION,
            'title' => 'Nothing to change yet',
        ]);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides): array
    {
        $decision = $overrides['decision'];
        $capability = $overrides['capability'];
        $actionType = $overrides['action_type'];
        $title = $overrides['title'] ?? 'Nothing to change yet';
        $workflowId = $overrides['existing_workflow_id'] ?? null;

        return [
            'decision' => $decision,
            'headline' => 'The sampled evidence is stable near your business.',
            'plain_language_problem' => 'Near your business the sampled results are strong.',
            'evidence' => ['You were found near position 1 in the recent samples.'],
            'recommended_experiment' => [
                'action_type' => $actionType,
                'title' => $title,
                'why_now' => 'The sampled searches support this.',
                'capability' => $capability,
                'destination' => $actionType,
                'preparation_allowed' => $decision === GreplioLocalVisibilityDecision::PREPARE_CONTENT,
                'existing_workflow_id' => $workflowId,
            ],
            'greplio_doing_now' => [],
            'needs_customer' => $capability === GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'verification_plan' => [
                'recheck_after_cycles' => 2,
                'what_will_be_compared' => 'the next weekly samples against today',
                'baseline_summary' => 'the current sampled positions',
            ],
            'confidence_state' => 'EARLY_SIGNAL',
        ];
    }

    /**
     * @param  array<int, int>  $openIssueIds
     * @return array<string, mixed>
     */
    private function evidence(array $openIssueIds = [], bool $similarIdeaPrepared = false, bool $supportedGap = false): array
    {
        return [
            'location' => ['id' => 1, 'name' => 'Rooftop Bars NYC', 'city' => 'New York', 'language' => 'English'],
            'visibility' => [
                'near_state' => 'Strong',
                'area_state' => 'Mixed',
                'searches' => [['term' => 'rooftop bar new york'], ['term' => 'bars jersey city']],
            ],
            'profile' => [
                'grounding_terms' => ['rooftop', 'bar', 'bars'],
                'open_issues' => array_map(fn (int $id): array => ['id' => $id], $openIssueIds),
            ],
            'reputation' => ['supported_prominence_gap' => $supportedGap],
            'content' => ['similar_idea_already_prepared' => $similarIdeaPrepared],
        ];
    }

    private function location(string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $this->tenant()->id,
            'name' => $name,
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);
    }

    private function tenant(): Tenant
    {
        if ($this->tenant === null) {
            $this->tenant = $this->createTenant();
        }

        return $this->tenant;
    }

    private ?Tenant $tenant = null;

    /**
     * A location with enough measured evidence, a verified profile and one open
     * profile issue — the realistic case the Action Manager reasons about.
     */
    private function readyLocation(): Location
    {
        $location = $this->location('Rooftop Bars NYC');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => 'Rooftop Bars NYC',
            'primary_category' => 'bar',
            'address' => '1 Main St, Jersey City',
            'rating' => 4.6,
            'review_count' => 120,
            'total_photos' => 4,
            'is_claimed' => true,
            'synced_at' => now(),
        ]);

        GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'profile_description_address_only',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'The description only repeats the address',
            'why_it_matters' => 'A real description helps people understand the business.',
            'how_to_fix_summary' => 'Write a short description.',
            'action_capability' => 'greplio_can_prepare',
            'action_type' => 'profile_suggestion_preparation',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'fact_basis' => 'verified_profile.description',
            'first_detected_at' => now()->subDays(3),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $term = LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => 'rooftop bar jersey city',
            'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
            'is_active' => true,
            'metadata' => ['provenance' => 'test'],
        ]);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $term, $position);
            $this->snapshot($location, $term, $position, market: true);
        }

        return $location;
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
            'search_origin_label' => $market ? 'market_reference:location_name:Jersey City' : 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => $position,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }
}
