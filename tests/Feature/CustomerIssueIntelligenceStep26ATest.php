<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\GreplioAiTask;
use App\Models\BusinessProfileSnapshot;
use App\Models\CustomerIssueAnalysis;
use App\Models\CustomerRecoveryPlaybook;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueAnalysisStore;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * Step 26A — Customer Issue Intelligence VNext (shadow mode).
 *
 * No external provider calls: the AI router is mocked and HTTP is faked.
 */
class CustomerIssueIntelligenceStep26ATest extends FeatureTest
{
    public function test_engine_returns_the_structured_contract_and_persists_shadow_state(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $this->mockRouter($this->structured([
            'needs_business_action' => true,
            'priority' => 'ACT_NOW',
            'primary_issue' => 'Long wait for food',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME, CustomerIssueCode::STAFF_BEHAVIOR],
            'what_happened' => 'The guest waited over an hour for their meal.',
            'recommended_next_step' => 'Pull the kitchen ticket times for Sunday evening and fix the bottleneck.',
            'reply_timing' => 'CHECK_THEN_REPLY',
            'customer_recovery_goal' => 'Show the guest the wait is being fixed, not just apologised for.',
            'things_to_check' => ['Kitchen ticket times', 'Sunday staffing', 'Table turns'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ]));

        $result = app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        $this->assertTrue($result->needsBusinessAction);
        $this->assertSame(CustomerIssuePriority::ACT_NOW, $result->priority);
        $this->assertSame(CustomerIssueCode::WAIT_TIME, $result->primaryIssueCode);
        $this->assertSame([CustomerIssueCode::WAIT_TIME, CustomerIssueCode::STAFF_BEHAVIOR], $result->issueCodes);
        $this->assertCount(3, $result->thingsToCheck);
        $this->assertTrue($result->contractValid);
        $this->assertSame(CustomerRecoveryPlaybookService::BASELINE_VERSION, $result->meta['playbook_version']);

        $stored = CustomerIssueAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertSame($tenant->id, $stored->tenant_id);
        $this->assertSame($location->id, $stored->location_id);
        $this->assertSame(CustomerIssueCode::WAIT_TIME, $stored->primary_issue_code);
        $this->assertSame(CustomerIssuePriority::ACT_NOW, $stored->priority);
        $this->assertTrue($stored->contract_valid);
        $this->assertSame(CustomerIssueIntelligenceEngine::PROMPT_VERSION, $stored->prompt_version);
    }

