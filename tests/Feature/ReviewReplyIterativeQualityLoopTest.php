<?php

namespace Tests\Feature;

use App\Services\Greplio\Forensics\ReviewReplyVNextBenchmarkService;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyPromptBuilder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Step 25B.2 — bounded iterative quality loop.
 *
 * GENERATOR → QUALITY DIRECTOR → READY or REVISE, until READY or the configured
 * generation limit. No numeric quality score exists anywhere, the limit is never
 * hardcoded, and reaching the limit triggers a final quality-director selection
 * instead of NEEDS_HUMAN. All HTTP is faked; no real provider call is made.
 */
class ReviewReplyIterativeQualityLoopTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', []);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-pro',
            'timeout' => 180,
            'connect_timeout' => 10,
            'max_attempts' => 2,
        ]);
    }

    public function test_ready_on_the_first_generation_stops_the_loop(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Reply one, specific to the review.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $record = $this->benchmark();

        $this->assertSame('READY', $record['outcome']);
        $this->assertSame(1, $record['ready_on_attempt']);
        $this->assertSame(1, $record['generation_attempts']);
        $this->assertSame(1, $record['selected_candidate_number']);
        $this->assertFalse($record['final_selector_required']);
        $this->assertNull($record['final_selection']);
        $this->assertSame(2, $record['ai_calls']);
        $this->assertSame(['READY'], array_column($record['judge_decisions'], 'decision'));
        Http::assertSentCount(2);
    }

    public function test_revise_generates_a_complete_improved_reply_using_the_critique(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Generic first reply.', 1))
            ->push($this->judgeResponse('REVISE', 1, ['The reply ignores the cocktail and skyline details.']))
            ->push($this->generatorResponse('Better second reply naming the cocktails and the skyline.', 2))
            ->push($this->judgeResponse('READY', 2))]);

        $record = $this->benchmark();

        $this->assertSame('READY', $record['outcome']);
        $this->assertSame(2, $record['ready_on_attempt']);
        $this->assertSame(2, $record['generation_attempts']);
        $this->assertSame(2, $record['selected_candidate_number']);
        $this->assertSame(['REVISE', 'READY'], array_column($record['judge_decisions'], 'decision'));
        $this->assertSame(4, $record['ai_calls']);
        $this->assertSame('Better second reply naming the cocktails and the skyline.', $record['final_reply']);

        Http::assertSent(function (Request $request): bool {
            $contents = implode("\n", array_map(
                fn (array $message): string => (string) ($message['content'] ?? ''),
                (array) ($request->data()['input'] ?? []),
            ));

            return str_contains($contents, 'Generic first reply.')
                && str_contains($contents, 'The reply ignores the cocktail and skyline details.')
                && str_contains($contents, 'Use the cocktail and skyline details');
        });
    }

    public function test_generation_limit_runs_the_final_selector_and_never_returns_needs_human(): void
    {
        config()->set('services.greplio.ai_manager.tasks', [
            'review_reply' => ['max_generations' => 3],
        ]);

        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Candidate one.', 1))
            ->push($this->judgeResponse('REVISE', 1, ['Too generic.']))
            ->push($this->generatorResponse('Candidate two.', 2))
            ->push($this->judgeResponse('REVISE', 2, ['Still generic.']))
            ->push($this->generatorResponse('Candidate three is specific and warm.', 3))
            ->push($this->judgeResponse('REVISE', 3, ['Minor closing weakness.']))
            ->push($this->selectorResponse(3))]);

        $record = $this->benchmark();

        $this->assertSame('FINAL_SELECTOR', $record['outcome']);
        $this->assertTrue($record['final_selector_required']);
        $this->assertNull($record['ready_on_attempt']);
        $this->assertSame(3, $record['generation_attempts']);
        $this->assertSame(3, $record['selected_candidate_number']);
        $this->assertSame(3, $record['final_selection']['best_candidate_id']);
        $this->assertSame('Best balance of specificity and warmth.', $record['final_selection']['why_this_is_best']);
        $this->assertSame(7, $record['ai_calls']);
        $this->assertSame(['REVISE', 'REVISE', 'REVISE'], array_column($record['judge_decisions'], 'decision'));
        $this->assertNotContains('NEEDS_HUMAN', array_column($record['judge_decisions'], 'decision'));
        $this->assertStringNotContainsString('NEEDS_HUMAN', json_encode($record));
    }

    public function test_generation_limit_comes_from_configuration_and_is_not_hardcoded(): void
    {
        $service = app(ReviewReplyVNextBenchmarkService::class);

        $this->assertSame(5, $service->maxGenerations());

        config()->set('services.greplio.ai_manager.tasks', [
            'review_reply' => ['max_generations' => 3],
        ]);

        $this->assertSame(3, $service->maxGenerations());
    }

    public function test_no_numeric_quality_score_is_produced_anywhere(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Reply one.', 1))
            ->push($this->judgeResponse('REVISE', 1, ['Needs a warmer closing.']))
            ->push($this->generatorResponse('Reply two.', 2))
            ->push($this->judgeResponse('READY', 2))]);

        $record = $this->benchmark();
        $encoded = (string) json_encode($record);

        $this->assertStringNotContainsString('"score"', $encoded);
        $this->assertStringNotContainsString('score_', $encoded);
        $this->assertStringNotContainsString('APPROVE', $encoded);
        $this->assertStringNotContainsString('AUTO_APPROVE', $encoded);

        foreach ($record['judge_decisions'] as $decision) {
            $this->assertContains($decision['decision'], ['READY', 'REVISE']);
        }
    }

    public function test_prompts_encode_the_product_contract(): void
    {
        $prompts = new ReviewReplyPromptBuilder;
        $generator = $prompts->generatorSystemPrompt();
        $judge = $prompts->judgeSystemPrompt();

        $this->assertStringContainsString('best human reply a thoughtful owner or manager would want to publish', $generator);
        $this->assertStringContainsString('a generic reply is normally a quality failure', $generator);
        $this->assertStringContainsString('most meaningful one to three details', $generator);
        $this->assertStringContainsString('Never map a CTA mechanically from the star rating', $generator);
        $this->assertStringContainsString('Do not reuse their openings, closings, apologies or CTA wording', $generator);
        $this->assertStringContainsString('strongest safe, useful reply', $generator);

        $this->assertStringContainsString('a generic reply is normally a quality failure', $judge);
        $this->assertStringContainsString('never on whether it matches the star rating', $judge);
        $this->assertStringContainsString('Do not mark READY to end the loop', $judge);
        $this->assertStringContainsString('no unsupported admissions', $judge);

        foreach ([
            'human_and_natural',
            'specific_to_review',
            'important_details_used',
            'customer_relationship',
            'retention_or_recovery_strategy',
            'cta_appropriate',
            'business_context_correct',
            'local_relevance_natural',
            'brand_voice',
            'non_repetitive',
            'concise_and_clear',
            'factually_grounded',
            'privacy_safe',
            'review_policy_safe',
            'sensitive_case_handled_well',
        ] as $dimension) {
            $this->assertArrayHasKey($dimension, $prompts->judgeSchema()['properties']);
        }
    }

    public function test_judge_interruption_is_retryable_and_is_not_finalized_by_the_selector(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 1);
        config()->set('services.greplio.ai_manager.providers.deepseek.retry_on_rate_limit', false);

        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Candidate one.', 1))
            ->push(['error' => ['message' => 'rate limited']], 429)]);

        $record = $this->benchmark();

        $this->assertSame(ReviewReplyVNextBenchmarkService::OUTCOME_INTERRUPTED, $record['outcome']);
        $this->assertTrue($record['retryable']);
        $this->assertTrue($record['provider_interrupted']);
        $this->assertFalse($record['final_selector_required']);
        $this->assertNull($record['selected_candidate_number']);
        $this->assertNull($record['final_reply']);
        $this->assertStringContainsString('rate_limit', (string) $record['error']);
        $this->assertSame(1, $record['generation_attempts']);
        $this->assertCount(1, $record['candidates']);
        Http::assertSentCount(2);
    }

    public function test_selector_interruption_is_retryable_instead_of_silently_finalizing(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 1);
        config()->set('services.greplio.ai_manager.tasks', [
            'review_reply' => ['max_generations' => 2],
        ]);

        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Candidate one.', 1))
            ->push($this->judgeResponse('REVISE', 1, ['Too generic.']))
            ->push($this->generatorResponse('Candidate two.', 2))
            ->push($this->judgeResponse('REVISE', 2, ['Still generic.']))
            ->push(['error' => ['message' => 'server error']], 500)]);

        $record = $this->benchmark();

        $this->assertSame(ReviewReplyVNextBenchmarkService::OUTCOME_INTERRUPTED, $record['outcome']);
        $this->assertTrue($record['retryable']);
        $this->assertTrue($record['final_selector_required']);
        $this->assertNull($record['selected_candidate_number']);
        $this->assertNull($record['final_reply']);
        $this->assertStringContainsString('server_error', (string) $record['error']);
        $this->assertSame(2, $record['generation_attempts']);
    }

    public function test_completed_outcomes_are_not_marked_retryable(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Reply one.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $record = $this->benchmark();

        $this->assertSame(ReviewReplyVNextBenchmarkService::OUTCOME_READY, $record['outcome']);
        $this->assertFalse($record['retryable']);
        $this->assertFalse($record['provider_interrupted']);
    }

    /**
     * @return array<string, mixed>
     */
    private function benchmark(): array
    {
        return app(ReviewReplyVNextBenchmarkService::class)->benchmark([
            'review' => [
                'review_id' => 501,
                'location_id' => 10,
                'rating' => 5,
                'review_text' => 'Great cocktails, Jen was very attentive and the skyline view was amazing.',
            ],
            'business' => ['name' => 'RoofTop at Exchange Place', 'city' => 'Jersey City'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function generatorResponse(string $reply, int $candidate): array
    {
        return $this->textResponse(json_encode([
            'review_type' => 'positive',
            'relationship_goal' => 'STRENGTHEN_LOYALTY',
            'cta_strategy' => 'RETURN_VISIT',
            'cta_present' => true,
            'cta_reason' => 'Natural return invitation.',
            'review_highlights' => ['cocktails', 'Jen', 'skyline'],
            'business_facts_used' => ['RoofTop at Exchange Place'],
            'local_relevance_used' => ['Jersey City'],
            'reply' => $reply,
            // Step 45 — the current generator schema requires the explicit
            // sensitive-case flag; the fixture predates that contract.
            'sensitive' => false,
        ], JSON_UNESCAPED_UNICODE), 'resp_gen_'.$candidate);
    }

    /**
     * @param  array<int, string>  $problems
     * @return array<string, mixed>
     */
    private function judgeResponse(string $decision, int $candidate, array $problems = []): array
    {
        $assessment = [
            'decision' => $decision,
            'strengths' => ['Warm tone.'],
            'problems' => $problems,
            'specific_revision_instructions' => $decision === 'READY' ? '' : 'Use the cocktail and skyline details and vary the closing.',
        ];

        foreach ([
            'human_and_natural',
            'specific_to_review',
            'important_details_used',
            'customer_relationship',
            'retention_or_recovery_strategy',
            'cta_appropriate',
            'business_context_correct',
            'brand_voice',
            'non_repetitive',
            'concise_and_clear',
            'factually_grounded',
            'privacy_safe',
            'review_policy_safe',
        ] as $dimension) {
            $assessment[$dimension] = $decision === 'READY' ? 'PASS' : 'NEEDS_WORK';
        }

        $assessment['local_relevance_natural'] = 'PASS';
        $assessment['sensitive_case_handled_well'] = 'NOT_APPLICABLE';
        /*
         * Step 45 — the current judge schema also requires the four dimensions
         * added after this fixture was written; without them the structured
         * response fails validation and every case interrupts.
         */
        foreach ([
            'context_trustworthy',
            'no_untracked_operational_promise',
            'no_unsupported_business_inference',
        ] as $dimension) {
            $assessment[$dimension] = $decision === 'READY' ? 'PASS' : 'NEEDS_WORK';
        }
        $assessment['third_party_handled_well'] = 'NOT_APPLICABLE';

        return $this->textResponse(json_encode($assessment, JSON_UNESCAPED_UNICODE), 'resp_judge_'.$candidate);
    }

    /**
     * @return array<string, mixed>
     */
    private function selectorResponse(int $bestCandidateId): array
    {
        return $this->textResponse(json_encode([
            'best_candidate_id' => $bestCandidateId,
            'why_this_is_best' => 'Best balance of specificity and warmth.',
            'remaining_minor_weaknesses' => 'Closing could be slightly shorter.',
        ], JSON_UNESCAPED_UNICODE), 'resp_selector');
    }

    /**
     * @return array<string, mixed>
     */
    private function textResponse(string $text, string $id): array
    {
        return [
            'id' => $id,
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => $text]],
            ]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ];
    }
}
