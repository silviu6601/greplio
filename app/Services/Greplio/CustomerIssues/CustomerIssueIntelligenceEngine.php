<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\GreplioAiTask;
use App\Models\Review;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 26A — canonical Customer Issue Intelligence engine (shadow mode).
 *
 * Answers four manager questions about one review:
 *   WHAT HAPPENED? · DO I NEED TO ACT? · WHAT SHOULD I DO NEXT? · HAS THIS
 *   HAPPENED BEFORE?
 *
 * The engine is deliberately read-only with respect to production data: it
 * writes only to the customer_issue_analyses shadow store. Provider and model
 * come from GreplioAiRouter configuration — never hardcoded here — so DEV
 * resolves to the configured DeepSeek model (deepseek-v4-pro).
 */
class CustomerIssueIntelligenceEngine
{
    /**
     * v2 (Step 26A.1) — grounding rules so a recommendation can never instruct
     * an internal action (refund, cleaning log, staffing change) as if an
     * unverified fact were known.
     * v3 (Step 26A.1) — the full-corpus run showed the OTHER bucket mixing
     * "no identifiable issue" with genuinely uncategorized issues; the taxonomy
     * now carries NO_SPECIFIC_ISSUE so OTHER stays meaningful.
     */
    public const PROMPT_VERSION = 'customer-issue-intelligence:v3';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly CustomerIssueContextBuilder $context,
        private readonly CustomerIssueRecurrenceService $recurrence,
        private readonly CustomerIssueAnalysisStore $store,
        private readonly CustomerRecoveryPlaybookService $playbook,
    ) {}

    /**
     * Analyze one review. Persists the normalized shadow result unless
     * $persist is false (dry inspection / tests).
     */
    public function analyze(Review $review, bool $persist = true): CustomerIssueIntelligenceResult
    {
        $context = $this->context->build($review);
        $playbookVersion = $context['playbook']['version'] ?? $this->playbook->current()['version'];

        $meta = [
            'prompt_version' => self::PROMPT_VERSION,
            'playbook_version' => $playbookVersion,
        ];

        try {
            $result = $this->router->run(
                GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Assess this review for the business manager. Return JSON only.',
                        'context' => $context,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'customer_issue_intelligence',
                    'schema' => $this->schema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $parsed = $result->structured;
            if (! is_array($parsed)) {
                throw new \RuntimeException('customer_issue_intelligence_empty_structured_output');
            }

            $analysis = CustomerIssueIntelligenceResult::fromStructured($parsed, $meta + [
                'provider' => $result->provider,
                'model' => $result->model,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'latency_ms' => $result->latencyMs,
            ]);
        } catch (Throwable $exception) {
            Log::warning('greplio.customer_issue_intelligence.failed', [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            $analysis = CustomerIssueIntelligenceResult::failed($exception->getMessage(), $meta + [
                'provider' => null,
                'model' => null,
            ]);
        }

        $recurrence = $this->recurrence->facts($review, $analysis->primaryIssueCode);

        if ($persist) {
            $stored = $this->store->persist($review, $analysis, $recurrence, self::PROMPT_VERSION);

            return $this->withRecurrence($analysis, $recurrence, $stored->id);
        }

        return $this->withRecurrence($analysis, $recurrence, null);
    }

    /**
     * @param  array<string, mixed>  $recurrence
     */
    private function withRecurrence(CustomerIssueIntelligenceResult $analysis, array $recurrence, ?int $analysisId): CustomerIssueIntelligenceResult
    {
        return new CustomerIssueIntelligenceResult(
            needsBusinessAction: $analysis->needsBusinessAction,
            priority: $analysis->priority,
            primaryIssue: $analysis->primaryIssue,
            primaryIssueCode: $analysis->primaryIssueCode,
            issueCodes: $analysis->issueCodes,
            whatHappened: $analysis->whatHappened,
            recommendedNextStep: $analysis->recommendedNextStep,
            replyTiming: $analysis->replyTiming,
            customerRecoveryGoal: $analysis->customerRecoveryGoal,
            thingsToCheck: $analysis->thingsToCheck,
            policyReviewNeeded: $analysis->policyReviewNeeded,
            policyReason: $analysis->policyReason,
            sensitive: $analysis->sensitive,
            contractValid: $analysis->contractValid,
            failureReason: $analysis->failureReason,
            meta: $analysis->meta + ['recurrence' => $recurrence, 'analysis_id' => $analysisId],
        );
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            "You are Greplio's Customer Recovery Manager.",
            'Help a busy business manager understand whether this customer review reveals a real business issue beyond simply replying.',
            'Be practical, specific and concise.',
            'Focus on customer recovery and business improvement, not compliance.',
            'Use only the provided evidence.',
            'Do not invent internal facts.',
            'Do not act as a lawyer.',
            'When action is useful, recommend the single best practical next step.',
            'Raise Google policy/reportability only when there is a credible policy issue.',
            'An ordinary negative review that only needs a good reply is not a business issue.',
            'When the review describes no identifiable business issue — positive feedback, a rating with no',
            'written text, or a complaint too vague to name what failed — use primary_issue_code',
            'NO_SPECIFIC_ISSUE with needs_business_action=false, priority MONITOR and reply_timing REPLY_NOW.',
            'Reserve OTHER for a real issue that genuinely does not fit any other code.',
            'Never state counts or trends: any numbers you are given are already verified facts, and you must not create new ones.',
            '',
            'Grounding rules for every recommendation:',
            '- Separate what is KNOWN (from the review or the supplied verified context) from what the CUSTOMER CLAIMS.',
            '- Anything about internal records, process or history that was not supplied is a THING TO VERIFY, never a fact.',
            '- Recommend the verification or check first, and only then the possible action, in that order.',
            '- Never instruct an unconditional internal action such as reversing a charge, refunding an amount, changing staffing, or checking a specific log or record unless the context actually contains it.',
            '- Write it as: verify the claim, and if it is confirmed, take the concrete corrective action; name the specific record, system or policy where the review makes the subject clear.',
            'Keep the recommendation concrete and operational — this is guidance about what to do first, not a generic apology.',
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
                'needs_business_action',
                'priority',
                'primary_issue',
                'primary_issue_code',
                'issue_codes',
                'what_happened',
                'recommended_next_step',
                'reply_timing',
                'customer_recovery_goal',
                'things_to_check',
                'policy_review_needed',
                'policy_reason',
                'sensitive',
            ],
            'properties' => [
                'needs_business_action' => ['type' => 'boolean'],
                'priority' => ['type' => 'string', 'enum' => ['ACT_NOW', 'NEEDS_ATTENTION', 'MONITOR']],
                'primary_issue' => ['type' => 'string'],
                'primary_issue_code' => ['type' => 'string', 'enum' => CustomerIssueCode::all()],
                'issue_codes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => CustomerIssueCode::all()],
                ],
                'what_happened' => ['type' => 'string'],
                'recommended_next_step' => ['type' => 'string'],
                'reply_timing' => ['type' => 'string', 'enum' => ['REPLY_NOW', 'CHECK_THEN_REPLY', 'RESOLVE_PRIVATELY_FIRST']],
                'customer_recovery_goal' => ['type' => 'string'],
                'things_to_check' => ['type' => 'array', 'items' => ['type' => 'string']],
                'policy_review_needed' => ['type' => 'boolean'],
                'policy_reason' => ['type' => ['string', 'null']],
                'sensitive' => ['type' => 'boolean'],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE.'.max_output_tokens',
            6000,
        );
    }

    /**
     * @return array<string, string>
     */
    private function reasoningOptions(): array
    {
        $effort = (string) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
