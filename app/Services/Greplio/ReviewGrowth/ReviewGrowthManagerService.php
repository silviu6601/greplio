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
 * Step 32C — Greplio's Review Growth Manager (SHADOW ONLY).
 *
 * Observe → understand → decide → (prepare safely) → verify.
 *
 * The manager:
 * - builds one deterministic evidence packet;
 * - refuses to force a recommendation from thin evidence (deterministic states);
 * - only calls the configured model inside a deterministic opportunity gate;
 * - never selects customers, never invents competitor data, never sends;
 * - reuses a stored decision when the evidence fingerprint is unchanged
 *   (zero AI calls) and keeps the last good analysis when the provider fails.
 *
 * Nothing here changes production campaign, sending, approval, scheduling or
 * consent/compliance behaviour.
 */
class ReviewGrowthManagerService
{
    public const PROMPT_VERSION = 'review-growth-manager:v1';

    public const STATUS_OK = 'ok';

    public const STATUS_REUSED = 'reused';

    public const STATUS_DETERMINISTIC = 'deterministic';

    public const STATUS_FAILED = 'failed';

    public const DECISION_PREPARE = 'PREPARE_REVIEW_CAMPAIGN';

    public const DECISION_NEED_CUSTOMERS = 'NEED_CUSTOMERS';

    public const DECISION_MONITOR = 'MONITOR';

    public const DECISION_GATHER_MORE_DATA = 'GATHER_MORE_DATA';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewGrowthEvidenceBuilder $evidence,
        private readonly ReviewGrowthDataSufficiency $sufficiency,
        private readonly ReviewGrowthOpportunityGate $gate,
        private readonly ReviewGrowthManagerValidator $validator,
        private readonly ReviewGrowthPreparedWorkPlanner $preparedWork,
        private readonly ReviewGrowthMessageIntelligence $messages,
        private readonly ReviewGrowthVerificationPlan $verification,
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

        if (! $refresh && $stored !== null && $stored->isCurrentFor($fingerprint) && $stored->status !== ReviewGrowthAnalysis::STATUS_FAILED) {
            return $this->result(
                location: $location,
                status: self::STATUS_REUSED,
                packet: $packet,
                sufficiency: $sufficiency,
                gate: $gate,
                fingerprint: $fingerprint,
                decision: (array) $stored->payload,
                aiCalls: 0,
                stored: $stored,
            );
        }

        /*
         * Deterministic outcomes never spend an AI call: thin evidence, missing
         * customers, workflow blockers and healthy locations are decided here.
         */
        $aiEligible = in_array($gate['outcome'] ?? null, [
            ReviewGrowthOpportunityGate::OUTCOME_CONSIDER,
            ReviewGrowthOpportunityGate::OUTCOME_MONITOR_BLOCKED,
        ], true);

