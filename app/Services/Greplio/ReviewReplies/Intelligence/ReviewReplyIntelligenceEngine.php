<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 25C — the ONE canonical review-reply intelligence engine.
 *
 * Extracted unchanged (Step 25B.2 semantics) from the forensic benchmark into
 * the production ReviewReplies / Intelligence domain:
 *
 * GENERATOR → QUALITY DIRECTOR → READY or REVISE, repeated until the director
 * says READY or the configured generation limit is reached. There is no numeric
 * quality score: the director returns a decision, the 19-dimension assessment,
 * the strengths, the problems and precise revision instructions.
 *
 * When the limit is reached without READY, one FINAL QUALITY DIRECTOR selection
 * compares every candidate and picks the best one. The selector never writes or
 * merges prose. Every candidate and every judge decision is kept.
 *
 * Generation and judging run through the configured Greplio AI router (task:
 * review_reply) with no silent provider fallback. The engine writes nothing to
 * the database: the production draft service persists the reply and the
 * provenance, the forensic benchmark persists the benchmark record.
 */
final class ReviewReplyIntelligenceEngine
{
    public const ENGINE = 'review_reply_intelligence';

    public const ENGINE_VERSION = 'vnext-step25c-v1';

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

    /** DeepSeek Flash-like list-price estimate used only for costing. */
    public const DEFAULT_INPUT_PRICE_PER_MILLION = 0.28;

