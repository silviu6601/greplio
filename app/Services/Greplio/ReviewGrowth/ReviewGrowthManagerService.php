<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\GreplioAiTask;
use App\Models\Location;
use App\Models\ReviewGrowthAnalysis;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 32C / 32C.1 — Greplio's Review Growth Manager (SHADOW ONLY).
 *
 * Two independent layers:
 *
 *   REPUTATION EVIDENCE → OPPORTUNITY DECISION → EXECUTION READINESS → NEXT STEP
 *
 * The OPPORTUNITY decision (ACTION_WARRANTED / MONITOR / GATHER_MORE_DATA) is
 * decided from verified reputation evidence only and is never influenced by
 * customer availability, campaign state, sender configuration or approval.
 *
 * The EXECUTION state is deterministic, evaluated only after an opportunity
 * decision, reuses the existing Review Request services, and costs no AI call —
 * so adding a customer or approving a campaign never re-runs the model.
 *
 * Nothing here changes production campaign, sending, approval, scheduling or
 * consent/compliance behaviour.
 */
class ReviewGrowthManagerService
{
    public const PROMPT_VERSION = 'review-growth-manager:v2';

    public const STATUS_OK = 'ok';

    public const STATUS_REUSED = 'reused';

    public const STATUS_DETERMINISTIC = 'deterministic';

    public const STATUS_FAILED = 'failed';

    public const OPPORTUNITY_ACTION_WARRANTED = 'ACTION_WARRANTED';

    public const OPPORTUNITY_MONITOR = 'MONITOR';

