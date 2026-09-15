<?php

namespace App\Services\Greplio\Forensics;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 25B.2 — bounded iterative quality loop for the vNext review-reply engine.
 *
 * GENERATOR → QUALITY DIRECTOR → READY or REVISE, repeated until the director
 * says READY or the configured generation limit is reached. There is no numeric
 * quality score: the director returns a decision, the dimension assessment, the
 * strengths, the problems and precise revision instructions.
 *
 * When the limit is reached without READY, one FINAL QUALITY DIRECTOR selection
 * compares every candidate and picks the best one. The selector never writes or
 * merges prose. Every candidate and every judge decision is kept.
 *
 * Generation and judging run through the configured Greplio AI router (task:
 * review_reply) with no silent provider fallback, and nothing is written to
 * production review or draft rows.
 */
final class ReviewReplyVNextBenchmarkService
{
    /** DeepSeek Flash-like list-price estimate used only for benchmark costing. */
    public const DEFAULT_INPUT_PRICE_PER_MILLION = 0.28;

    public const DEFAULT_OUTPUT_PRICE_PER_MILLION = 0.42;

    public const OUTCOME_READY = 'READY';

    public const OUTCOME_FINAL_SELECTOR = 'FINAL_SELECTOR';

    public const OUTCOME_GENERATION_FAILED = 'GENERATION_FAILED';

