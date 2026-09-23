<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityActionRelevance;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilityLifecycle;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;

/**
 * Step 31D — the production pipeline behind Local Visibility.
 *
 * measurement completed
 *   → rebuild the eligible measurement context
 *   → refresh explanatory intelligence only when its fingerprint changed
 *   → run the Action Manager (reuse when unchanged: 0 paid calls)
 *   → deterministic relevance gate + exact target validation
 *   → persist the canonical customer decision
 *   → verification lifecycle
 *
 * The page, the drawer and any list only ever READ the persisted result, so no
 * provider or AI call can happen because a customer clicked something.
 */
class LocalVisibilityCustomerDecisionService
{
    public function __construct(
        private readonly LocalVisibilityPortfolioService $portfolio,
        private readonly LocalVisibilityActionManager $manager,
        private readonly LocalVisibilityActionManagerEvidence $evidence,
        private readonly LocalVisibilityAuthorizedTargetResolver $targets,
        private readonly LocalVisibilityActionResultVerificationService $verification,
        private readonly LocalVisibilityMetricsService $metrics,
    ) {}

    /**
     * Run the pipeline for one location (queued / command only).
     *
     * @param  array{refresh_action?: bool, refresh_intelligence?: bool}  $options
     * @return array<string, mixed>
     */
    public function refresh(Location $location, array $options = []): array
    {
        $decision = $this->manager->decide($location, ['refresh' => (bool) ($options['refresh_action'] ?? false)]);
        $payload = (array) ($decision['payload'] ?? []);
        $packet = $this->evidence->packet($location);

        $intelligenceRefreshed = false;

        if ((bool) ($options['refresh_intelligence'] ?? true)) {
            $metrics = $this->metrics->forLocation($location);
            $engine = app(LocalVisibilityIntelligenceEngine::class);

            if ($engine->storedState($location, $metrics) === LocalVisibilityIntelligenceEngine::STATE_STALE) {
                $engine->analyze($location, $metrics, true);
                $intelligenceRefreshed = true;
            }
        }

        /* The authoritative customer contract (gate + exact target validation). */
        $customer = $this->portfolio->customerDecision($location);
        $relevance = (array) ($customer['action_relevance'] ?? []);
        $action = $customer['business_action'] ?? null;
        $validatedTarget = $action === null
            ? null
            : $this->targets->resolve($location, $action);

        if ($action !== null && $validatedTarget !== null && ! $validatedTarget['valid']) {
            /* A dead/foreign/completed target is never rendered as a CTA. */
            $action = null;
            $relevance['action_relevance_status'] = GreplioLocalVisibilityActionRelevance::UNSUPPORTED;
            $relevance['action_relevance_reason'] = 'target_no_longer_actionable:'.$validatedTarget['reason'];
            $relevance['action'] = null;
            $customer['business_action'] = null;
            $customer['customer_status'] = GreplioLocalVisibilityCustomerStatus::MONITORING;
            $customer['primary_customer_message'] = __('Nothing to change right now');
            $customer['business_decision'] = GreplioLocalVisibilityDecision::NO_ACTION_MONITOR;
        }

        $row = $this->persist($location, $decision, $payload, $customer, $relevance, $validatedTarget, $intelligenceRefreshed);

        /*
         * Deterministic convergence: the first contract pass runs before the
         * freshly persisted decision is guaranteed to be readable as current,
         * so the pipeline re-reads once and re-persists when the authorized
         * action has changed. Same run, no extra AI call.
         */
        $recheck = $this->portfolio->customerDecision($location);
        $recheckAction = $recheck['business_action'] ?? null;
        $recheckRelevance = (array) ($recheck['action_relevance'] ?? []);

        if ($recheckAction !== null && ($row->authorized_action_type === null || $row->target_id !== ($recheckAction['target_id'] ?? null))) {
            $row = $this->persist($location, $decision, $payload, $recheck, $recheckRelevance, $this->targets->resolve($location, $recheckAction), $intelligenceRefreshed);
        }

        $verification = $this->verification->refresh($location);

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'ai_calls' => (int) ($decision['ai_calls'] ?? 0),
            'action_status' => (string) ($decision['status'] ?? ''),
            'intelligence_refreshed' => $intelligenceRefreshed,
            'context_fingerprint' => (string) $row->context_fingerprint,
            'customer_status' => (string) $row->customer_status,
            'customer_title' => (string) $row->customer_title,
            'authorized_action_type' => $row->authorized_action_type,
            'target_type' => $row->target_type,
            'target_id' => $row->target_id,
            'cta_url' => $row->cta_url,
            'relevance_status' => $row->action_relevance_status,
            'verification' => $verification,
            'usage' => $decision['usage'] ?? null,
        ];
    }

    /**
     * The persisted decision for one location, only while its fingerprint is
     * still current. Pure reads: safe on a page render.
     *
     * @return array<string, mixed>|null
     */
    public function current(Location $location): ?array
    {
        $row = $this->stored($location);

        if ($row === null || $row->status !== LocalVisibilityActionDecision::STATUS_OK || ! is_array($row->payload)) {
            return null;
        }

        if ($row->context_fingerprint !== $this->manager->fingerprint($this->evidence->packet($location))) {
            return null;
        }

        return $row->toArray();
    }

    public function stored(Location $location): ?LocalVisibilityActionDecision
    {
        return LocalVisibilityActionDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $customer
     * @param  array<string, mixed>  $relevance
     * @param  array<string, mixed>|null  $target
     */
    private function persist(
        Location $location,
        array $decision,
        array $payload,
        array $customer,
        array $relevance,
        ?array $target,
        bool $intelligenceRefreshed,
    ): LocalVisibilityActionDecision {
        $existing = $this->stored($location);
        $fingerprint = (string) ($decision['context_fingerprint'] ?? '');
        $changed = $existing !== null && $existing->context_fingerprint !== $fingerprint;
        $action = $customer['business_action'] ?? null;
        $experiment = (array) ($payload['recommended_experiment'] ?? []);

        LocalVisibilityActionDecision::query()->updateOrCreate(
            ['tenant_id' => $location->tenant_id, 'location_id' => $location->id],
            [
                'prompt_version' => LocalVisibilityActionManager::PROMPT_VERSION,
                'playbook_version' => LocalVisibilityGrowthPlaybook::VERSION,
                'context_fingerprint' => $fingerprint,
                'status' => LocalVisibilityActionDecision::STATUS_OK,
                'decision' => (string) ($customer['business_decision'] ?? GreplioLocalVisibilityDecision::NO_ACTION_MONITOR),
                'capability' => (string) ($action['capability'] ?? GreplioLocalVisibilityCapability::NO_ACTION),
                'payload' => $payload,
                /* Canonical customer contract. */
                'customer_status' => (string) ($customer['customer_status'] ?? GreplioLocalVisibilityCustomerStatus::MONITORING),
                'customer_title' => (string) ($customer['primary_customer_message'] ?? ''),
                'customer_reason' => (string) ($customer['next_step']['why'] ?? ''),
                'secondary_greplio_status' => (string) ($customer['secondary_greplio_status'] ?? ''),
                'candidate_action_type' => (string) ($experiment['action_type'] ?? ''),
                'authorized_action_type' => $action === null ? null : (string) ($action['action_type'] ?? ''),
                'action_relevance_status' => (string) ($relevance['action_relevance_status'] ?? 'NO_CANDIDATE'),
                'action_relevance_reason' => (string) ($relevance['action_relevance_reason'] ?? ''),
                'action_evidence_refs' => (array) ($relevance['action_evidence_refs'] ?? []),
                'playbook_basis' => (string) ($relevance['playbook_basis'] ?? ''),
                'target_type' => $action === null ? null : ($target['target_type'] ?? $action['target_type'] ?? null),
                'target_id' => $action === null ? null : ($target['target_id'] ?? $action['target_id'] ?? null),
                'cta_url' => $action === null ? null : ($target['url'] ?? null),
                'verification_plan' => (array) ($payload['verification_plan'] ?? []),
                'baseline_snapshot' => $action === null
                    ? ($existing?->baseline_snapshot)
                    : ($existing?->baseline_snapshot ?? $this->verification->baselineFor($location)),
                'lifecycle_state' => $this->lifecycleFor($customer, $action),
                'superseded_at' => $changed ? now() : $existing?->superseded_at,
                'provider' => $decision['provider'] ?? $existing?->provider,
                'model' => $decision['model'] ?? $existing?->model,
                'generated_at' => $intelligenceRefreshed ? $existing?->generated_at : now(),
                'failure_reason' => null,
            ],
        );

        /** @var LocalVisibilityActionDecision $row */
        $row = $this->stored($location);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $customer
     * @param  array<string, mixed>|null  $action
     */
    private function lifecycleFor(array $customer, ?array $action): string
    {
        $status = (string) ($customer['customer_status'] ?? GreplioLocalVisibilityCustomerStatus::MONITORING);
        $kind = (string) ($customer['next_step']['kind'] ?? GreplioLocalVisibilityActionKind::MONITORING);

        return match (true) {
            $status === GreplioLocalVisibilityCustomerStatus::ACTION_READY && $action !== null => GreplioLocalVisibilityLifecycle::READY_FOR_YOU,
            $status === GreplioLocalVisibilityCustomerStatus::GATHERING_DATA => GreplioLocalVisibilityLifecycle::GREPLIO_MONITORING,
            $kind === GreplioLocalVisibilityActionKind::CUSTOMER_BUSINESS_ACTION => GreplioLocalVisibilityLifecycle::READY_FOR_YOU,
            default => GreplioLocalVisibilityLifecycle::GREPLIO_MONITORING,
        };
    }
}
