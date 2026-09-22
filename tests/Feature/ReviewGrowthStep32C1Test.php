<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Review;
use App\Models\ReviewGrowthAnalysis;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthDataSufficiency;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthEvidenceBuilder;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthExecutionReadiness;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthOpportunityGate;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPlaybook;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPreparedWorkPlanner;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;

/**
 * Step 32C.1 — opportunity and execution must be independent.
 *
 * Evidence decides whether review growth is needed.
 * Workflow state decides how Greplio acts on that decision.
 */
class ReviewGrowthStep32C1Test extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function location(float $rating = 4.0, int $reviews = 60, int $recentReviews = 3): array
    {
        config()->set('services.greplio.review_growth.manager.stale_profile_days', 3650);

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Separation Bar',
            'status' => LocationStatus::ACTIVE,
            'city' => 'New York',
            'google_maps_url' => 'https://maps.google.com/?cid=123456789',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviews,
            'synced_at' => now(),
        ]);

        for ($i = 0; $i < $recentReviews; $i++) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 3,
                'reviewed_at' => now()->subDays($i * 30 + 1),
            ]);
        }

        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $this->addRecurringCompetitors($location);

        return [$tenant, $location];
    }

    private function addRecurringCompetitors(Location $location, float $rating = 4.9, int $reviews = 1400): void
    {
        $term = LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => 'separation probe',
            'source_type' => 'manual',
            'is_active' => true,
        ]);

        for ($i = 0; $i < 4; $i++) {
            $snapshot = LocationVisibilitySnapshot::factory()->forTerm($term)->create([
                'searched_at' => now()->subDays($i),
                'status' => 'success',
            ]);

            LocationVisibilityResult::factory()->create([
                'snapshot_id' => $snapshot->id,
                'position' => 2,
                'business_name' => 'Recurring Rival',
                'rating_value' => $rating,
                'votes_count' => $reviews,
                'is_target' => false,
            ]);
        }
    }

    private function addEligibleCustomer(Location $location): ReviewRequestRecipient
    {
        return ReviewRequestRecipient::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'email' => 'eligible@example.test',
            'email_consent' => true,
            'consented_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function fakeRouter(array $output, int $calls = 0): Mockery\MockInterface
    {
        $result = new GreplioAiResult(
            task: 'review_growth_manager',
            provider: 'deepseek',
            model: 'deepseek-v4-pro',
            protocol: 'responses',
            content: (string) json_encode($output),
            structured: $output,
            requestId: 'test-request',
            inputTokens: 100,
            outputTokens: 200,
            reasoningTokens: 50,
            latencyMs: 12.5,
        );

        $mock = Mockery::mock(GreplioAiRouter::class);
        $mock->shouldReceive('run')->times($calls)->andReturn($result);
        app()->instance(GreplioAiRouter::class, $mock);

        return $mock;
    }

    /**
     * @return array<string, mixed>
     */
    private function warrantedOutput(): array
    {
        return [
            'decision' => 'ACTION_WARRANTED',
            'reason_summary' => 'The verified rating and review base are materially weaker than recurring competitors.',
            'evidence_refs' => ['profile.rating', 'gaps.rating_gap', 'competitors.recurring_count'],
            'suggested_campaign_goal' => 'Ask recent customers for honest feedback.',
            'verification_plan' => [
                'what_will_be_compared' => 'New reviews and the verified rating after the campaign.',
                'windows_days' => [30, 60, 90],
                'recheck_after_days' => 30,
            ],
            'confidence_basis' => 'Two review windows compared with observed recurring competitor evidence.',
            'message_assessment' => [
                'existing_default_adequate' => true,
                'proposed_message' => null,
                'why' => 'The approved default template already asks for honest feedback.',
            ],
        ];
    }

    private function manager(): ReviewGrowthManagerService
    {
        return app(ReviewGrowthManagerService::class);
    }

    public function test_zero_customers_cannot_change_the_opportunity_decision(): void
    {
        [, $location] = $this->location();
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision']);
        $this->assertSame(0, (int) $result['execution']['eligible_customers']);
        $this->assertSame(ReviewGrowthExecutionReadiness::NEED_CUSTOMERS, $result['execution']['state']);
        $this->assertSame('Add customers', $result['customer_copy']['action_label']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::NO_ACTION, $result['prepared_work']['outcome']);
    }

    public function test_monitor_with_zero_customers_offers_no_customer_cta(): void
    {
        [, $location] = $this->location(rating: 4.9, reviews: 5000, recentReviews: 20);
        $this->fakeRouter([
            'decision' => 'MONITOR',
            'reason_summary' => 'The rating is strong and the recent review flow is healthy.',
            'evidence_refs' => ['profile.rating', 'reviews.reviews_last_30d'],
            'suggested_campaign_goal' => 'No review request needed right now.',
            'verification_plan' => [
                'what_will_be_compared' => 'New reviews and the verified rating.',
                'windows_days' => [30, 60, 90],
                'recheck_after_days' => 30,
            ],
            'confidence_basis' => 'Strong rating with healthy recent review flow.',
            'message_assessment' => [
                'existing_default_adequate' => true,
                'proposed_message' => null,
                'why' => 'No review request is warranted.',
            ],
        ], calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame('MONITOR', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::NOT_APPLICABLE, $result['execution']['state']);
        $this->assertNull($result['customer_copy']['action_label']);
        $this->assertStringContainsString('Nothing to do right now', $result['customer_copy']['headline']);
    }

    public function test_existing_campaign_cannot_change_the_opportunity_decision(): void
    {
        [, $location] = $this->location();
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
        ]);
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);

        /* The opportunity is decided by reputation evidence, not the campaign. */
        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED, $result['execution']['state']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_REUSE, $result['prepared_work']['outcome']);
        $this->assertStringContainsString('campaign', strtolower((string) $result['customer_copy']['execution_headline']));
    }

    public function test_monitor_with_existing_campaign_surfaces_no_review_growth_recommendation(): void
    {
        [, $location] = $this->location(rating: 4.9, reviews: 5000, recentReviews: 20);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
        ]);
        $this->fakeRouter([
            'decision' => 'MONITOR',
            'reason_summary' => 'Healthy rating and review flow.',
            'evidence_refs' => ['profile.rating', 'reviews.reviews_last_30d'],
            'suggested_campaign_goal' => 'No review request needed right now.',
            'verification_plan' => [
                'what_will_be_compared' => 'New reviews and the verified rating.',
                'windows_days' => [30],
                'recheck_after_days' => 30,
            ],
            'confidence_basis' => 'Healthy momentum.',
            'message_assessment' => ['existing_default_adequate' => true, 'proposed_message' => null, 'why' => 'Not needed.'],
        ], calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame('MONITOR', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::NOT_APPLICABLE, $result['execution']['state']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::NO_ACTION, $result['prepared_work']['outcome']);
        /* The campaign stays accessible in Review Requests, never as a growth recommendation. */
        $this->assertNull($result['customer_copy']['action_label']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
        $this->assertTrue(ReviewRequestCampaign::query()->whereKey($campaign->id)->exists());
    }

    public function test_sender_configuration_cannot_change_the_opportunity_decision(): void
    {
        [$tenant, $location] = $this->location();
        $this->addEligibleCustomer($location);

        /* Break the sender configuration (execution fact). */
        ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->update([
            'email_enabled' => false,
            'smtp_password_encrypted' => null,
        ]);

        $this->fakeRouter($this->warrantedOutput(), calls: 1);
        $result = $this->manager()->decide($location);

        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::SENDER_NEEDS_SETUP, $result['execution']['state']);
        $this->assertSame('Open sending setup', $result['customer_copy']['action_label']);
    }

    public function test_campaign_approval_cannot_change_the_opportunity_decision(): void
    {
        [, $location] = $this->location();
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'approved_at' => now(),
        ]);
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED, $result['execution']['state']);
        $this->assertTrue($campaign->refresh()->approved_at !== null);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_action_warranted_with_existing_draft_becomes_campaign_already_prepared(): void
    {
        [, $location] = $this->location();
        $existing = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => 'greplio_review_growth_manager'],
        ]);
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED, $result['execution']['state']);
        $this->assertSame($existing->id, $result['prepared_work']['target_campaign_id']);
        $this->assertSame('Review the prepared campaign', $result['customer_copy']['action_label']);
    }

    public function test_recent_campaign_creates_a_cooldown_state_not_an_opportunity_monitor(): void
    {
        [, $location] = $this->location();
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'sent_count' => 2,
            'last_sent_at' => now()->subDays(5),
        ]);
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);

        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision'], 'A recent send must not rewrite the reputation truth.');
        $this->assertSame(ReviewGrowthExecutionReadiness::RECENT_CAMPAIGN_COOLDOWN, $result['execution']['state']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::NO_ACTION, $result['prepared_work']['outcome']);
        $this->assertStringContainsString('wait', strtolower((string) $result['customer_copy']['message']));
    }

    public function test_insufficient_reputation_evidence_is_gather_more_data_with_zero_ai_calls(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthDataSufficiency::INSUFFICIENT_PROFILE, $result['data_state']);
        $this->assertSame('GATHER_MORE_DATA', $result['opportunity']['decision']);
        $this->assertSame(0, $result['ai_calls']);
        $this->assertSame(ReviewGrowthExecutionReadiness::NOT_APPLICABLE, $result['execution']['state']);
    }

    public function test_opportunity_evidence_change_invalidates_the_ai_decision(): void
    {
        [, $location] = $this->location();
        $this->fakeRouter($this->warrantedOutput(), calls: 2);

        $service = $this->manager();
        $first = $service->decide($location);
        $this->assertSame(1, $first['ai_calls']);

        BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->update(['rating' => 3.4, 'synced_at' => now()]);

        $second = $service->decide($location);

        $this->assertSame(1, $second['ai_calls']);
        $this->assertNotSame($first['context_fingerprint'], $second['context_fingerprint']);
    }

    public function test_execution_state_change_does_not_require_a_new_ai_call(): void
    {
        [, $location] = $this->location();
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $service = $this->manager();
        $first = $service->decide($location);
        $this->assertSame(ReviewGrowthExecutionReadiness::NEED_CUSTOMERS, $first['execution']['state']);

        /* Execution-only changes: add a customer, then a campaign. */
        $this->addEligibleCustomer($location);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
        ]);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        $second = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame('ACTION_WARRANTED', $second['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED, $second['execution']['state']);
    }

    public function test_ai_context_and_output_contain_no_customer_identifiers(): void
    {
        [$tenant, $location] = $this->location();
        $recipient = $this->addEligibleCustomer($location);

        $captured = null;
        $mock = Mockery::mock(GreplioAiRouter::class);
        $mock->shouldReceive('run')->once()->andReturnUsing(function (string $task, array $input) use (&$captured): GreplioAiResult {
            $captured = $input;

            return new GreplioAiResult(
                task: 'review_growth_manager',
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: '{}',
                structured: $this->warrantedOutput(),
            );
        });
        app()->instance(GreplioAiRouter::class, $mock);

        $this->manager()->decide($location);

        $payload = (string) json_encode($captured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertNotNull($captured);
        foreach ([
            (string) $recipient->email,
            (string) ($recipient->first_name ?? ''),
            'eligible@example.test',
            $location->name.' customer',
            '"eligible_customers"',
            '"open_campaign_id"',
        ] as $forbidden) {
            if ($forbidden === '') {
                continue;
            }

            $this->assertStringNotContainsString($forbidden, $payload, 'AI context must never contain execution facts or customer data.');
        }

        $this->assertStringContainsString('reputation_evidence', $payload);
    }

    public function test_gate_inputs_are_reputation_only(): void
    {
        [, $location] = $this->location();
        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);

        $allowedPrefixes = ['profile.', 'reviews.', 'competitors.', 'gaps.'];

        foreach ((array) $gate['inputs'] as $key) {
            $this->assertTrue(
                collect($allowedPrefixes)->contains(fn (string $prefix): bool => str_starts_with($key, $prefix)),
                "Gate input [{$key}] is not reputation evidence.",
            );
        }

        $inputs = implode(' ', (array) $gate['inputs']);
        foreach (['audience', 'campaign', 'destination', 'sender', 'eligible'] as $executionWord) {
            $this->assertStringNotContainsString($executionWord, $inputs);
        }
    }

    public function test_no_gating_incentive_or_selective_solicitation_survives(): void
    {
        [, $location] = $this->location();
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $result = $this->manager()->decide($location);
        $copy = $result['customer_copy'];

        $this->assertStringNotContainsString('5 star', strtolower((string) $json = json_encode($copy)));
        $this->assertStringNotContainsString('reward', strtolower((string) $json));
        $this->assertStringNotContainsString('incentive', strtolower((string) $json));
        $this->assertStringNotContainsString('rank', strtolower((string) $json));

        $this->assertSame('ACTION_WARRANTED', $result['opportunity']['decision']);
    }

    public function test_shadow_run_sends_nothing_and_writes_no_campaign(): void
    {
        Http::fake();
        Mail::fake();

        [$tenant, $location] = $this->location();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->warrantedOutput(), calls: 1);

        $campaignsBefore = ReviewRequestCampaign::query()->count();
        $this->manager()->decide($location);

        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame($campaignsBefore, ReviewRequestCampaign::query()->count());
        $this->assertSame(0, (int) ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->sum('sent_count'));
        $this->assertSame(1, ReviewGrowthAnalysis::query()->where('location_id', $location->id)->count());
    }

    public function test_playbook_contract_declares_the_opportunity_only_vocabulary(): void
    {
        $this->assertSame(['ACTION_WARRANTED', 'MONITOR', 'GATHER_MORE_DATA'], ReviewGrowthPlaybook::DECISIONS);
        $this->assertSame('review-growth-manager-playbook:v2', ReviewGrowthPlaybook::VERSION);

        foreach (['audience.eligible_email', 'campaign.open_campaign_id', 'destination.review_link_available', 'audience.eligible_sms'] as $key) {
            $this->assertNotContains($key, ReviewGrowthPlaybook::evidenceKeys());
        }
    }
}