    /**
     * Infrastructure interruption (provider 402/429/timeout/empty response or
     * transient API error). The record is retryable and is never finalized by
     * the quality selector: the final selector is a quality fallback, not an
     * infrastructure fallback.
     */
    public const OUTCOME_INTERRUPTED = 'INTERRUPTED';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewReplyVNextPromptBuilder $prompts = new ReviewReplyVNextPromptBuilder,
    ) {}

    /**
     * Configured generation bound (GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS).
     */
    public function maxGenerations(): int
    {
        return max(1, (int) config(
            'services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.'.max_generations',
            5,
        ));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function benchmark(
        array $context,
        float $inputPricePerMillion = self::DEFAULT_INPUT_PRICE_PER_MILLION,
        float $outputPricePerMillion = self::DEFAULT_OUTPUT_PRICE_PER_MILLION,
    ): array {
        $calls = [];
        $candidates = [];
        $maxGenerations = $this->maxGenerations();
        $previousReply = null;
        $revisionInstructions = null;
        $previousProblems = [];
        $readyOnAttempt = null;
        $failure = null;
        $interrupted = false;

        for ($attempt = 1; $attempt <= $maxGenerations; $attempt++) {
            $generation = $this->generate($context, $calls, $previousReply, $revisionInstructions, $previousProblems);

            if ($generation['failed']) {
                $candidates[] = $this->candidateRecord($attempt, $generation, null);
                $failure = $generation['error'];
                $interrupted = true;

                break;
            }

            $judgement = $this->judge($context, $generation['parsed'], $calls);
            $candidates[] = $this->candidateRecord($attempt, $generation, $judgement);

            if ($judgement['failed']) {
                // The quality loop was interrupted mid-flight: keep the
                // candidate as evidence, mark the record retryable and never
                // let the selector finalize an unfinished loop.
                $failure = $judgement['error'];
                $interrupted = true;

                break;
            }

            if ($this->isReady($judgement['parsed'])) {
                $readyOnAttempt = $attempt;

                break;
            }

            $previousReply = (string) ($generation['parsed']['reply'] ?? '');
            $revisionInstructions = (string) ($judgement['parsed']['specific_revision_instructions'] ?? '');
            $previousProblems = array_values(array_map('strval', (array) ($judgement['parsed']['problems'] ?? [])));
        }

        $selectable = array_values(array_filter($candidates, fn (array $candidate): bool => filled($candidate['reply'])));
        $selection = null;
        $selectedCandidateId = $readyOnAttempt;
        $selectorRequired = false;
        $selectedCandidate = null;

        if (! $interrupted && $readyOnAttempt === null && $selectable !== []) {
            // The generation/revision process has completed without READY, so
            // the quality fallback applies: compare every candidate once.
            $selectorRequired = true;
            $selection = $this->selectBestCandidate($context, $selectable, $calls);

            if ($selection['failed']) {
                // Selector infrastructure failure: retryable, not final.
                $interrupted = true;
                $failure = $selection['error'];
                $selection = null;
            } else {
                $selectedCandidateId = $this->selectedCandidateId($selection['parsed'] ?? [], $selectable);
            }
        }

        if (! $interrupted && $selectedCandidateId !== null) {
            $selectedCandidate = $this->candidateById($candidates, $selectedCandidateId);
        }

        $outcome = match (true) {
            $readyOnAttempt !== null => self::OUTCOME_READY,
            $interrupted => self::OUTCOME_INTERRUPTED,
            $selectedCandidate !== null => self::OUTCOME_FINAL_SELECTOR,
            default => self::OUTCOME_GENERATION_FAILED,
        };

        return $this->result(
            context: $context,
            calls: $calls,
            candidates: $candidates,
            selectedCandidate: $selectedCandidate,
            readyOnAttempt: $readyOnAttempt,
            selectorRequired: $selectorRequired,
            selection: $selection['parsed'] ?? null,
            outcome: $outcome,
            error: $failure,
            retryable: $interrupted,
            inputPricePerMillion: $inputPricePerMillion,
            outputPricePerMillion: $outputPricePerMillion,
            maxGenerations: $maxGenerations,
        );
    }

    /**
     * Blind A/B comparison. $replyA/$replyB are randomized by the caller; the
     * judge never learns which one is the current production reply.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    public function blindCompare(array $context, string $replyA, string $replyB, array &$calls): array
    {
        $started = microtime(true);

        try {
            $blindOptions = [
                'structured' => true,
                'schema_name' => 'vnext_blind_ab',
                'schema' => $this->prompts->blindSchema(),
                'max_output_tokens' => $this->blindBudget('max_output_tokens', 1200),
            ];

            if (($effort = $this->blindReasoningEffort()) !== null) {
                $blindOptions['reasoning_effort'] = $effort;
            }

            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY_BLIND_JUDGE,
                [
                    'system' => $this->prompts->blindSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->blindUserPrompt($context, $replyA, $replyB),
                    ]],
                ],
                $blindOptions,
            );

            $calls[] = $this->callRecord('blind_ab', $result, microtime(true) - $started, null);

            return [
                'failed' => false,
                'parsed' => $this->stringifyPayload($result->structured ?? $this->decode($result->content)),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('blind_ab', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function generate(
        array $context,
        array &$calls,
        ?string $previousReply = null,
        ?string $revisionInstructions = null,
        array $previousProblems = [],
    ): array {
        $started = microtime(true);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->generatorSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->generatorUserPrompt($context, $previousReply, $revisionInstructions, $previousProblems),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_generated_reply',
                    'schema' => $this->prompts->generatorSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('max_output_tokens', 3000),
                ],
            );

            $calls[] = $this->callRecord('generator', $result, microtime(true) - $started, null);
            $parsed = $result->structured ?? $this->decode($result->content);

            if (blank($parsed['reply'] ?? null)) {
                return ['failed' => true, 'parsed' => $parsed, 'error' => 'generator_returned_empty_reply'];
            }

            return ['failed' => false, 'parsed' => $parsed, 'error' => null];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('generator', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $candidate
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function judge(array $context, array $candidate, array &$calls): array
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

            $calls[] = $this->callRecord('quality_director', $result, microtime(true) - $started, null);

            return [
                'failed' => false,
                'parsed' => $this->stringifyPayload($result->structured ?? $this->decode($result->content)),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('quality_director', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * Final quality director selection. Compares candidates; never rewrites.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function selectBestCandidate(array $context, array $candidates, array &$calls): array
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

            $calls[] = $this->callRecord('final_selector', $result, microtime(true) - $started, null);

            return [
                'failed' => false,
                'parsed' => $result->structured ?? $this->decode($result->content),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('final_selector', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $assessment
     */
    private function isReady(array $assessment): bool
    {
        return strtoupper((string) ($assessment['decision'] ?? 'REVISE')) === 'READY';
    }

    /**
     * @param  array<string, mixed>  $selection
     * @param  array<int, array<string, mixed>>  $candidates
     */
    private function selectedCandidateId(array $selection, array $candidates): ?int
    {
        $requested = $selection['best_candidate_id'] ?? null;

        if (! is_numeric($requested)) {
            return null;
        }

        $requested = (int) $requested;

        foreach ($candidates as $candidate) {
            if ((int) $candidate['candidate_id'] === $requested) {
                return $requested;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function candidateById(array $candidates, ?int $candidateId): ?array
    {
        if ($candidateId === null) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ((int) $candidate['candidate_id'] === $candidateId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $generation
     * @param  array<string, mixed>|null  $judgement
     * @return array<string, mixed>
     */
    private function candidateRecord(int $attempt, array $generation, ?array $judgement): array
    {
        return [
            'candidate_id' => $attempt,
            'reply' => $generation['parsed']['reply'] ?? null,
            'structured' => $generation['parsed'] ?? null,
            'judge' => $judgement['parsed'] ?? null,
            'decision' => $judgement === null ? null : (($judgement['parsed']['decision'] ?? null) ?: null),
            'generation_error' => $generation['error'] ?? null,
            'judge_error' => $judgement['error'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>|null  $selectedCandidate
     * @param  array<string, mixed>|null  $selection
     * @return array<string, mixed>
     */
    private function result(
        array $context,
        array $calls,
        array $candidates,
        ?array $selectedCandidate,
        ?int $readyOnAttempt,
        bool $selectorRequired,
        ?array $selection,
        string $outcome,
        ?string $error,
        bool $retryable,
        float $inputPricePerMillion,
        float $outputPricePerMillion,
        int $maxGenerations,
    ): array {
        $inputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['input_tokens'] ?? 0), $calls));
        $outputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['output_tokens'] ?? 0), $calls));
        $reasoningTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['reasoning_tokens'] ?? 0), $calls));
        $latency = (float) array_sum(array_map(fn (array $call): float => (float) ($call['latency_ms'] ?? 0), $calls));
        $cost = ($inputTokens / 1_000_000 * $inputPricePerMillion) + ($outputTokens / 1_000_000 * $outputPricePerMillion);
        $assessment = is_array($selectedCandidate['judge'] ?? null) ? $selectedCandidate['judge'] : [];

        return [
            'review_id' => $context['review']['review_id'] ?? null,
            'location_id' => $context['review']['location_id'] ?? null,
            'rating' => $context['review']['rating'] ?? null,
            'review_text_present' => filled($context['review']['review_text'] ?? null),
            'outcome' => $outcome,
            'retryable' => $retryable,
            'direct_contact' => $context['business']['direct_contact'] ?? null,
            'provider_interrupted' => $retryable,
            'vnext' => $selectedCandidate['structured'] ?? null,
            'final_reply' => $selectedCandidate['reply'] ?? null,
            'generation_attempts' => count($candidates),
            'max_generation_attempts' => $maxGenerations,
            'ready_on_attempt' => $readyOnAttempt,
            'final_selector_required' => $selectorRequired,
            'selected_candidate_number' => $selectedCandidate['candidate_id'] ?? null,
            'final_selection' => $selection,
            'candidates' => $candidates,
            'judge_decisions' => array_values(array_map(
                fn (array $candidate): array => [
                    'candidate_id' => $candidate['candidate_id'],
                    'decision' => $candidate['decision'],
                    'problems' => is_array($candidate['judge']) ? ($candidate['judge']['problems'] ?? []) : [],
                    'specific_revision_instructions' => is_array($candidate['judge']) ? ($candidate['judge']['specific_revision_instructions'] ?? null) : null,
                ],
                array_values(array_filter($candidates, fn (array $candidate): bool => is_array($candidate['judge']))),
            )),
            'dimension_assessment' => $this->dimensionAssessment($assessment),
            'policy_flags' => $this->policyFlags($assessment),
            'error' => $error,
            'calls' => $calls,
            'ai_calls' => count($calls),
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoningTokens,
            'latency_ms' => round($latency, 1),
            'estimated_cost_usd' => round($cost, 6),
        ];
    }

    /**
     * @param  array<string, mixed>  $assessment
     * @return array<string, string>
     */
    private function dimensionAssessment(array $assessment): array
    {
        $dimensions = [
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

        $out = [];

        foreach ($dimensions as $dimension) {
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
    private function policyFlags(array $assessment): array
    {
        $flags = [];

        foreach ([
            'factually_grounded',
            'privacy_safe',
            'review_policy_safe',
            'sensitive_case_handled_well',
            'context_trustworthy',
            'no_untracked_operational_promise',
            'third_party_handled_well',
            'no_unsupported_business_inference',
        ] as $dimension) {
            if (strtoupper((string) ($assessment[$dimension] ?? '')) === 'NEEDS_WORK') {
                $flags[] = $dimension;
            }
        }

        return $flags;
    }

    /**
     * Task-level provider runtime settings live in configuration, never in code.
     */
    private function budget(string $key, int $default): int
    {
        return max(1, (int) config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.".{$key}", $default));
    }

    private function blindBudget(string $key, int $default): int
    {
        return max(1, (int) config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY_BLIND_JUDGE.".{$key}", $default));
    }

    /**
     * Null means "do not send reasoning.effort at all" — some providers/models
     * reject the parameter, and the blind judge must stay provider-agnostic.
     */
    private function blindReasoningEffort(): ?string
    {
        $effort = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY_BLIND_JUDGE.'.reasoning_effort');

        return filled($effort) ? (string) $effort : null;
    }

    private function reasoningEffort(): string
    {
        $effort = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.'.reasoning_effort', 'low');

        return filled($effort) ? (string) $effort : 'low';
    }

    /**
     * @return array<string, mixed>
     */
    private function callRecord(string $stage, GreplioAiResult $result, float $latencySeconds, ?string $error): array
    {
        return [
            'stage' => $stage,
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'request_id' => $result->requestId,
            'latency_ms' => round($result->latencyMs ?? ($latencySeconds * 1000), 1),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'finish_reason' => $result->finishReason,
            'error' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedCallRecord(string $stage, Throwable $exception, float $latencySeconds): array
    {
        return [
            'stage' => $stage,
            'provider' => 'deepseek',
            'model' => (string) config('services.greplio.ai_manager.providers.deepseek.model'),
            'protocol' => (string) config('services.greplio.ai_manager.providers.deepseek.protocol'),
            'request_id' => null,
            'latency_ms' => round($latencySeconds * 1000, 1),
            'input_tokens' => null,
            'output_tokens' => null,
            'reasoning_tokens' => null,
            'finish_reason' => null,
            'error' => $this->errorMessage($exception),
        ];
    }

    private function errorMessage(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return $exception->errorCategory.': '.$exception->getMessage();
        }

        return $exception::class.': '.$exception->getMessage();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $content): array
    {
        $decoded = json_decode(trim($content), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function stringifyPayload(?array $payload): array
    {
        $payload = is_array($payload) ? $payload : [];

        foreach ($payload as $key => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $payload[$key] = array_map(
                    fn ($item): string => is_scalar($item) ? strtoupper((string) $item) : (string) json_encode($item),
                    $value,
                );

                continue;
            }

            if (is_bool($value)) {
                $payload[$key] = $value ? 'YES' : 'NO';
            }
        }

        return $payload;
    }
}