        if (! $aiEligible || (bool) ($options['force_deterministic'] ?? false)) {
            $decision = $this->deterministicDecision($packet, $sufficiency, $gate);

            return $this->persistAndReturn($location, $packet, $sufficiency, $gate, $fingerprint, $decision, self::STATUS_DETERMINISTIC, null, 0);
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
                    'schema_name' => 'review_growth_manager_decision',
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

        $decision = $this->buildDecision($packet, $sufficiency, $gate, $validation['output'], $validation['proposed_message']);

        return $this->persistAndReturn($location, $packet, $sufficiency, $gate, $fingerprint, $decision, self::STATUS_OK, $result, 1);
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    public function fingerprint(array $packet): string
    {
        return hash('sha256', (string) json_encode([
            self::PROMPT_VERSION,
            ReviewGrowthPlaybook::VERSION,
            $this->playbook->hash(),
            /* Owner profile truth + review history/velocity. */
            $packet['profile'],
            $packet['reviews'],
            /* Observed competitor evidence only. */
            $packet['competitors'],
            $packet['gaps'],
            /* Customer eligibility + campaign state + destination + context. */
            $packet['audience'],
            $packet['campaign'],
            $packet['destination'],
            $packet['location'],
            $packet['freshness'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function storedFor(Location $location): ?ReviewGrowthAnalysis
    {
        return ReviewGrowthAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    /**
     * Cached database read for renders: no AI and no provider call.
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

        $fingerprint = $this->fingerprint($this->evidence->packet($location));

        return $stored->context_fingerprint === $fingerprint && $stored->prompt_version === self::PROMPT_VERSION
            ? $stored->payload
            : null;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @return array<string, mixed>
     */
    public function deterministicDecision(array $packet, array $sufficiency, array $gate): array
    {
        $decision = match (true) {
            ($gate['outcome'] ?? null) === ReviewGrowthOpportunityGate::OUTCOME_NEED_CUSTOMERS => self::DECISION_NEED_CUSTOMERS,
            ($gate['outcome'] ?? null) === ReviewGrowthOpportunityGate::OUTCOME_GATHER_MORE_DATA => self::DECISION_GATHER_MORE_DATA,
            default => self::DECISION_MONITOR,
        };

        $message = match ($decision) {
            self::DECISION_NEED_CUSTOMERS => __('We need customers before Greplio can prepare this.'),
            self::DECISION_GATHER_MORE_DATA => __('Nothing to do right now — Greplio is still gathering evidence.'),
            default => __('Nothing to do right now — Greplio is monitoring.'),
        };

        $location = Location::query()->find($packet['location']['location_id']);
        $messageIntelligence = $location === null
            ? []
            : $this->messages->assess(
                location: $location,
                channel: (string) config('services.greplio.review_growth.default_channel', 'email'),
                existingDefaultAdequate: true,
                proposedMessage: null,
            );

        return [
            'decision' => $decision,
            'reason_summary' => (string) ($gate['reason'] ?? $sufficiency['state'] ?? 'no_action_supported'),
            'evidence_refs' => $this->deterministicRefs($packet),
            'customer_message' => $message,
            'recommended_channel' => 'none',
            'suggested_campaign_goal' => $decision === self::DECISION_PREPARE
                ? __('Ask recent customers for honest feedback.')
                : __('No review request needed right now.'),
            'verification_plan' => $this->verification->build($packet),
            'confidence_basis' => __('Deterministic evidence state only; no model opinion was used.'),
            'message_intelligence' => $messageIntelligence,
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
    private function buildDecision(array $packet, array $sufficiency, array $gate, array $output, ?string $proposedMessage): array
    {
        $location = Location::query()->find($packet['location']['location_id']);
        $channel = (string) ($output['recommended_channel'] ?? 'none');
        $decisionKey = (string) $output['decision'];
        $customerMessage = trim((string) ($output['customer_message'] ?? ''));

        /*
         * Greplio owns the customer-facing sentence when no customer action is
         * needed: monitoring must never sound like a manufactured task.
         */
        if ($customerMessage === '') {
            $customerMessage = (string) ($this->deterministicDecision($packet, $sufficiency, $gate)['customer_message'] ?? '');
        }

        $messageIntelligence = $location === null
            ? []
            : $this->messages->assess(
                location: $location,
                channel: $channel === 'none' ? (string) config('services.greplio.review_growth.default_channel', 'email') : $channel,
                existingDefaultAdequate: (bool) ($output['message_assessment']['existing_default_adequate'] ?? true),
                proposedMessage: $proposedMessage,
                why: (string) ($output['message_assessment']['why'] ?? ''),
            );

        return [
            'decision' => $decisionKey,
            'reason_summary' => (string) $output['reason_summary'],
            'evidence_refs' => array_values(array_map('strval', (array) $output['evidence_refs'])),
            'customer_message' => $customerMessage,
            'recommended_channel' => $channel,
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
            'evidence' => [
                'profile.rating' => $packet['profile']['rating'],
                'profile.total_reviews' => $packet['profile']['total_reviews'],
                'reviews.reviews_last_30d' => $packet['reviews']['reviews_last_30d'],
                'reviews.reviews_last_90d' => $packet['reviews']['reviews_last_90d'],
                'reviews.previous_90d' => $packet['reviews']['previous_90d'],
                'reviews.velocity_per_day_90d' => $packet['reviews']['velocity_per_day_90d'],
                'reviews.velocity_per_day_previous_90d' => $packet['reviews']['velocity_per_day_previous_90d'],
                'reviews.days_since_latest_review' => $packet['reviews']['days_since_latest_review'],
                'competitors.recurring_count' => $packet['competitors']['recurring_count'],
                'competitors.competitor_rating_best' => $packet['competitors']['competitor_rating_best'],
                'competitors.competitor_review_median' => $packet['competitors']['competitor_review_median'],
                'gaps.rating_gap' => $packet['gaps']['rating_gap'],
                'gaps.review_count_ratio_vs_competitor_median' => $packet['gaps']['review_count_ratio_vs_competitor_median'],
                'campaign.open_campaign_id' => $packet['campaign']['open_campaign_id'],
                'campaign.days_since_last_send' => $packet['campaign']['days_since_last_send'],
                'audience.eligible_email' => $packet['audience']['eligible_email'],
                'audience.eligible_sms' => $packet['audience']['eligible_sms'],
                'destination.review_link_available' => $packet['destination']['review_link_available'],
            ],
            'evidence_limitations' => $packet['freshness']['limitations'],
            'deterministic_data_state' => $sufficiency['state'],
            'deterministic_gate' => [
                'outcome' => $gate['outcome'],
                'signals' => $gate['signals'],
                'workflow_blockers' => $gate['blockers'],
                'reason' => $gate['reason'],
            ],
            'allowed_evidence_refs' => ReviewGrowthPlaybook::evidenceKeys(),
            'authoritative_sources' => [
                'owner_rating_and_review_count' => 'latest verified Google profile snapshot',
                'review_activity' => 'stored review rows (recent activity only)',
                'competitors' => 'observed local visibility results only',
                'customers' => 'recorded consent and eligibility only — never yours to choose',
            ],
            'verification_windows_days' => (array) config('services.greplio.review_growth.manager.verification_windows_days', [30, 60, 90]),
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<int, string>
     */
    private function deterministicRefs(array $packet): array
    {
        $refs = [];

        foreach ([
            'profile.rating',
            'profile.total_reviews',
            'reviews.reviews_last_30d',
            'reviews.reviews_last_90d',
            'competitors.recurring_count',
            'gaps.rating_gap',
            'gaps.review_count_ratio_vs_competitor_median',
            'audience.eligible_email',
            'campaign.open_campaign_id',
        ] as $key) {
            $refs[] = $key;
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $decision
     */
    private function persistAndReturn(
        Location $location,
        array $packet,
        array $sufficiency,
        array $gate,
        string $fingerprint,
        array $decision,
        string $status,
        ?GreplioAiResult $aiResult,
        int $aiCalls,
    ): array {
        $prepared = $this->preparedWork->plan($location, $decision, $packet);
        $decision['prepared_work'] = $prepared;

        $analysis = [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'data_state' => $sufficiency['state'],
            'gate' => $gate,
            'decision' => (string) $decision['decision'],
            'reason_summary' => (string) $decision['reason_summary'],
            'customer_message' => (string) $decision['customer_message'],
            'suggested_campaign_goal' => (string) $decision['suggested_campaign_goal'],
            'confidence_basis' => (string) $decision['confidence_basis'],
            'evidence_refs' => (array) $decision['evidence_refs'],
            'verification_plan' => (array) $decision['verification_plan'],
            'message_intelligence' => (array) ($decision['message_intelligence'] ?? []),
            'prepared_work' => $prepared,
            'evidence' => $packet,
        ];

        $this->persist($location, $fingerprint, $analysis, $status, $aiResult);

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
         * usable analysis, and never invents a new one.
         */
        $decision = is_array($stored?->payload) && $stored->status !== ReviewGrowthAnalysis::STATUS_FAILED
            ? $stored->payload
            : array_merge($this->deterministicDecision($packet, $sufficiency, $gate), [
                'decision' => self::DECISION_MONITOR,
                'reason_summary' => 'analysis_unavailable',
                'customer_message' => __('Nothing to do right now — Greplio is monitoring.'),
            ]);

        $this->persistFailure($location, $fingerprint, $reason, $result);

        return $this->result($location, self::STATUS_FAILED, $packet, $sufficiency, $gate, $fingerprint, $decision, 1, [$reason], $result, $stored);
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    private function persist(Location $location, string $fingerprint, array $analysis, string $status, ?GreplioAiResult $result): void
    {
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
                'gate_outcome' => $analysis['gate']['outcome'] ?? null,
                'reason_summary' => $analysis['reason_summary'] ?? null,
                'customer_message' => $analysis['customer_message'] ?? null,
                'recommended_channel' => $analysis['message_intelligence']['channel'] ?? null,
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
                'failure_reason' => null,
                'generated_at' => now(),
            ],
        );
    }

    private function persistFailure(Location $location, string $fingerprint, string $reason, ?GreplioAiResult $result): void
    {
        ReviewGrowthAnalysis::query()->updateOrCreate(
            ['location_id' => $location->id],
            [
                'tenant_id' => $location->tenant_id,
                'prompt_version' => self::PROMPT_VERSION,
                'playbook_version' => ReviewGrowthPlaybook::VERSION,
                'context_fingerprint' => $fingerprint,
                'status' => ReviewGrowthAnalysis::STATUS_FAILED,
                'provider' => $result?->provider,
                'model' => $result?->model,
                'input_tokens' => $result?->inputTokens,
                'output_tokens' => $result?->outputTokens,
                'reasoning_tokens' => $result?->reasoningTokens,
                'latency_ms' => $result?->latencyMs,
                'request_id' => $result?->requestId,
                'failure_reason' => $reason,
                'generated_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $decision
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
        array $decision,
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
            'decision' => $decision,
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