    public const OPPORTUNITY_GATHER_MORE_DATA = 'GATHER_MORE_DATA';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewGrowthEvidenceBuilder $evidence,
        private readonly ReviewGrowthDataSufficiency $sufficiency,
        private readonly ReviewGrowthOpportunityGate $gate,
        private readonly ReviewGrowthExecutionReadiness $execution,
        private readonly ReviewGrowthManagerValidator $validator,
        private readonly ReviewGrowthPreparedWorkPlanner $preparedWork,
        private readonly ReviewGrowthMessageIntelligence $messages,
        private readonly ReviewGrowthVerificationPlan $verification,
        private readonly ReviewGrowthCustomerCopy $copy,
        private readonly ReviewGrowthPlaybook $playbook,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function decide(Location $location, array $options = []): array
    {
        $packet = $this->evidence->packet($location);
        $sufficiency = $this->sufficiency->evaluate($packet);
        $gate = $this->gate->evaluate($packet, $sufficiency);
        $fingerprint = $this->fingerprint($packet);

        $stored = $this->storedFor($location);
        $refresh = (bool) ($options['refresh'] ?? false);

        /*
         * Fingerprint reuse: unchanged reputation evidence means the stored
         * OPPORTUNITY decision is still valid. Execution readiness is always
         * recomputed deterministically, with zero AI calls.
         */
        if (! $refresh
            && $stored !== null
            && $stored->context_fingerprint === $fingerprint
            && $stored->prompt_version === self::PROMPT_VERSION
            && $stored->status !== ReviewGrowthAnalysis::STATUS_FAILED
            && is_array($stored->payload)) {
            return $this->composeAndReturn(
                location: $location,
                packet: $packet,
                sufficiency: $sufficiency,
                gate: $gate,
                fingerprint: $fingerprint,
                opportunity: (array) $stored->payload,
                status: self::STATUS_REUSED,
                aiResult: null,
                aiCalls: 0,
            );
        }

        $forceDeterministic = (bool) ($options['force_deterministic'] ?? false);

        /*
         * No model call when the reputation evidence itself is insufficient or
         * stale, or when a caller explicitly asks for deterministic output.
         * A healthy location still gets a real decision — the evidence gate
         * constrains ACTION_WARRANTED, but MONITOR is the model's own call.
         */
        if ($sufficiency['state'] !== ReviewGrowthDataSufficiency::ENOUGH_DATA || $forceDeterministic) {
            return $this->composeAndReturn(
                location: $location,
                packet: $packet,
                sufficiency: $sufficiency,
                gate: $gate,
                fingerprint: $fingerprint,
                opportunity: $this->deterministicOpportunity($sufficiency, $gate),
                status: self::STATUS_DETERMINISTIC,
                aiResult: null,
                aiCalls: 0,
            );
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_GROWTH_MANAGER,
                [
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => ReviewGrowthPlaybook::systemPrompt((string) ($packet['location']['language'] ?? 'English')),
                        ],
                        [
                            'role' => 'user',
                            'content' => (string) json_encode(
                                $this->promptPayload($packet, $sufficiency, $gate),
                                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                            ),
                        ],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'review_growth_opportunity_decision',
                    'schema' => ReviewGrowthPlaybook::responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.review_growth_manager.max_output_tokens', 10000),
                ],
            );
        } catch (GreplioAiException $exception) {
            return $this->failure($location, $packet, $sufficiency, $gate, $fingerprint, 'provider_'.$exception->errorCategory);
        } catch (Throwable) {
            return $this->failure($location, $packet, $sufficiency, $gate, $fingerprint, 'unknown');
        }

        $structured = is_array($result->structured) ? $result->structured : $this->decode($result->content);
        $validation = $this->validator->validate($packet, $gate, $structured);

        if (! $validation['ok']) {
            Log::warning('greplio.review_growth.manager_validation_failed', [
                'location_id' => $location->id,
                'errors' => $validation['errors'],
            ]);

            return $this->failure($location, $packet, $sufficiency, $gate, $fingerprint, 'validation_'.implode(',', array_slice($validation['errors'], 0, 4)), $result);
        }

        $opportunity = $this->buildOpportunity($packet, $sufficiency, $gate, $validation['output'], $validation['proposed_message']);

        return $this->composeAndReturn(
            location: $location,
            packet: $packet,
            sufficiency: $sufficiency,
            gate: $gate,
            fingerprint: $fingerprint,
            opportunity: $opportunity,
            status: self::STATUS_OK,
            aiResult: $result,
            aiCalls: 1,
        );
    }

    /**
     * Step 32C.1 — the OPPORTUNITY fingerprint contains reputation evidence
     * only. Adding a customer, approving a campaign or changing sender
     * configuration never invalidates it.
     *
     * @param  array<string, mixed>  $packet
     */
    public function fingerprint(array $packet): string
    {
        return hash('sha256', (string) json_encode($this->reputationInputs($packet), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    public function reputationInputs(array $packet): array
    {
        return [
            'prompt_version' => self::PROMPT_VERSION,
            'playbook_version' => ReviewGrowthPlaybook::VERSION,
            'playbook_hash' => $this->playbook->hash(),
            /* Verified profile metrics + review history/velocity. */
            'profile' => $packet['profile'],
            'reviews' => $packet['reviews'],
            /* Observed competitor evidence + defensible gaps only. */
            'competitors' => $packet['competitors'],
            'gaps' => $packet['gaps'],
            'freshness' => $packet['freshness'],
            /* Location context that changes reputation analysis. */
            'location' => [
                'location_id' => $packet['location']['location_id'],
                'city' => $packet['location']['city'] ?? null,
                'country' => $packet['location']['country'] ?? null,
                'language' => $packet['location']['language'] ?? 'English',
            ],
        ];
    }

    public function storedFor(Location $location): ?ReviewGrowthAnalysis
    {
        return ReviewGrowthAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    /**
     * Cached database read for renders: no AI and no provider call. Execution
     * readiness is recomputed from the current deterministic facts.
     *
     * @return array<string, mixed>|null
     */
    public function currentDecision(Location $location): ?array
    {
        $stored = $this->storedFor($location);

        if ($stored === null
            || $stored->status === ReviewGrowthAnalysis::STATUS_FAILED
            || ! is_array($stored->payload)) {
            return null;
        }

        $packet = $this->evidence->packet($location);

        if ($stored->context_fingerprint !== $this->fingerprint($packet) || $stored->prompt_version !== self::PROMPT_VERSION) {
            return null;
        }

        $opportunity = (array) $stored->payload;
        $execution = $this->execution->evaluate($location, (string) ($opportunity['decision'] ?? ''), $packet);

        return $opportunity + ['execution' => $execution];
    }

    /**
     * Deterministic opportunity decision used when reputation evidence cannot
     * support action (or when a caller explicitly disables the model).
     *
     * @param  array<string, mixed>  $gate
     * @return array<string, mixed>
     */
    public function deterministicOpportunity(array $sufficiency, array $gate): array
    {
        $decision = match ($gate['outcome'] ?? null) {
            ReviewGrowthOpportunityGate::OUTCOME_CONSIDER => self::OPPORTUNITY_MONITOR,
            ReviewGrowthOpportunityGate::OUTCOME_MONITOR => self::OPPORTUNITY_MONITOR,
            default => self::OPPORTUNITY_GATHER_MORE_DATA,
        };

        return [
            'decision' => $decision,
            'reason_summary' => $decision === self::OPPORTUNITY_GATHER_MORE_DATA
                ? (string) ($gate['reason'] ?? $sufficiency['state'])
                : (string) ($gate['reason'] ?? 'no_review_growth_gap_supported_by_evidence'),
            'evidence_refs' => $this->deterministicRefs(),
            'suggested_campaign_goal' => $decision === self::OPPORTUNITY_ACTION_WARRANTED
                ? __('Ask recent customers for honest feedback.')
                : __('No review request needed right now.'),
            'confidence_basis' => __('Deterministic reputation evidence state only; no model opinion was used.'),
            'ai_generated' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function buildOpportunity(array $packet, array $sufficiency, array $gate, array $output, ?string $proposedMessage): array
    {
        $location = Location::query()->find($packet['location']['location_id']);

        $messageIntelligence = $location === null
            ? []
            : $this->messages->assess(
                location: $location,
                channel: (string) config('services.greplio.review_growth.default_channel', 'email'),
                existingDefaultAdequate: (bool) ($output['message_assessment']['existing_default_adequate'] ?? true),
                proposedMessage: $proposedMessage,
                why: (string) ($output['message_assessment']['why'] ?? ''),
            );

        return [
            'decision' => (string) $output['decision'],
            'reason_summary' => (string) $output['reason_summary'],
            'evidence_refs' => array_values(array_map('strval', (array) $output['evidence_refs'])),
            'suggested_campaign_goal' => (string) $output['suggested_campaign_goal'],
            'verification_plan' => $this->verification->build($packet, (array) $output['verification_plan']),
            'confidence_basis' => (string) $output['confidence_basis'],
            'message_intelligence' => $messageIntelligence,
            'ai_generated' => true,
            'gate' => $gate,
            'data_state' => $sufficiency['state'],
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @return array<string, mixed>
     */
    private function promptPayload(array $packet, array $sufficiency, array $gate): array
    {
        return [
            'task' => 'review_growth_manager',
            'location' => [
                'location_id' => $packet['location']['location_id'],
                'business_type' => $packet['profile']['primary_category'],
                'language' => $packet['location']['language'] ?? 'English',
                'city' => $packet['location']['city'] ?? null,
            ],
            'reputation_evidence' => [
                'profile.rating' => $packet['profile']['rating'],
                'profile.total_reviews' => $packet['profile']['total_reviews'],
                'reviews.reviews_last_30d' => $packet['reviews']['reviews_last_30d'],
                'reviews.reviews_last_90d' => $packet['reviews']['reviews_last_90d'],
                'reviews.previous_30d' => $packet['reviews']['previous_30d'],
                'reviews.previous_90d' => $packet['reviews']['previous_90d'],
                'reviews.velocity_per_day_90d' => $packet['reviews']['velocity_per_day_90d'],
                'reviews.velocity_per_day_previous_90d' => $packet['reviews']['velocity_per_day_previous_90d'],
                'reviews.days_since_latest_review' => $packet['reviews']['days_since_latest_review'],
                'reviews.history_rows' => $packet['reviews']['history_rows'],
                'reviews.history_span_days' => $packet['reviews']['history_span_days'],
                'competitors.recurring_count' => $packet['competitors']['recurring_count'],
                'competitors.competitor_rating_best' => $packet['competitors']['competitor_rating_best'],
                'competitors.competitor_rating_median' => $packet['competitors']['competitor_rating_median'],
                'competitors.competitor_review_median' => $packet['competitors']['competitor_review_median'],
                'gaps.rating_gap' => $packet['gaps']['rating_gap'],
                'gaps.review_count_ratio_vs_competitor_median' => $packet['gaps']['review_count_ratio_vs_competitor_median'],
            ],
            'evidence_limitations' => $packet['freshness']['limitations'],
            'deterministic_data_state' => $sufficiency['state'],
            'deterministic_evidence_gate' => [
                'outcome' => $gate['outcome'],
                'signals' => $gate['signals'],
                'reason' => $gate['reason'],
            ],
            'allowed_evidence_refs' => ReviewGrowthPlaybook::evidenceKeys(),
            'authoritative_sources' => [
                'owner_rating_and_review_count' => 'latest verified Google profile snapshot',
                'review_activity' => 'stored review rows (recent activity only)',
                'competitors' => 'observed local visibility results only',
            ],
            'not_provided' => [
                'eligible_customers',
                'individual_customer_records',
                'existing_campaign_state',
                'sender_configuration',
                'approval_state',
            ],
            'verification_windows_days' => (array) config('services.greplio.review_growth.manager.verification_windows_days', [30, 60, 90]),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function deterministicRefs(): array
    {
        return [
            'profile.rating',
            'profile.total_reviews',
            'reviews.reviews_last_30d',
            'reviews.reviews_last_90d',
            'competitors.recurring_count',
            'gaps.rating_gap',
            'gaps.review_count_ratio_vs_competitor_median',
        ];
    }

    /**
     * Compose the final two-layer result, recomputing execution deterministically.
     *
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $opportunity
     */
    private function composeAndReturn(
        Location $location,
        array $packet,
        array $sufficiency,
        array $gate,
        string $fingerprint,
        array $opportunity,
        string $status,
        ?GreplioAiResult $aiResult,
        int $aiCalls,
        ?string $failureReason = null,
    ): array {
        $execution = $this->execution->evaluate($location, (string) ($opportunity['decision'] ?? ''), $packet);
        $copy = $this->copy->for((string) ($opportunity['decision'] ?? ''), $execution['state']);
        $prepared = $this->preparedWork->plan($location, $opportunity, $execution, $packet);

        $analysis = [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'data_state' => $sufficiency['state'],
            'gate' => $gate,
            'opportunity' => $opportunity,
            'decision' => (string) ($opportunity['decision'] ?? ''), // legacy mirror
            'execution' => $execution,
            'customer_copy' => $copy,
            'reason_summary' => (string) ($opportunity['reason_summary'] ?? ''),
            'customer_message' => $copy['message'],
            'customer_headline' => $copy['headline'],
            'customer_action' => $copy['action_label'],
            'suggested_campaign_goal' => (string) ($opportunity['suggested_campaign_goal'] ?? ''),
            'confidence_basis' => (string) ($opportunity['confidence_basis'] ?? ''),
            'evidence_refs' => (array) ($opportunity['evidence_refs'] ?? []),
            'verification_plan' => (array) ($opportunity['verification_plan'] ?? $this->verification->build($packet)),
            'message_intelligence' => (array) ($opportunity['message_intelligence'] ?? []),
            'prepared_work' => $prepared,
            'evidence' => $packet,
            'fingerprint_inputs' => array_keys($this->reputationInputs($packet)),
        ];

        $this->persist($location, $fingerprint, $analysis, $status, $aiResult, $failureReason);

        return $this->result($location, $status, $packet, $sufficiency, $gate, $fingerprint, $analysis, $aiCalls, [], $aiResult);
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    private function failure(
        Location $location,
        array $packet,
        array $sufficiency,
        array $gate,
        string $fingerprint,
        string $reason,
        ?GreplioAiResult $result = null,
    ): array {
        $stored = $this->storedFor($location);

        /*
         * Last-good behaviour: a provider/validation failure never erases a
         * usable opportunity decision, and never invents a new one.
         */
        $opportunity = is_array($stored?->payload) && $stored->status !== ReviewGrowthAnalysis::STATUS_FAILED
            ? (array) ($stored->payload['opportunity'] ?? $stored->payload)
            : $this->deterministicOpportunity($sufficiency, $gate);

        return $this->composeAndReturn(
            location: $location,
            packet: $packet,
            sufficiency: $sufficiency,
            gate: $gate,
            fingerprint: $fingerprint,
            opportunity: $opportunity,
            status: self::STATUS_FAILED,
            aiResult: $result,
            aiCalls: 1,
            failureReason: $reason,
        );
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    private function persist(
        Location $location,
        string $fingerprint,
        array $analysis,
        string $status,
        ?GreplioAiResult $result,
        ?string $failureReason = null,
    ): void {
        ReviewGrowthAnalysis::query()->updateOrCreate(
            ['location_id' => $location->id],
            [
                'tenant_id' => $location->tenant_id,
                'prompt_version' => self::PROMPT_VERSION,
                'playbook_version' => ReviewGrowthPlaybook::VERSION,
                'context_fingerprint' => $fingerprint,
                'status' => $status,
                'data_state' => $analysis['data_state'] ?? null,
                'decision' => $analysis['decision'] ?? null,
                'opportunity_decision' => $analysis['opportunity']['decision'] ?? null,
                'execution_state' => $analysis['execution']['state'] ?? null,
                'gate_outcome' => $analysis['gate']['outcome'] ?? null,
                'reason_summary' => $analysis['reason_summary'] ?? null,
                'customer_message' => $analysis['customer_message'] ?? null,
                'recommended_channel' => $analysis['execution']['channel'] ?? null,
                'suggested_campaign_goal' => $analysis['suggested_campaign_goal'] ?? null,
                'confidence_basis' => $analysis['confidence_basis'] ?? null,
                'evidence_refs' => $analysis['evidence_refs'] ?? null,
                'verification_plan' => $analysis['verification_plan'] ?? null,
                'evidence' => $analysis['evidence'] ?? null,
                'prepared_work' => $analysis['prepared_work'] ?? null,
                'message_intelligence' => $analysis['message_intelligence'] ?? null,
                'payload' => $analysis,
                'provider' => $result?->provider,
                'model' => $result?->model,
                'input_tokens' => $result?->inputTokens,
                'output_tokens' => $result?->outputTokens,
                'reasoning_tokens' => $result?->reasoningTokens,
                'latency_ms' => $result?->latencyMs,
                'request_id' => $result?->requestId,
                'failure_reason' => $failureReason,
                'generated_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $analysis
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    private function result(
        Location $location,
        string $status,
        array $packet,
        array $sufficiency,
        array $gate,
        string $fingerprint,
        array $analysis,
        int $aiCalls,
        array $errors = [],
        ?GreplioAiResult $aiResult = null,
        ?ReviewGrowthAnalysis $stored = null,
    ): array {
        $usage = $aiResult === null && $stored !== null
            ? [
                'provider' => $stored->provider,
                'model' => $stored->model,
                'input_tokens' => $stored->input_tokens,
                'output_tokens' => $stored->output_tokens,
                'reasoning_tokens' => $stored->reasoning_tokens,
                'latency_ms' => $stored->latency_ms,
                'request_id' => $stored->request_id,
            ]
            : [
                'provider' => $aiResult?->provider,
                'model' => $aiResult?->model ?? config('services.greplio.ai_manager.tasks.review_growth_manager.model'),
                'input_tokens' => $aiResult?->inputTokens,
                'output_tokens' => $aiResult?->outputTokens,
                'reasoning_tokens' => $aiResult?->reasoningTokens,
                'latency_ms' => $aiResult?->latencyMs,
                'request_id' => $aiResult?->requestId,
            ];

        return [
            'status' => $status,
            'ai_calls' => $aiCalls,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'context_fingerprint' => $fingerprint,
            'prompt_version' => self::PROMPT_VERSION,
            'playbook_version' => ReviewGrowthPlaybook::VERSION,
            'data_state' => $sufficiency['state'],
            'gate' => $gate,
            'opportunity' => $analysis['opportunity'],
            'execution' => $analysis['execution'],
            'customer_copy' => $analysis['customer_copy'],
            'prepared_work' => $analysis['prepared_work'],
            'decision' => $analysis, // legacy shape used by the Step 32C artifact/report
            'errors' => $errors,
            'usage' => $usage,
            'evidence' => $packet,
        ];
    }

    private function decode(string $content): array
    {
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }
}
