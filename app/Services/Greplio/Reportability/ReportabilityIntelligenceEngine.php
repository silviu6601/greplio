<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\GreplioAiTask;
use App\Constants\ReportabilityVerdict;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 27A — canonical Google Review Policy / reportability intelligence.
 *
 * Answers, for one review: CAN THIS CREDIBLY BE REPORTED? WHY? HOW STRONG IS
 * THE CASE? WHAT SHOULD WE DO? Provider and model come from GreplioAiRouter
 * configuration (DEV resolves to the configured DeepSeek model) — never from
 * this class. The engine is conservative and evidence-based: a review is not
 * reportable because the business dislikes it.
 *
 * Shadow mode by default: it persists into reportability_intelligence_analyses
 * only and never touches the production reportability decision, reviews, or
 * Google.
 */
class ReportabilityIntelligenceEngine
{
    /**
     * v1 (Step 27A) — first canonical reportability intelligence prompt, built
     * on the current official policy pack.
     */
    public const PROMPT_VERSION = 'reportability-intelligence:v1';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReportabilityContextBuilder $context,
        private readonly ReportabilityPolicyPackService $policyPack,
    ) {}

    public function analyze(Review $review, bool $persist = true): ReportabilityIntelligenceResult
    {
        $pack = $this->policyPack->pack();
        $context = $this->context->build($review, $pack);

        $meta = [
            'prompt_version' => self::PROMPT_VERSION,
            'policy_pack_version' => $pack['version'],
        ];

        try {
            $result = $this->router->run(
                GreplioAiTask::REPORTABILITY_INTELLIGENCE,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Assess this Google review for a credible current-policy reporting reason. Return JSON only.',
                        'context' => $context,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'reportability_intelligence',
                    'schema' => $this->schema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $parsed = $result->structured;

            if (! is_array($parsed)) {
                throw new \RuntimeException('reportability_intelligence_empty_structured_output');
            }

            $analysis = ReportabilityIntelligenceResult::fromStructured($parsed, $meta + [
                'provider' => $result->provider,
                'model' => $result->model,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'latency_ms' => $result->latencyMs,
            ]);
        } catch (Throwable $exception) {
            Log::warning('greplio.reportability_intelligence.failed', [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            $analysis = ReportabilityIntelligenceResult::failed($exception->getMessage(), $meta + [
                'provider' => null,
                'model' => null,
            ]);
        }

        if ($persist) {
            $stored = $this->persist($review, $analysis);

            return $this->withAnalysisId($analysis, $stored->id);
        }

        return $analysis;
    }

    public function persist(Review $review, ReportabilityIntelligenceResult $result): ReportabilityIntelligenceAnalysis
    {
        $meta = $result->meta;

        return ReportabilityIntelligenceAnalysis::query()->updateOrCreate(
            [
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
                'prompt_version' => self::PROMPT_VERSION,
            ],
            [
                'location_id' => $review->location_id,
                'policy_pack_version' => $meta['policy_pack_version'] ?? null,
                'provider' => $meta['provider'] ?? null,
                'model' => $meta['model'] ?? null,
                'verdict' => $result->verdict,
                'policy_category' => $result->policyCategory,
                'plain_reason' => $result->plainReason,
                'evidence_from_review' => $result->evidenceFromReview,
                'missing_evidence' => $result->missingEvidence,
                'recommended_action' => $result->recommendedAction,
                'customer_guidance' => $result->customerGuidance,
                'sensitive' => $result->sensitive,
                'contract_valid' => $result->contractValid,
                'failure_reason' => $result->failureReason,
                'input_tokens' => $meta['input_tokens'] ?? null,
                'output_tokens' => $meta['output_tokens'] ?? null,
                'latency_ms' => isset($meta['latency_ms']) ? (int) round((float) $meta['latency_ms']) : null,
                'analyzed_at' => now(),
                'review_occurred_at' => $review->reviewed_at ?? $review->first_seen_at ?? $review->created_at ?? now(),
            ],
        );
    }

    private function withAnalysisId(ReportabilityIntelligenceResult $result, int $analysisId): ReportabilityIntelligenceResult
    {
        return new ReportabilityIntelligenceResult(
            verdict: $result->verdict,
            policyCategory: $result->policyCategory,
            plainReason: $result->plainReason,
            evidenceFromReview: $result->evidenceFromReview,
            missingEvidence: $result->missingEvidence,
            recommendedAction: $result->recommendedAction,
            customerGuidance: $result->customerGuidance,
            sensitive: $result->sensitive,
            contractValid: $result->contractValid,
            failureReason: $result->failureReason,
            meta: $result->meta + ['analysis_id' => $analysisId],
        );
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            "You are Greplio's Google Review Policy Analyst.",
            'Determine whether the supplied review has a credible reason to be reported under the current supplied Google review/content policy.',
            'Be conservative and evidence-based.',
            'A negative, unfair, rude, or damaging review is not reportable merely because the business dislikes it.',
            'Use only the review and supplied verified context.',
            'Do not invent motives, relationships or facts.',
            'Explain the relevant policy reason in plain business language.',
            'Never promise that Google will remove a review.',
            '',
            'Grounding rules:',
            '- The customer text is evidence of what the reviewer CLAIMS, not proof of external facts.',
            '- Never infer that the reviewer is a competitor, never visited, has a conflict of interest, or fabricated an incident unless the review text itself states it.',
            '- Never infer reviewer identity, relationships or a policy violation that the text and context do not support.',
            '- When the evidence is insufficient, NOT_ENOUGH_EVIDENCE is the correct and useful answer.',
            '- evidence_from_review must quote or closely paraphrase what the review actually says (0-3 items); leave it empty when there is nothing.',
            '',
            'What is NOT reportable:',
            '- A 1-star rating, a harsh tone, a damaging story, a disputed version of events, an unfair complaint, or an emotionally written review.',
            '- Ordinary bad experiences belong in Reviews and Customer Issues, not in a Google report.',
            '',
            'Choosing the verdict:',
            '- STRONG_CASE: the text itself shows a credible current-policy problem (for example a personal attack on a named individual, hate speech, a serious privacy leak such as a phone number, address or medical detail, an explicit advertisement or an unrelated rant with no experience).',
            '- POSSIBLE_CASE: something in the text points at a policy problem but a human must check the evidence first.',
            '- NOT_ENOUGH_EVIDENCE: the review is vague or you would need outside facts to judge.',
            '- NOT_REPORTABLE: this is a real customer experience complaint, even if unpleasant.',
            '',
            'Choosing the policy category:',
            '- Use exactly one category code from the supplied policy pack when a reporting reason exists, otherwise null.',
            '- Do not invent categories, and do not force a category onto an ordinary complaint.',
            '',
            'Output shape:',
            '- plain_reason: 1-2 concise sentences a business owner understands.',
            '- customer_guidance: one concise next step (what to do first).',
            '- recommended_action: REPORT only for a strong, credible case; REVIEW_EVIDENCE when a human must verify; DO_NOT_REPORT otherwise.',
            '- sensitive: true when the review involves discrimination, harassment, safety or another serious allegation that needs careful handling.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'reportability',
                'policy_category',
                'plain_reason',
                'evidence_from_review',
                'missing_evidence',
                'recommended_action',
                'customer_guidance',
                'sensitive',
            ],
            'properties' => [
                'reportability' => [
                    'type' => 'string',
                    'enum' => ReportabilityVerdict::all(),
                ],
                'policy_category' => [
                    'type' => ['string', 'null'],
                    'enum' => array_merge($this->policyPack->categoryCodes(), [null]),
                ],
                'plain_reason' => ['type' => 'string'],
                'evidence_from_review' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 3,
                ],
                'missing_evidence' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 2,
                ],
                'recommended_action' => [
                    'type' => 'string',
                    'enum' => \App\Constants\ReportabilityAction::all(),
                ],
                'customer_guidance' => ['type' => 'string'],
                'sensitive' => ['type' => 'boolean'],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::REPORTABILITY_INTELLIGENCE.'.max_output_tokens',
            4000,
        );
    }

    /**
     * @return array<string, string>
     */
    private function reasoningOptions(): array
    {
        $effort = (string) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::REPORTABILITY_INTELLIGENCE.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