    public const DEFAULT_OUTPUT_PRICE_PER_MILLION = 0.42;

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewReplyPromptBuilder $prompts,
        private readonly ReviewReplyQualityDirector $director,
        private readonly ReviewReplyAiCallTrace $trace = new ReviewReplyAiCallTrace,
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
     */
    public function run(
        array $context,
        float $inputPricePerMillion = self::DEFAULT_INPUT_PRICE_PER_MILLION,
        float $outputPricePerMillion = self::DEFAULT_OUTPUT_PRICE_PER_MILLION,
    ): ReviewReplyIntelligenceOutcome {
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

            if ($this->director->isReady($judgement['parsed'])) {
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
                $selectedCandidateId = $this->selectedCandidateId($selection['parsed'], $selectable);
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
     * judge never learns which one is the current production reply. This is a
     * benchmark-only capability and is not used by production generation.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    public function blindCompare(array $context, string $replyA, string $replyB, array &$calls): array
    {
        $started = microtime(true);

        try {
            $options = [
                'structured' => true,
                'schema_name' => 'vnext_blind_ab',
                'schema' => $this->prompts->blindSchema(),
                'max_output_tokens' => max(1, (int) config(
                    'services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY_BLIND_JUDGE.'.max_output_tokens',
                    1200,
                )),
            ];

            $effort = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY_BLIND_JUDGE.'.reasoning_effort');

            if (filled($effort)) {
                $options['reasoning_effort'] = (string) $effort;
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
                $options,
            );

            $calls[] = $this->trace->record('blind_ab', $result, microtime(true) - $started);

            return [
                'failed' => false,
                'parsed' => $this->trace->stringifyPayload($this->trace->decodeStructured($result)),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->trace->failed('blind_ab', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->trace->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array{failed: bool, parsed: array<string, mixed>, error: ?string}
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
                    'reasoning_effort' => $this->director->reasoningEffort(),
                    'max_output_tokens' => $this->director->budget('max_output_tokens', 3000),
                ],
            );

            $calls[] = $this->trace->record('generator', $result, microtime(true) - $started);
            $parsed = $this->trace->decodeStructured($result);

            if (blank($parsed['reply'] ?? null)) {
                return ['failed' => true, 'parsed' => $parsed, 'error' => 'generator_returned_empty_reply'];
            }

            return ['failed' => false, 'parsed' => $parsed, 'error' => null];
        } catch (Throwable $exception) {
            $calls[] = $this->trace->failed('generator', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->trace->errorMessage($exception)];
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
        $judgement = $this->director->judge($context, $candidate);
        $calls[] = $judgement['call'];

        return $judgement;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, array<string, mixed>>  $calls
     * @return array{failed: bool, parsed: array<string, mixed>, error: ?string}
     */
    private function selectBestCandidate(array $context, array $candidates, array &$calls): array
    {
        $selection = $this->director->selectBestCandidate($context, $candidates);
        $calls[] = $selection['call'];

        return [
            'failed' => $selection['failed'],
            'parsed' => $selection['parsed'],
            'error' => $selection['error'],
        ];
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
    ): ReviewReplyIntelligenceOutcome {
        $inputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['input_tokens'] ?? 0), $calls));
        $outputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['output_tokens'] ?? 0), $calls));
        $reasoningTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['reasoning_tokens'] ?? 0), $calls));
        $latency = (float) array_sum(array_map(fn (array $call): float => (float) ($call['latency_ms'] ?? 0), $calls));
        $cost = ($inputTokens / 1_000_000 * $inputPricePerMillion) + ($outputTokens / 1_000_000 * $outputPricePerMillion);
        $assessment = is_array($selectedCandidate['judge'] ?? null) ? $selectedCandidate['judge'] : [];
        $lastCall = $calls === [] ? [] : $calls[array_key_last($calls)];

        return new ReviewReplyIntelligenceOutcome(
            outcome: $outcome,
            retryable: $retryable,
            error: $error,
            candidates: $candidates,
            calls: $calls,
            finalSelection: $selection,
            readyOnAttempt: $readyOnAttempt,
            selectorRequired: $selectorRequired,
            selectedCandidateNumber: $selectedCandidate['candidate_id'] ?? null,
            structured: is_array($selectedCandidate['structured'] ?? null) ? $selectedCandidate['structured'] : null,
            reply: $selectedCandidate['reply'] ?? null,
            dimensionAssessment: $this->director->dimensionAssessment($assessment),
            policyFlags: $this->director->policyFlags($assessment),
            directorDecision: $this->director->decision($assessment),
            judgeDecisions: array_values(array_map(
                fn (array $candidate): array => [
                    'candidate_id' => $candidate['candidate_id'],
                    'decision' => $candidate['decision'],
                    'problems' => is_array($candidate['judge']) ? ($candidate['judge']['problems'] ?? []) : [],
                    'specific_revision_instructions' => is_array($candidate['judge']) ? ($candidate['judge']['specific_revision_instructions'] ?? null) : null,
                ],
                array_values(array_filter($candidates, fn (array $candidate): bool => is_array($candidate['judge']))),
            )),
            directContact: $context['business']['direct_contact'] ?? null,
            contextWarnings: array_values(array_map('strval', (array) data_get($context, 'context_trust.warnings', []))),
            contextSummary: [
                'review_id' => $context['review']['review_id'] ?? null,
                'location_id' => $context['review']['location_id'] ?? null,
                'rating' => $context['review']['rating'] ?? null,
                'review_text_present' => filled($context['review']['review_text'] ?? null),
            ],
            generationAttempts: count($candidates),
            maxGenerationAttempts: $maxGenerations,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            reasoningTokens: $reasoningTokens,
            latencyMs: round($latency, 1),
            estimatedCostUsd: round($cost, 6),
            engine: self::ENGINE,
            engineVersion: self::ENGINE_VERSION,
            generatorVersion: ReviewReplyPromptBuilder::GENERATOR_VERSION,
            judgeVersion: ReviewReplyPromptBuilder::JUDGE_VERSION,
            provider: is_string($lastCall['provider'] ?? null) ? $lastCall['provider'] : null,
            model: is_string($lastCall['model'] ?? null) ? $lastCall['model'] : null,
            generatedAtUtc: gmdate('Y-m-d\TH:i:s\Z'),
        );
    }
}