    public function test_shadow_engine_never_touches_production_alert_rows(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => 'low_rating',
            'severity' => 'medium',
            'risk_score' => 25,
        ]);

        $before = $alert->only(['status', 'severity', 'risk_score', 'summary', 'recommended_action']);

        $this->mockRouter($this->structured());
        app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        $this->assertSame($before, $alert->refresh()->only(['status', 'severity', 'risk_score', 'summary', 'recommended_action']));
        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $review->id)->count());
    }

    public function test_malformed_model_answers_are_clamped_and_flagged(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $this->mockRouter($this->structured([
            'needs_business_action' => true,
            'priority' => 'SUPER URGENT',
            'primary_issue' => 'Something',
            'primary_issue_code' => 'NOT_A_REAL_CODE',
            'issue_codes' => ['NOT_A_REAL_CODE', 'wait time'],
            'what_happened' => 'Something happened.',
            'recommended_next_step' => 'Do something.',
            'reply_timing' => 'whenever',
            'customer_recovery_goal' => 'Recover.',
            'things_to_check' => ['a', 'b', 'c', 'd'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ]));

        $result = app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        // Unknown priority and reply timing fall back to the safe defaults.
        $this->assertSame(CustomerIssuePriority::MONITOR, $result->priority);
        $this->assertSame('REPLY_NOW', $result->replyTiming);
        // Unknown codes are dropped, known codes are normalized, max three checks.
        $this->assertSame([CustomerIssueCode::WAIT_TIME], $result->issueCodes);
        $this->assertSame(CustomerIssueCode::WAIT_TIME, $result->primaryIssueCode);
        $this->assertCount(3, $result->thingsToCheck);
    }

    public function test_incomplete_answers_are_persisted_as_failures_not_facts(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $this->mockRouter($this->structured([
            'needs_business_action' => true,
            'priority' => 'ACT_NOW',
            'primary_issue' => '',
            'primary_issue_code' => CustomerIssueCode::OTHER,
            'issue_codes' => [],
            'what_happened' => '',
            'recommended_next_step' => '',
            'reply_timing' => 'REPLY_NOW',
            'customer_recovery_goal' => '',
            'things_to_check' => [],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ]));

        $result = app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        $this->assertFalse($result->contractValid);
        $this->assertSame('incomplete_contract', $result->failureReason);

        $stored = CustomerIssueAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertFalse($stored->contract_valid);
        $this->assertSame('incomplete_contract', $stored->failure_reason);
    }

    public function test_provider_failures_do_not_break_the_run(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new \RuntimeException('provider unavailable'));
        });

        $result = app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        $this->assertFalse($result->contractValid);
        $this->assertSame('provider unavailable', $result->failureReason);
        $this->assertSame(1, CustomerIssueAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_recurrence_is_calculated_from_the_database_only(): void
    {
        [$tenant, $location, $review] = $this->scenario(rating: 2, text: 'We waited 50 minutes for the food.');
        Review::query()->whereKey($review->id)->update(['reviewed_at' => now()->subDays(2)]);

        // Four earlier wait-time issues: 3 in the last 30 days, 1 in the previous 30.
        foreach ([5, 12, 20] as $daysAgo) {
            $this->priorAnalysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays($daysAgo));
        }
        $this->priorAnalysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays(45));
        // A different issue must not be counted as recurrence.
        $this->priorAnalysis($tenant, $location, CustomerIssueCode::BILLING, now()->subDays(3));

        $this->mockRouter($this->structured([
            'needs_business_action' => true,
            'priority' => 'ACT_NOW',
            'primary_issue' => 'Long wait',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME],
            'what_happened' => 'A guest waited 50 minutes.',
            'recommended_next_step' => 'Check kitchen ticket times for the shift.',
            'reply_timing' => 'CHECK_THEN_REPLY',
            'customer_recovery_goal' => 'Fix the wait and invite the guest back.',
            'things_to_check' => ['Kitchen ticket times'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ]));

        $result = app(CustomerIssueIntelligenceEngine::class)->analyze($review);
        $recurrence = $result->meta['recurrence'];

        $this->assertSame(3, $recurrence['last_30_days']);
        $this->assertSame(1, $recurrence['previous_30_days']);
        $this->assertSame(4, $recurrence['last_90_days']);
        $this->assertSame('rising', $recurrence['trend']);
        $this->assertSame(
            '3 wait-time complaints in the last 30 days, up from 1 in the previous 30 days.',
            $recurrence['insight'],
        );
        $this->assertSame([CustomerIssueCode::WAIT_TIME => 4, CustomerIssueCode::BILLING => 1], $recurrence['history']);

        // The model is never asked for counts.
        $this->assertArrayNotHasKey('last_30_days', $result->meta);
    }

    public function test_recurrence_is_independent_of_analysis_order(): void
    {
        [$tenant, $location, $review] = $this->scenario(rating: 2, text: 'We waited 50 minutes for the food.');
        Review::query()->whereKey($review->id)->update(['reviewed_at' => now()->subDays(2)]);

        // The same JSON corpus, persisted in two different orders, must produce
        // identical windows for the review under test.
        $counts = [];

        foreach ([[3, 10, 45], [45, 3, 10]] as $order) {
            CustomerIssueAnalysis::query()->delete();

            foreach ($order as $daysAgo) {
                $this->priorAnalysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays($daysAgo));
            }

            $counts[] = app(CustomerIssueAnalysisStore::class)
                ->occurrences((int) $location->id, CustomerIssueCode::WAIT_TIME, now()->subDays(2), (int) $review->id);
        }

        $this->assertSame($counts[0], $counts[1]);
        $this->assertSame(2, $counts[0]['last_30_days']);
        $this->assertSame(1, $counts[0]['previous_30_days']);
        $this->assertSame(3, $counts[0]['last_90_days']);
    }

    public function test_prompt_requires_grounded_verify_then_act_recommendations(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $system = null;
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$system): void {
            $mock->shouldReceive('run')
                ->once()
                ->withArgs(function (string $task, array $input, array $options) use (&$system): bool {
                    $system = (string) ($input['system'] ?? '');

                    return true;
                })
                ->andReturn($this->structured());
        });

        app(CustomerIssueIntelligenceEngine::class)->analyze($review);

        $this->assertStringContainsString('KNOWN', (string) $system);
        $this->assertStringContainsString('THING TO VERIFY', (string) $system);
        $this->assertStringContainsString('Never instruct an unconditional internal action', (string) $system);
        // Step 26B.2 bumped the prompt to the calibrated v4 text.
        $this->assertSame('customer-issue-intelligence:v4', CustomerIssueIntelligenceEngine::PROMPT_VERSION);
        $this->assertStringContainsString('Dominance beats order', (string) $system);
    }

    public function test_context_packet_is_bounded_and_verified(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        Review::query()->whereKey($review->id)->update([
            'review_text' => str_repeat('Very long complaint. ', 300),
            'owner_answer' => 'Thanks for the feedback.',
            'is_answered' => true,
            'has_owner_answer' => true,
            'original_language' => 'en',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'primary_category' => 'restaurant',
            'synced_at' => now(),
        ]);

        $captured = null;
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('run')
                ->once()
                ->withArgs(function (string $task, array $input, array $options) use (&$captured): bool {
                    $captured = json_decode((string) $input['prompt'], true);

                    return true;
                })
                ->andReturn($this->structured());
        });

        app(CustomerIssueIntelligenceEngine::class)->analyze($review->refresh());

        $context = $captured['context'];
        $this->assertSame(GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE, GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE);
        $this->assertLessThanOrEqual(1600, mb_strlen((string) $context['review']['text']));
        $this->assertTrue($context['owner_reply']['exists']);
        $this->assertSame('restaurant', $context['business']['category']);
        $this->assertSame(CustomerIssueCode::all(), $context['taxonomy']);
        $this->assertSame(CustomerRecoveryPlaybookService::BASELINE_VERSION, $context['playbook']['version']);
        $this->assertNotEmpty($context['playbook']['recovery_principles']);
    }

    public function test_playbook_falls_back_to_the_bundled_baseline_without_research(): void
    {
        CustomerRecoveryPlaybook::query()->delete();

        $playbook = app(CustomerRecoveryPlaybookService::class)->current();

        $this->assertTrue($playbook['is_baseline']);
        $this->assertSame(CustomerRecoveryPlaybookService::BASELINE_VERSION, $playbook['version']);
        $this->assertNotEmpty($playbook['guidance']['recovery_principles']);
        $this->assertNotEmpty($playbook['guidance']['policy_thresholds']);
    }

    public function test_playbook_refresh_persists_a_new_version_and_reuses_unchanged_sources(): void
    {
        config()->set('services.greplio.customer_recovery.research.sources', [[
            'title' => 'Trusted research',
            'url' => 'https://research.example.com/service-recovery',
            'source_type' => 'customer_experience_research',
        ]]);
        Http::fake([
            'https://research.example.com/*' => Http::response('<html><body><p>Recover the customer quickly.</p></body></html>', 200),
        ]);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->once()
                ->withArgs(fn (string $task, array $input, array $options): bool => $task === GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK && $options['structured'] === true)
                ->andReturn($this->playbookResult());
        });

        $service = app(CustomerRecoveryPlaybookService::class);
        $first = $service->refresh();

        $this->assertSame('refreshed', $first['status']);
        $this->assertSame(1, $first['ai_calls']);
        $this->assertSame(1, CustomerRecoveryPlaybook::query()->count());

        $active = CustomerRecoveryPlaybook::query()->firstOrFail();
        $this->assertSame(CustomerRecoveryPlaybook::STATUS_ACTIVE, $active->status);
        $this->assertNotEmpty($active->sources);
        $this->assertSame('Recover the customer first.', $active->guidance['recovery_principles'][0]);

        // Same sources, same digest: no second AI call, no new version.
        $second = $service->refresh();
        $this->assertSame('unchanged', $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame(1, CustomerRecoveryPlaybook::query()->count());
    }

    public function test_playbook_dry_run_never_persists(): void
    {
        CustomerRecoveryPlaybook::query()->delete();

        config()->set('services.greplio.customer_recovery.research.sources', []);
        config()->set('services.greplio.customer_recovery.research.serp_enabled', false);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturn($this->playbookResult());
        });

        $result = app(CustomerRecoveryPlaybookService::class)->refresh(dryRun: true);

        $this->assertSame('dry_run', $result['status']);
        // A dry run may extract a preview, but it must never persist a version.
        $this->assertSame(1, $result['ai_calls']);
        $this->assertSame(0, CustomerRecoveryPlaybook::query()->count());
    }

    public function test_shadow_command_writes_a_comparison_artifact_without_mutating_alerts(): void
    {
        [$tenant, $location, $review] = $this->scenario();

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => 'review_intelligence',
            'severity' => 'high',
            'risk_level' => 'high',
            'risk_score' => 70,
            'summary' => 'Generic existing alert summary.',
        ]);

        $this->mockRouter($this->structured());

        $output = storage_path('app/greplio/customer-issue-intelligence-test');
        $alertsBefore = ReviewRiskAlert::query()->count();

        $this->artisan('greplio:customer-issue-intelligence:shadow', [
            '--tenant-id' => $tenant->id,
            '--alert-limit' => 5,
            '--ordinary-limit' => 2,
            '--challenge-limit' => 0,
            '--output' => $output,
        ])->assertExitCode(0);

        $this->assertFileExists($output.'/step26a-shadow-latest.json');
        $this->assertFileExists($output.'/step26a-shadow-latest.md');

        $payload = json_decode((string) file_get_contents($output.'/step26a-shadow-latest.json'), true);
        $this->assertSame('STEP26A_CUSTOMER_ISSUE_INTELLIGENCE_VNEXT', $payload['step']);
        $this->assertNotEmpty($payload['cases']);
        $this->assertArrayHasKey('current', $payload['cases'][0]);
        $this->assertArrayHasKey('vnext', $payload['cases'][0]);
        $this->assertArrayHasKey('recurrence', $payload['cases'][0]);

        // Production alerts are untouched.
        $this->assertSame('Generic existing alert summary.', $alert->refresh()->summary);
        $this->assertSame($alertsBefore, ReviewRiskAlert::query()->count());

        @unlink($output.'/step26a-shadow-latest.json');
        @unlink($output.'/step26a-shadow-latest.md');
    }

    public function test_engine_task_routing_is_configuration_driven(): void
    {
        $this->assertContains(GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE, GreplioAiTask::supported());
        $this->assertContains(GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK, GreplioAiTask::supported());

        // No provider/model is hardcoded for the task: routing falls back to the
        // AI manager default provider, which resolves its model from config.
        $this->assertNull(config('services.greplio.ai_manager.tasks.customer_issue_intelligence.provider'));
        $this->assertNull(config('services.greplio.ai_manager.tasks.customer_issue_intelligence.model'));
        $this->assertNotEmpty(config('services.greplio.ai_manager.tasks.customer_issue_intelligence.max_output_tokens'));
        $this->assertSame('deepseek', config('services.greplio.ai_manager.provider'));
        $this->assertNotEmpty(config('services.greplio.ai_manager.providers.deepseek.model'));
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: Location, 2: Review}
     */
    private function scenario(int $rating = 1, string $text = 'We waited over an hour for our food and nobody checked on us.'): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'city' => 'Chicago',
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $text,
            'reviewer_name' => 'Dana D',
            'reviewed_at' => now()->subDays(2),
        ]);

        return [$tenant, $location, $review];
    }

    private function priorAnalysis(Tenant $tenant, Location $location, string $code, $analyzedAt): CustomerIssueAnalysis
    {
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'reviewed_at' => $analyzedAt,
        ]);

        return CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'primary_issue_code' => $code,
            'issue_codes' => [$code],
            'analyzed_at' => $analyzedAt,
            'review_occurred_at' => $analyzedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function structured(array $overrides = []): array
    {
        return array_merge([
            'needs_business_action' => true,
            'priority' => 'NEEDS_ATTENTION',
            'primary_issue' => 'Long wait',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME],
            'what_happened' => 'A guest waited far longer than expected.',
            'recommended_next_step' => 'Check the kitchen ticket times for that shift.',
            'reply_timing' => 'CHECK_THEN_REPLY',
            'customer_recovery_goal' => 'Show the guest the wait is being fixed.',
            'things_to_check' => ['Kitchen ticket times'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function mockRouter(array $structured): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured): void {
            $mock->shouldReceive('run')->andReturn(new GreplioAiResult(
                task: GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE,
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: json_encode($structured) ?: '{}',
                structured: $structured,
                requestId: 'test-request',
                inputTokens: 1200,
                outputTokens: 300,
                reasoningTokens: 100,
                latencyMs: 4200.0,
                finishReason: 'stop',
            ));
        });
    }

    private function playbookResult(): GreplioAiResult
    {
        $guidance = [
            'recovery_principles' => ['Recover the customer first.'],
            'escalation_ladder' => [['trigger' => 'repeated issue', 'response' => 'Manager reviews the shift.']],
            'policy_thresholds' => ['Only credible policy violations need a reportability review.'],
            'reply_guidance' => ['Reply in the language of the review.'],
        ];

        return new GreplioAiResult(
            task: GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK,
            provider: 'deepseek',
            model: 'deepseek-v4-pro',
            protocol: 'responses',
            content: json_encode($guidance) ?: '{}',
            structured: $guidance,
            latencyMs: 3000.0,
        );
    }
}
