<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25C — the auditable result of one review-reply intelligence run.
 *
 * `toBenchmarkRecord()` keeps the exact record shape the forensic benchmark
 * shards and the archive already use, so the production engine and the
 * benchmark cannot drift apart. `provenance()` is the subset persisted with the
 * selected production draft.
 */
final class ReviewReplyIntelligenceOutcome
{
    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<string, mixed>|null  $finalSelection
     * @param  array<string, mixed>|null  $structured
     * @param  array<string, string>  $dimensionAssessment
     * @param  array<int, string>  $policyFlags
     * @param  array<int, array<string, mixed>>  $judgeDecisions
     * @param  array<string, mixed>|null  $directContact
     * @param  array<int, string>  $contextWarnings
     */
    public function __construct(
        public readonly string $outcome,
        public readonly bool $retryable,
        public readonly ?string $error,
        public readonly array $candidates,
        public readonly array $calls,
        public readonly ?array $finalSelection,
        public readonly ?int $readyOnAttempt,
        public readonly bool $selectorRequired,
        public readonly ?int $selectedCandidateNumber,
        public readonly ?array $structured,
        public readonly ?string $reply,
        public readonly array $dimensionAssessment,
        public readonly array $policyFlags,
        public readonly ?string $directorDecision,
        public readonly array $judgeDecisions,
        public readonly ?array $directContact,
        public readonly array $contextWarnings,
        /** @var array<string, mixed> review_id / location_id / rating / review_text_present */
        public readonly array $contextSummary,
        public readonly int $generationAttempts,
        public readonly int $maxGenerationAttempts,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $reasoningTokens,
        public readonly float $latencyMs,
        public readonly float $estimatedCostUsd,
        public readonly string $engine,
        public readonly string $engineVersion,
        public readonly string $generatorVersion,
        public readonly string $judgeVersion,
        public readonly ?string $provider,
        public readonly ?string $model,
        public readonly string $generatedAtUtc,
    ) {}

    public function succeeded(): bool
    {
        return $this->reply !== null && $this->outcome !== ReviewReplyIntelligenceEngine::OUTCOME_GENERATION_FAILED;
    }

    /**
     * The quality director's decision on the selected candidate.
     */
    public function qualityDirectorDecision(): ?string
    {
        return $this->directorDecision;
    }

    /**
     * Exact record shape used by the forensic benchmark shards and archive.
     *
     * @return array<string, mixed>
     */
    public function toBenchmarkRecord(): array
    {
        return [
            'review_id' => $this->contextSummary['review_id'] ?? null,
            'location_id' => $this->contextSummary['location_id'] ?? null,
            'rating' => $this->contextSummary['rating'] ?? null,
            'review_text_present' => $this->contextSummary['review_text_present'] ?? null,
            'outcome' => $this->outcome,
            'retryable' => $this->retryable,
            'direct_contact' => $this->directContact,
            'provider_interrupted' => $this->retryable,
            'vnext' => $this->structured,
            'final_reply' => $this->reply,
            'generation_attempts' => $this->generationAttempts,
            'max_generation_attempts' => $this->maxGenerationAttempts,
            'ready_on_attempt' => $this->readyOnAttempt,
            'final_selector_required' => $this->selectorRequired,
            'selected_candidate_number' => $this->selectedCandidateNumber,
            'final_selection' => $this->finalSelection,
            'candidates' => $this->candidates,
            'judge_decisions' => $this->judgeDecisions,
            'dimension_assessment' => $this->dimensionAssessment,
            'policy_flags' => $this->policyFlags,
            'error' => $this->error,
            'calls' => $this->calls,
            'ai_calls' => count($this->calls),
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'reasoning_tokens' => $this->reasoningTokens,
            'latency_ms' => $this->latencyMs,
            'estimated_cost_usd' => $this->estimatedCostUsd,
            'engine' => $this->engine,
            'engine_version' => $this->engineVersion,
            'provider' => $this->provider,
            'model' => $this->model,
        ];
    }

    /**
     * Provenance persisted with the selected suggested reply.
     *
     * @return array<string, mixed>
     */
    public function provenance(): array
    {
        return [
            'engine' => $this->engine,
            'engine_version' => $this->engineVersion,
            'provider' => $this->provider,
            'model' => $this->model,
            'prompt_versions' => [
                'generator' => $this->generatorVersion,
                'quality_director' => $this->judgeVersion,
            ],
            'outcome' => $this->outcome,
            'relationship_goal' => $this->structured['relationship_goal'] ?? null,
            'cta_strategy' => $this->structured['cta_strategy'] ?? null,
            'review_type' => $this->structured['review_type'] ?? null,
            'generation_attempts' => $this->generationAttempts,
            'max_generation_attempts' => $this->maxGenerationAttempts,
            'ready_on_attempt' => $this->readyOnAttempt,
            'selected_candidate_number' => $this->selectedCandidateNumber,
            'final_selector_required' => $this->selectorRequired,
            'quality_director_decision' => $this->qualityDirectorDecision(),
            'quality_director_decisions' => $this->judgeDecisions,
            'dimension_assessment' => $this->dimensionAssessment,
            'policy_flags' => $this->policyFlags,
            'context_warnings' => $this->contextWarnings,
            'direct_contact' => $this->directContact,
            'sensitive' => $this->structured['sensitive'] ?? null,
            'business_facts_used' => $this->structured['business_facts_used'] ?? null,
            'local_relevance_used' => $this->structured['local_relevance_used'] ?? null,
            'review_highlights' => $this->structured['review_highlights'] ?? null,
            'retryable' => $this->retryable,
            'error' => $this->error,
            'ai_calls' => count($this->calls),
            'latency_ms' => $this->latencyMs,
            'estimated_cost_usd' => $this->estimatedCostUsd,
            'generated_at' => $this->generatedAtUtc,
        ];
    }
}
