<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 25C — the Review Reply Quality Director, extracted from the Step 25B
 * benchmark into the production engine.
 *
 * The director critiques a candidate (READY / REVISE plus strengths, problems
 * and precise revision instructions) on 19 named dimensions, and — only when
 * the configured generation limit is reached without READY — compares every
 * candidate once and selects the best one. It never writes or rewrites prose,
 * and never returns a numeric quality score.
 */
class ReviewReplyQualityDirector
{
    public const DECISION_READY = 'READY';

    public const DECISION_REVISE = 'REVISE';

    /**
     * Quality dimensions the director assesses. Safety-relevant ones are also
     * reported as policy flags when they need work.
     *
     * @var array<int, string>
     */
    public const DIMENSIONS = [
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
        'context_trustworthy',
        'no_untracked_operational_promise',
        'third_party_handled_well',
        'no_unsupported_business_inference',
    ];

    /**
     * @var array<int, string>
     */
    public const POLICY_DIMENSIONS = [
        'factually_grounded',
        'privacy_safe',
        'review_policy_safe',
        'sensitive_case_handled_well',
        'context_trustworthy',
        'no_untracked_operational_promise',
        'third_party_handled_well',
        'no_unsupported_business_inference',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewReplyPromptBuilder $prompts,
        private readonly ReviewReplyAiCallTrace $trace = new ReviewReplyAiCallTrace,
    ) {}

    /**
     * Critiques one candidate. The returned `call` record is appended by the
     * caller, so the director never owns the audit trail.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $candidate
     * @return array{failed: bool, parsed: array<string, mixed>, error: ?string, call: array<string, mixed>}
     */
    public function judge(array $context, array $candidate): array
    {
        $started = microtime(true);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->judgeSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->judgeUserPrompt($context, $candidate),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_quality_director',
                    'schema' => $this->prompts->judgeSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('judge_max_output_tokens', 4000),
                ],
            );

            return [
                'failed' => false,
                'parsed' => $this->trace->stringifyPayload($result->structured ?? $this->trace->decode($result->content)),
                'error' => null,
                'call' => $this->trace->record('quality_director', $result, microtime(true) - $started),
            ];
        } catch (Throwable $exception) {
            return [
                'failed' => true,
                'parsed' => [],
                'error' => $this->trace->errorMessage($exception),
                'call' => $this->trace->failed('quality_director', $exception, microtime(true) - $started),
            ];
        }
    }

    /**
     * Final quality-director selection over every candidate. Compares; never
     * rewrites.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{failed: bool, parsed: array<string, mixed>, error: ?string, call: array<string, mixed>}
     */
    public function selectBestCandidate(array $context, array $candidates): array
    {
        $started = microtime(true);

        $payload = array_map(fn (array $candidate): array => [
            'candidate_id' => $candidate['candidate_id'],
            'reply' => $candidate['reply'],
            'structured_metadata' => $candidate['structured'],
            'quality_director_assessment' => $candidate['judge'],
        ], $candidates);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->selectorSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->selectorUserPrompt($context, $payload),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_final_selector',
                    'schema' => $this->prompts->selectorSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('selector_max_output_tokens', 1500),
                ],
            );

            return [
                'failed' => false,
                'parsed' => $this->trace->decodeStructured($result),
                'error' => null,
                'call' => $this->trace->record('final_selector', $result, microtime(true) - $started),
            ];
        } catch (Throwable $exception) {
            return [
                'failed' => true,
                'parsed' => [],
                'error' => $this->trace->errorMessage($exception),
                'call' => $this->trace->failed('final_selector', $exception, microtime(true) - $started),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $assessment
     */
    public function isReady(array $assessment): bool
    {
        return $this->decision($assessment) === self::DECISION_READY;
    }

    /**
     * @param  array<string, mixed>  $assessment
     */
    public function decision(array $assessment): ?string
    {
        $decision = strtoupper(trim((string) ($assessment['decision'] ?? '')));

        return $decision === '' ? null : $decision;
    }

    /**
     * @param  array<string, mixed>  $assessment
     * @return array<string, string>
     */
    public function dimensionAssessment(array $assessment): array
    {
        $out = [];

        foreach (self::DIMENSIONS as $dimension) {
            if (array_key_exists($dimension, $assessment)) {
                $out[$dimension] = strtoupper((string) $assessment[$dimension]);
            }
        }

        return $out;
    }

    /**
     * Safety-relevant dimensions that still need work on the selected candidate.
     *
     * @param  array<string, mixed>  $assessment
     * @return array<int, string>
     */
    public function policyFlags(array $assessment): array
    {
        $flags = [];

        foreach (self::POLICY_DIMENSIONS as $dimension) {
            if (strtoupper((string) ($assessment[$dimension] ?? '')) === 'NEEDS_WORK') {
                $flags[] = $dimension;
            }
        }

        return $flags;
    }

    /**
     * Task-level provider runtime settings live in configuration, never in code.
     */
    public function budget(string $key, int $default): int
    {
        return max(1, (int) config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.".{$key}", $default));
    }

    public function reasoningEffort(): string
    {
        $effort = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.'.reasoning_effort', 'low');

        return filled($effort) ? (string) $effort : 'low';
    }
}
