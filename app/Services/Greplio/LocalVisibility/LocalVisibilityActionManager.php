<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioAiTask;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityConfidence;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilityLifecycle;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 31C — Local Visibility Action Manager (shadow).
 *
 * A higher-level decision layer on top of the Step 31A/4B stack: it asks
 * "is there a real visibility problem, does anything need to be done, what is
 * the single best supported action, can Greplio prepare it, and when will we
 * check whether it helped?".
 *
 * Deterministic Greplio data owns every fact and the measurement-maintenance
 * split; the configured model only chooses between the allowed customer-value
 * decisions. Nothing here writes to a customer workflow: Step 31C reports what
 * Greplio WOULD prepare and where.
 */
class LocalVisibilityActionManager
{
    public const PROMPT_VERSION = 'local-visibility-action-manager:v1';

    public const STATUS_OK = 'ok';

    public const STATUS_REUSED = 'reused_current_decision';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BLOCKED = 'insufficient_context';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly LocalVisibilityActionManagerEvidence $evidence,
        private readonly LocalVisibilityActionManagerValidator $validator,
        private readonly LocalVisibilityGrowthPlaybook $playbook,
    ) {}

    /**
     * @param  array{refresh?: bool}  $options
     * @return array<string, mixed>
     */
    public function decide(Location $location, array $options = []): array
    {
        $packet = $this->evidence->packet($location);
        $fingerprint = $this->fingerprint($packet);
        $stored = $this->storedFor($location);

        if ($stored !== null
            && $stored->status === self::STATUS_OK
            && $stored->prompt_version === self::PROMPT_VERSION
            && $stored->context_fingerprint === $fingerprint
            && ! (bool) ($options['refresh'] ?? false)) {
            /*
             * Step 31C.1 — capability is Greplio's deterministic labelling, so
             * a reused decision is normalised (and re-persisted) instead of
             * keeping a stale label from an earlier contract.
             */
            $payload = $this->normaliseCapability($packet, (array) $stored->payload);
            $this->persist($location, $fingerprint, $payload, self::STATUS_OK, null, null);

            return $this->result(
                $location,
                self::STATUS_REUSED,
                $packet,
                $fingerprint,
                $payload,
                0,
                [],
                null,
                [
                    'provider' => $stored->provider,
                    'model' => $stored->model,
                    'input_tokens' => $stored->input_tokens,
                    'output_tokens' => $stored->output_tokens,
                    'reasoning_tokens' => $stored->reasoning_tokens,
                    'latency_ms' => $stored->latency_ms,
                    'request_id' => $stored->request_id,
                ],
            );
        }

        /*
         * Nothing to reason about yet: no verified market or no measurement at
         * all. Greplio does the measurement work itself; no AI is paid here.
         */
        if (! $this->hasReasoningEvidence($packet)) {
            $payload = $this->monitorPayload($packet, __('Greplio is gathering more data before deciding on any business action.'));

            return $this->result($location, self::STATUS_BLOCKED, $packet, $fingerprint, $payload, 0, []);
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::LOCAL_VISIBILITY_ACTION_MANAGER,
                [
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $this->systemPrompt((string) ($packet['location']['language'] ?? 'English')),
                        ],
                        [
                            'role' => 'user',
                            'content' => (string) json_encode($this->promptPayload($packet), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        ],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'local_visibility_action_decision',
                    'schema' => $this->responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.local_visibility_action_manager.max_output_tokens', 4000),
                ],
            );
        } catch (GreplioAiException $exception) {
            return $this->failure($location, $packet, $fingerprint, 'provider_'.$exception->errorCategory);
        } catch (Throwable) {
            return $this->failure($location, $packet, $fingerprint, 'unknown');
        }

        $structured = is_array($result->structured) ? $result->structured : $this->decode($result->content);
        $structured = $this->normaliseGreplioWork($packet, $structured);
        $structured = $this->normaliseCapability($packet, $structured);
        $validation = $this->validator->validate($packet, $structured);

        if (! $validation['ok']) {
            Log::warning('greplio.local_visibility.action_manager_validation_failed', [
                'location_id' => $location->id,
                'errors' => $validation['errors'],
            ]);

            return $this->failure($location, $packet, $fingerprint, 'validation_'.implode(',', array_slice($validation['errors'], 0, 4)), $result);
        }

        $payload = $this->payload(
            $validation['output'],
            $validation['destination'],
            $packet,
        );

        $this->persist($location, $fingerprint, $payload, self::STATUS_OK, null, $result);

        return $this->result($location, self::STATUS_OK, $packet, $fingerprint, $payload, 1, $this->usage($result), $result);
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    public function fingerprint(array $packet): string
    {
        return hash('sha256', (string) json_encode([
            self::PROMPT_VERSION,
            LocalVisibilityGrowthPlaybook::VERSION,
            $this->playbook->hash(),
            /* Geography, tracked-search set, dataset, invalidations. */
            $packet['location'],
            $packet['visibility'],
            $packet['search_quality'],
            /* Profile, reputation, content and workflow state. */
            $packet['profile'],
            $packet['reputation'],
            $packet['content'],
            $packet['workflow'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function storedFor(Location $location): ?LocalVisibilityActionDecision
    {
        return LocalVisibilityActionDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    /**
     * Step 31C.1 — the stored decision, but only while its context still
     * matches. This is a cached database read: it is safe on a page render and
     * costs no AI call.
     *
     * @return array<string, mixed>|null
     */
    public function currentDecision(Location $location): ?array
    {
        $stored = $this->storedFor($location);

        if ($stored === null
            || $stored->status !== self::STATUS_OK
            || $stored->prompt_version !== self::PROMPT_VERSION
            || ! is_array($stored->payload)) {
            return null;
        }

        $fingerprint = $this->fingerprint($this->evidence->packet($location));

        if ($stored->context_fingerprint !== $fingerprint) {
            return null;
        }

        /*
         * Capability is Greplio's deterministic labelling, so it is applied on
         * read as well: a decision stored before this rule can never tell the
         * customer "Greplio is already handling this" while also asking them to
         * approve or publish something.
         */
        return $this->normaliseCapability($this->evidence->packet($location), $stored->payload);
    }

    /**
     * Customer lifecycle vocabulary for a stored decision (Step 31D will
     * render this; Step 31C only reports it).
     *
     * @param  array<string, mixed>  $payload
     */
    public function lifecycleState(array $payload): string
    {
        $capability = (string) ($payload['recommended_experiment']['capability'] ?? GreplioLocalVisibilityCapability::NO_ACTION);

        if (($payload['decision'] ?? null) === GreplioLocalVisibilityDecision::NO_ACTION_MONITOR) {
            return GreplioLocalVisibilityLifecycle::GREPLIO_MONITORING;
        }

        return match ($capability) {
            GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE => GreplioLocalVisibilityLifecycle::READY_FOR_YOU,
            GreplioLocalVisibilityCapability::GREPLIO_ALREADY_HANDLING => GreplioLocalVisibilityLifecycle::ACTION_IN_PROGRESS,
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER => GreplioLocalVisibilityLifecycle::READY_FOR_YOU,
            default => GreplioLocalVisibilityLifecycle::GREPLIO_MONITORING,
        };
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    private function hasReasoningEvidence(array $packet): bool
    {
        return ($packet['visibility']['location_truth_state'] ?? null) === LocalVisibilityLocationTruthService::STATE_TRUSTED
            && (int) ($packet['visibility']['observations'] ?? 0) > 0;
    }

    /**
     * Categorical evidence strength, derived from the deterministic sample:
     * enough observations, a fresh dataset and no measurement failures.
     *
     * @param  array<string, mixed>  $packet
     */
    private function deterministicConfidence(array $packet): string
    {
        $observations = (int) ($packet['visibility']['observations'] ?? 0);
        $enough = (bool) ($packet['visibility']['enough_data'] ?? false);

        if (! $enough) {
            return GreplioLocalVisibilityConfidence::NOT_ENOUGH_DATA;
        }

        $healthy = (int) ($packet['visibility']['measurement_failures'] ?? 0) === 0
            && (string) ($packet['visibility']['intelligence_state'] ?? '') !== LocalVisibilityIntelligenceEngine::STATE_STALE;

        return $observations >= 2 * LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT && $healthy
            ? GreplioLocalVisibilityConfidence::ENOUGH_EVIDENCE
            : GreplioLocalVisibilityConfidence::EARLY_SIGNAL;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function result(
        Location $location,
        string $status,
        array $packet,
        string $fingerprint,
        array $payload,
        int $aiCalls,
        array $errors,
        ?GreplioAiResult $aiResult = null,
        ?array $storedUsage = null,
    ): array {
        return [
            'status' => $status,
            'ai_calls' => $aiCalls,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'context_fingerprint' => $fingerprint,
            'prompt_version' => self::PROMPT_VERSION,
            'playbook_version' => LocalVisibilityGrowthPlaybook::VERSION,
            'model' => $aiResult?->model ?? config('services.greplio.ai_manager.tasks.local_visibility_action_manager.model'),
            'provider' => $aiResult?->provider,
            'payload' => $payload,
            'system_work' => $packet['system_work'],
            'would_prepare' => $payload['would_prepare'] ?? ['target' => 'NO_ACTION', 'value' => null],
            'lifecycle_state' => $this->lifecycleState($payload),
            'errors' => $errors,
            'usage' => $aiResult !== null ? $this->usage($aiResult) : $storedUsage,
            /* Raw model text is kept for the shadow artifact only. */
            'raw_output' => $aiResult?->content,
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $destination
     * @return array<string, mixed>
     */
    private function payload(array $output, array $destination, array $packet): array
    {
        $experiment = (array) $output['recommended_experiment'];

        return [
            'decision' => (string) $output['decision'],
            'headline' => (string) $output['headline'],
            'plain_language_problem' => (string) $output['plain_language_problem'],
            'evidence' => array_values(array_slice((array) $output['evidence'], 0, 3)),
            'recommended_experiment' => [
                'action_type' => (string) $experiment['action_type'],
                'title' => (string) $experiment['title'],
                'why_now' => (string) $experiment['why_now'],
                'capability' => (string) $experiment['capability'],
                'destination' => (string) ($experiment['destination'] ?? ''),
                'preparation_allowed' => (bool) ($experiment['preparation_allowed'] ?? false),
                'existing_workflow_id' => $experiment['existing_workflow_id'] ?? null,
            ],
            'greplio_doing_now' => array_values((array) $output['greplio_doing_now']),
            'needs_customer' => (bool) $output['needs_customer'],
            'verification_plan' => [
                'recheck_after_cycles' => max(1, (int) $output['verification_plan']['recheck_after_cycles']),
                'what_will_be_compared' => (string) $output['verification_plan']['what_will_be_compared'],
                'baseline_summary' => (string) $output['verification_plan']['baseline_summary'],
            ],
            /*
             * Evidence strength is deterministic, never a model judgement:
             * the AI may not upgrade a thin sample to "enough evidence".
             */
            'confidence_state' => $this->deterministicConfidence($packet),
            'model_confidence_state' => (string) $output['confidence_state'],
            'system_work' => $packet['system_work'],
            'would_prepare' => [
                'target' => (string) $destination['target'],
                'value' => $destination['value'] ?? null,
                'action_type' => (string) $experiment['action_type'],
                'title' => (string) $experiment['title'],
                'preparation_allowed' => (bool) ($experiment['preparation_allowed'] ?? false),
            ],
            'prepared_in_shadow' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function monitorPayload(array $packet, string $problem): array
    {
        return [
            'decision' => GreplioLocalVisibilityDecision::NO_ACTION_MONITOR,
            'headline' => (string) __('No action needed from you right now.'),
            'plain_language_problem' => $problem,
            'evidence' => array_slice(array_map(
                fn (array $work): string => (string) ($work['why'] ?? ''),
                (array) $packet['system_work'],
            ), 0, 3),
            'recommended_experiment' => [
                'action_type' => LocalVisibilityActionManagerValidator::ACTION_NONE,
                'title' => (string) __('Nothing to change yet'),
                'why_now' => (string) __('The measurement evidence is not strong enough yet.'),
                'capability' => GreplioLocalVisibilityCapability::NO_ACTION,
                'destination' => 'NO_ACTION',
                'preparation_allowed' => false,
                'existing_workflow_id' => null,
            ],
            'greplio_doing_now' => array_values(array_map(
                fn (array $work): string => (string) ($work['customer_message'] ?? ''),
                (array) $packet['system_work'],
            )),
            'needs_customer' => false,
            'verification_plan' => [
                'recheck_after_cycles' => 1,
                'what_will_be_compared' => (string) __('The next weekly measurements against today\'s baseline.'),
                'baseline_summary' => (string) __('The current sampled positions and states.'),
            ],
            'confidence_state' => GreplioLocalVisibilityConfidence::NOT_ENOUGH_DATA,
            'system_work' => $packet['system_work'],
            'would_prepare' => ['target' => 'NO_ACTION', 'value' => null, 'action_type' => LocalVisibilityActionManagerValidator::ACTION_NONE, 'title' => '', 'preparation_allowed' => false],
            'prepared_in_shadow' => false,
        ];
    }

    /**
     * Greplio's own work is never model-authored: only the deterministic
     * system-work messages may appear in greplio_doing_now.
     *
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function normaliseGreplioWork(array $packet, array $output): array
    {
        $allowed = array_values(array_filter(array_map(
            fn (array $work): string => (string) ($work['customer_message'] ?? ''),
            (array) $packet['system_work'],
        )));

        $output['greplio_doing_now'] = array_values(array_intersect((array) ($output['greplio_doing_now'] ?? []), $allowed));

        return $output;
    }

    /**
     * Step 31C.1 — capability is derived from the deterministic state, not from
     * the model's labelling: "Greplio is already handling this" can never mean
     * "the customer must approve or publish something".
     *
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function normaliseCapability(array $packet, array $output): array
    {
        $decision = (string) ($output['decision'] ?? '');
        $needsCustomer = (bool) ($output['needs_customer'] ?? false);
        $preparedWaiting = (int) ($packet['content']['prepared_waiting'] ?? 0);
        $underway = (bool) ($packet['workflow']['action_underway'] ?? false);

        $capability = match (true) {
            $decision === GreplioLocalVisibilityDecision::NO_ACTION_MONITOR => GreplioLocalVisibilityCapability::NO_ACTION,
            $decision === GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED => GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            $needsCustomer => GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            $preparedWaiting > 0 && $underway => GreplioLocalVisibilityCapability::GREPLIO_ALREADY_HANDLING,
            default => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
        };

        if (is_array($output['recommended_experiment'] ?? null)) {
            $output['recommended_experiment']['capability'] = $capability;
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function promptPayload(array $packet): array
    {
        return [
            /* Compact playbook: the rules themselves live in the system prompt. */
            'playbook' => [
                'version' => LocalVisibilityGrowthPlaybook::VERSION,
                'authority' => $this->playbook->guidance()['authority'],
                'decision_order' => $this->playbook->guidance()['decision_order'],
            ],
            'evidence' => $this->slimEvidence($packet),
            'instruction' => 'Choose exactly one decision for this location. Use only the supplied evidence. Measurement maintenance is Greplio work and is already listed in system_work: never ask the customer to do it.',
        ];
    }

    /**
     * The model only needs the facts, not Greplio's internal allow-lists or
     * grounding vocabulary, so the prompt stays small and the reasoning budget
     * is spent on the decision instead of on restating the schema.
     *
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function slimEvidence(array $packet): array
    {
        unset(
            $packet['allowed_decisions'],
            $packet['allowed_capabilities'],
            $packet['allowed_action_types'],
            $packet['profile']['grounding_terms'],
        );

        return $packet;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function failure(Location $location, array $packet, string $fingerprint, string $reason, ?GreplioAiResult $result = null): array
    {
        $this->persist($location, $fingerprint, null, LocalVisibilityActionDecision::STATUS_FAILED, $reason, $result);

        /* Last-good behaviour: a failure never erases a usable decision. */
        $stored = $this->storedFor($location);
        $payload = is_array($stored?->payload) ? $stored->payload : $this->monitorPayload($packet, __('Greplio could not refresh the decision for this location yet.'));

        return $this->result($location, self::STATUS_FAILED, $packet, $fingerprint, $payload, 1, [$reason], $result);
    }

    private function decode(string $content): array
    {
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(GreplioAiResult $result): array
    {
        return [
            'provider' => $result->provider,
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'latency_ms' => $result->latencyMs,
            'request_id' => $result->requestId,
        ];
    }

    private function systemPrompt(string $language): string
    {
        return implode("\n", [
            "You are Greplio's Local Growth Manager.",
            '',
            'Your job is not to describe SEO data. Your job is to decide whether the business should',
            'do anything now, and if so, the single highest-value low-risk action that Greplio can help',
            'perform. Return ONLY a JSON object matching the supplied schema.',
            '',
            'Rules:',
            '- Use only the supplied measured visibility evidence and verified Greplio business context.',
            '- If the evidence is too weak, choose NO_ACTION_MONITOR. That is a successful outcome.',
            '- If a useful intervention is supported, recommend exactly one action. Never return a list',
            '  of tasks and never return more than one recommended_experiment.',
            '- Do not claim that an action caused, will cause, or will improve a Google ranking. Local',
            '  results depend on relevance, distance and prominence, and the exact weighting is unknown.',
            '- Never manufacture services, business facts, competitor motives or ranking causes.',
            '- Prefer doing work for the customer over assigning them another task.',
            '- Measurement maintenance (refreshing measurements, replacing a malformed tracked search,',
            '  adding a missing area measurement, waiting for more data, monitoring the next cycle) is',
            '  Greplio work. It is listed in system_work with the exact customer wording: copy those',
            '  strings into greplio_doing_now and never present them as customer tasks.',
            '- decision must be one of the allowed_decisions; recommended_experiment.capability one of',
            '  the allowed_capabilities; recommended_experiment.action_type one of the allowed',
            '  action types.',
            '- FIX_PROFILE is allowed only when an existing verified issue in profile.open_issues',
            '  plausibly overlaps the visibility opportunity. Set existing_workflow_id to that issue id.',
            '  Never invent a profile issue from visibility data alone, and never recommend one merely',
            '  because a position declined: the verified issue (and any prepared work) is the reason.',
            '- capability semantics: GREPLIO_CAN_PREPARE means Greplio will prepare it;',
            '  GREPLIO_ALREADY_HANDLING means Greplio is doing it and the customer has nothing to approve',
            '  (needs_customer must then be false); NEEDS_CUSTOMER means the owner must act or approve',
            '  (needs_customer must then be true). Anything the owner must publish or approve is',
            '  NEEDS_CUSTOMER, never GREPLIO_ALREADY_HANDLING.',
            '- PREPARE_CONTENT is allowed only when the topic is grounded in the supplied evidence',
            '  (verified category, business name, city, or a tracked search) and no similar content is',
            '  already prepared. Set existing_workflow_id to the grounded topic. Greplio only prepares',
            '  drafts; nothing is published.',
            '- START_REVIEW_GROWTH is allowed only when reputation.supported_prominence_gap is true. It',
            '  must never turn into "get more positive reviews".',
            '- CUSTOMER_INFO_REQUIRED is rare: use it only when Greplio genuinely cannot act safely',
            '  without information from the business.',
            '- Every number you write must appear in the evidence. Never invent a position, rating,',
            '  review count or date.',
            '- verification_plan.recheck_after_cycles is the number of weekly measurement cycles',
            '  Greplio will wait before comparing; what_will_be_compared and baseline_summary must',
            '  describe the deterministic comparison, and must not promise a causal result.',
            '- confidence_state is one of ENOUGH_EVIDENCE, EARLY_SIGNAL, NOT_ENOUGH_DATA. Never output a',
            '  numeric confidence score.',
            '- Keep headline and plain_language_problem short and business-friendly; evidence holds at',
            '  most three short measured facts.',
            '- When visibility.comparison_available is false (for example only one eligible tracked',
            '  search), never compare searches: say the broader comparison is not available yet and',
            '  never invent a second search to compare against.',
            '- Write plain sentences only: never expose an internal field name or key (no',
            '  "supported_prominence_gap", no snake_case tokens) in customer-facing text.',
            '- Write in '.$language.'.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'decision',
                'headline',
                'plain_language_problem',
                'evidence',
                'recommended_experiment',
                'greplio_doing_now',
                'needs_customer',
                'verification_plan',
                'confidence_state',
            ],
            'properties' => [
                'decision' => ['type' => 'string', 'enum' => GreplioLocalVisibilityDecision::supported()],
                'headline' => ['type' => 'string'],
                'plain_language_problem' => ['type' => 'string'],
                'evidence' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string']],
                'recommended_experiment' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['action_type', 'title', 'why_now', 'capability', 'destination', 'preparation_allowed', 'existing_workflow_id'],
                    'properties' => [
                        'action_type' => ['type' => 'string', 'enum' => LocalVisibilityActionManagerValidator::allowedActionTypes()],
                        'title' => ['type' => 'string'],
                        'why_now' => ['type' => 'string'],
                        'capability' => ['type' => 'string', 'enum' => GreplioLocalVisibilityCapability::supported()],
                        'destination' => ['type' => 'string'],
                        'preparation_allowed' => ['type' => 'boolean'],
                        'existing_workflow_id' => ['type' => ['string', 'null']],
                    ],
                ],
                'greplio_doing_now' => ['type' => 'array', 'items' => ['type' => 'string']],
                'needs_customer' => ['type' => 'boolean'],
                'verification_plan' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['recheck_after_cycles', 'what_will_be_compared', 'baseline_summary'],
                    'properties' => [
                        'recheck_after_cycles' => ['type' => 'integer'],
                        'what_will_be_compared' => ['type' => 'string'],
                        'baseline_summary' => ['type' => 'string'],
                    ],
                ],
                'confidence_state' => ['type' => 'string', 'enum' => GreplioLocalVisibilityConfidence::supported()],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function persist(
        Location $location,
        string $fingerprint,
        ?array $payload,
        string $status,
        ?string $failureReason,
        ?GreplioAiResult $result = null,
    ): void {
        $existing = $this->storedFor($location);

        LocalVisibilityActionDecision::query()->updateOrCreate(
            ['tenant_id' => $location->tenant_id, 'location_id' => $location->id],
            [
                'prompt_version' => self::PROMPT_VERSION,
                'playbook_version' => LocalVisibilityGrowthPlaybook::VERSION,
                'context_fingerprint' => $fingerprint,
                /*
                 * Last-good behaviour: keep a usable payload when a refresh
                 * fails, and record the failure beside it.
                 */
                'status' => $payload !== null ? self::STATUS_OK : ($existing?->payload !== null ? self::STATUS_OK : self::STATUS_FAILED),
                'decision' => $payload['decision'] ?? $existing?->decision,
                'capability' => $payload['recommended_experiment']['capability'] ?? $existing?->capability,
                'payload' => $payload ?? $existing?->payload,
                'provider' => $result?->provider ?? $existing?->provider,
                'model' => $result?->model ?? $existing?->model,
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
}
