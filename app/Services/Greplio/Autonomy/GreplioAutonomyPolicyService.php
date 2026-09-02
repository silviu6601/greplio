<?php

namespace App\Services\Greplio\Autonomy;

use App\Constants\GreplioActionRiskClass;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioCapability;
use App\Constants\GreplioExecutionDecision;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 10A — deterministic autonomy policy engine.
 *
 * Resolves GLOBAL DEFAULT → TENANT POLICY → LOCATION OVERRIDE, classifies
 * actions, checks V1 capability support, limits, and pause state. NO AI, no
 * provider transport. Compliance controls (consent/suppression/cooldown/
 * gating/quiet hours) are never bypassed by any decision here.
 */
class GreplioAutonomyPolicyService
{
    public const POLICY_SOURCE_GLOBAL_DEFAULT = 'global_default';

    public const POLICY_SOURCE_TENANT = 'tenant_policy';

    public const POLICY_SOURCE_LOCATION_OVERRIDE = 'location_override';

    public const POLICY_SOURCE_PAUSED = 'paused';

    public function __construct(
        private readonly GreplioTrustRecordService $trust,
        private readonly GreplioEntitlementService $entitlements,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function effectivePolicy(Tenant $tenant, ?Location $location, string $actionType, ?Carbon $now = null): array
    {
        $now = $now ?? now();

        $pausedTenant = GreplioAutonomyPolicy::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('location_id')
            ->where('mode', GreplioAutonomyMode::PAUSED)
            ->get();
        $pausedLocation = $location !== null
            ? GreplioAutonomyPolicy::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('mode', GreplioAutonomyMode::PAUSED)
                ->get()
            : collect();

        $tenantPaused = $pausedTenant->contains(fn (GreplioAutonomyPolicy $policy): bool => $policy->action_type === '*' || $policy->action_type === $actionType);
        $locationPaused = $pausedLocation->contains(fn (GreplioAutonomyPolicy $policy): bool => $policy->action_type === '*' || $policy->action_type === $actionType);

        if ($locationPaused || $tenantPaused) {
            return $this->policyResult(
                $tenant,
                $location,
                $actionType,
                GreplioAutonomyMode::PAUSED,
                $locationPaused ? self::POLICY_SOURCE_LOCATION_OVERRIDE : self::POLICY_SOURCE_TENANT,
                null,
                $now,
            );
        }

        $tenantPolicy = GreplioAutonomyPolicy::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('location_id')
            ->where('action_type', $actionType)
            ->where('enabled', true)
            ->latest('id')
            ->first();

        $locationPolicy = $location !== null
            ? GreplioAutonomyPolicy::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('action_type', $actionType)
                ->where('enabled', true)
                ->latest('id')
                ->first()
            : null;

        if ($locationPolicy !== null) {
            return $this->policyResult($tenant, $location, $actionType, (string) $locationPolicy->mode, self::POLICY_SOURCE_LOCATION_OVERRIDE, $locationPolicy, $now);
        }

        if ($tenantPolicy !== null) {
            return $this->policyResult($tenant, $location, $actionType, (string) $tenantPolicy->mode, self::POLICY_SOURCE_TENANT, $tenantPolicy, $now);
        }

        return $this->policyResult($tenant, $location, $actionType, $this->globalDefaultMode($actionType), self::POLICY_SOURCE_GLOBAL_DEFAULT, null, $now);
    }

    /**
     * Full execution decision contract (item 17).
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function decide(
        Tenant $tenant,
        ?Location $location,
        string $actionType,
        array $context = [],
        ?Carbon $now = null,
    ): array {
        $now = $now ?? now();
        $riskClass = $this->riskClass($actionType);
        $policy = $this->effectivePolicy($tenant, $location, $actionType, $now);

        $base = [
            'action_type' => $actionType,
            'action_owner' => $context['action_owner'] ?? $this->defaultOwner($actionType),
            'resource_type' => $context['resource_type'] ?? null,
            'resource_id' => $context['resource_id'] ?? null,
            'location_id' => $location?->id,
            'risk_class' => $riskClass,
            'effective_policy' => $policy,
            'policy_source' => $policy['source'],
            'requires_human' => false,
            'can_execute_now' => false,
            'trust_correlation_id' => $context['correlation_id'] ?? Str::uuid()->toString(),
            'limit_state' => 'not_checked',
        ];

        if (! (bool) config('services.greplio.autonomy.enabled', false) && $policy['mode'] === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS) {
            return $this->decision(
                $base,
                GreplioExecutionDecision::BLOCKED,
                'Global autonomy gate is disabled (GREPLIO_AUTONOMY_ENABLED).',
                null,
            );
        }

        if ($policy['mode'] === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS
            && ! $this->entitlements->canUse($tenant, GreplioCapability::AUTONOMY)) {
            return $this->decision(
                $base,
                GreplioExecutionDecision::BLOCKED,
                'Autonomy is not included in your current plan.',
                'plan_not_entitled',
            );
        }

        if ($policy['mode'] === GreplioAutonomyMode::PAUSED) {
            return $this->decision($base, GreplioExecutionDecision::BLOCKED, 'Automation is paused for this tenant or location.', 'paused');
        }

        $supported = $this->supportedModes($actionType);
        if (! in_array($policy['mode'], $supported, true)) {
            return $this->decision($base, GreplioExecutionDecision::UNSUPPORTED, 'This action type does not support the configured autonomy level in V1.', null);
        }

        if ($policy['mode'] === GreplioAutonomyMode::MANUAL_ONLY) {
            return $this->decision($base, GreplioExecutionDecision::PREPARE_ONLY, 'Configured as manual only; Greplio may observe and prepare but not execute.', null);
        }

        if ($policy['mode'] === GreplioAutonomyMode::APPROVAL_REQUIRED) {
            return $this->decision($base, GreplioExecutionDecision::APPROVAL_REQUIRED, 'This action requires explicit human approval.', null, true);
        }

        if ($policy['mode'] === GreplioAutonomyMode::AUTO_PREPARE) {
            return $this->decision($base, GreplioExecutionDecision::PREPARE_ONLY, 'Configured to prepare automatically; execution still requires approval.', null);
        }

        // AUTO_EXECUTE_WITH_LIMITS: standing customer authorization.
        $limitState = $this->limitState($tenant, $location, $actionType, $policy, (int) ($context['planned_count'] ?? 1), $now);

        if ($limitState !== null) {
            return $this->decision($base, GreplioExecutionDecision::BLOCKED, 'Autonomous action limit reached; deferred.', $limitState);
        }

        $managerState = $this->managerState($actionType, $context);
        if ($managerState !== null) {
            return $this->decision($base, GreplioExecutionDecision::BLOCKED, $managerState['reason'], $managerState['limit_state'] ?? null);
        }

        return $this->decision(
            $base,
            GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION,
            'Standing customer policy authorizes automatic execution within configured limits.',
            null,
            false,
            true,
        );
    }

    /**
     * Save or update a policy row and record a POLICY_CHANGED trust event.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function setPolicy(Tenant $tenant, User $actor, array $attributes): GreplioAutonomyPolicy
    {
        $policy = GreplioAutonomyPolicy::query()->firstOrNew([
            'tenant_id' => $tenant->id,
            'location_id' => $attributes['location_id'] ?? null,
            'action_type' => $attributes['action_type'],
        ]);

        $wasNew = ! $policy->exists;
        $oldMode = $policy->mode;
        $policy->fill([
            'mode' => $attributes['mode'],
            'enabled' => $attributes['enabled'] ?? true,
            'limits' => $attributes['limits'] ?? $policy->limits,
            'created_by_user_id' => $wasNew ? $actor->id : $policy->created_by_user_id,
            'updated_by_user_id' => $actor->id,
        ]);
        $policy->save();

        $this->trust->record(
            $tenant,
            (string) $policy->action_type,
            GreplioTrustEventType::POLICY_CHANGED,
            $policy->location_id,
            'autonomy',
            'autonomy_policy',
            (int) $policy->id,
            null,
            $actor,
            GreplioTrustActorType::USER,
            $policy,
            $wasNew ? 'Policy created.' : 'Policy updated: '.$oldMode.' → '.$policy->mode.'.',
            null,
            null,
            null,
            [
                'change' => $wasNew ? 'created' : 'updated',
                'old_mode' => $oldMode,
                'new_mode' => (string) $policy->mode,
                'scope' => $policy->location_id === null ? 'tenant' : 'location:'.$policy->location_id,
            ],
        );

        return $policy;
    }

    /**
     * @return array<string, string>
     */
    public static function riskClass(string $actionType): string
    {
        return match ($actionType) {
            GreplioActionType::INTERNAL_ANALYSIS,
            GreplioActionType::CONTENT_PREPARATION,
            GreplioActionType::REVIEW_REPLY_PREPARATION,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_PREPARATION,
            GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION,
            GreplioActionType::PROFILE_SUGGESTION_PREPARATION => GreplioActionRiskClass::SAFE_INTERNAL,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND => GreplioActionRiskClass::LOW_RISK_EXTERNAL,
            GreplioActionType::GOOGLE_POST_PUBLICATION => GreplioActionRiskClass::PUBLIC_CONTENT,
            GreplioActionType::REVIEW_REPLY_PUBLICATION => GreplioActionRiskClass::SENSITIVE_PUBLIC_RESPONSE,
            GreplioActionType::GBP_PROFILE_MUTATION => GreplioActionRiskClass::PROFILE_MUTATION,
            default => GreplioActionRiskClass::DESTRUCTIVE_UNSUPPORTED,
        };
    }

    /**
     * V1 supported modes per action type. High-risk actions can never
     * auto-execute, regardless of what the customer requests.
     *
     * @return array<int, string>
     */
    public static function supportedModes(string $actionType): array
    {
        $all = [
            GreplioAutonomyMode::MANUAL_ONLY,
            GreplioAutonomyMode::AUTO_PREPARE,
            GreplioAutonomyMode::APPROVAL_REQUIRED,
            GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ];

        if (in_array($actionType, [
            GreplioActionType::REVIEW_REPLY_PUBLICATION,
            GreplioActionType::GBP_PROFILE_MUTATION,
        ], true)) {
            return [
                GreplioAutonomyMode::MANUAL_ONLY,
                GreplioAutonomyMode::APPROVAL_REQUIRED,
            ];
        }

        return $all;
    }

    /**
     * Conservative global default per action type.
     */
    private function globalDefaultMode(string $actionType): string
    {
        return match ($actionType) {
            GreplioActionType::INTERNAL_ANALYSIS,
            GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            GreplioActionType::CONTENT_PREPARATION,
            GreplioActionType::REVIEW_REPLY_PREPARATION,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_PREPARATION,
            GreplioActionType::PROFILE_SUGGESTION_PREPARATION => GreplioAutonomyMode::AUTO_PREPARE,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            GreplioActionType::GOOGLE_POST_PUBLICATION,
            GreplioActionType::REVIEW_REPLY_PUBLICATION => GreplioAutonomyMode::APPROVAL_REQUIRED,
            GreplioActionType::GBP_PROFILE_MUTATION => GreplioAutonomyMode::MANUAL_ONLY,
            default => GreplioAutonomyMode::MANUAL_ONLY,
        };
    }

    private function defaultOwner(string $actionType): string
    {
        return match ($actionType) {
            GreplioActionType::GOOGLE_POST_PUBLICATION => 'google_content_manager',
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_PREPARATION => 'review_growth',
            GreplioActionType::REVIEW_REPLY_PUBLICATION,
            GreplioActionType::REVIEW_REPLY_PREPARATION => 'review_manager',
            GreplioActionType::GBP_PROFILE_MUTATION => 'profile_health',
            default => 'greplio',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function policyResult(
        Tenant $tenant,
        ?Location $location,
        string $actionType,
        string $mode,
        string $source,
        ?GreplioAutonomyPolicy $row,
        Carbon $now,
    ): array {
        return [
            'action_type' => $actionType,
            'mode' => $mode,
            'source' => $source,
            'policy_id' => $row?->id,
            'scope' => $row?->location_id === null ? 'tenant' : 'location',
            'location_id' => $location?->id,
            'limits' => $row?->limits ?? [],
            'resolved_at' => $now->toISOString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function decision(array $base, string $decision, string $reason, ?string $limitState, bool $requiresHuman = false, bool $canExecuteNow = false): array
    {
        return [
            ...$base,
            'execution_decision' => $decision,
            'decision_reason' => $reason,
            'limit_state' => $limitState,
            'requires_human' => $requiresHuman,
            'can_execute_now' => $canExecuteNow,
        ];
    }

    /**
     * Returns a limit-state string when a limit is exhausted, else null.
     *
     * @param  array<string, mixed>  $policy
     */
    private function limitState(Tenant $tenant, ?Location $location, string $actionType, array $policy, int $plannedCount, Carbon $now): ?string
    {
        $limits = $policy['limits'] ?? [];
        $defaults = config('services.greplio.autonomy.default_limits', []);
        $dailyLimit = (int) ($limits['daily_limit'] ?? $defaults['daily_review_requests'] ?? 200);
        $weeklyLimit = (int) ($limits['weekly_limit'] ?? $defaults['weekly_review_requests'] ?? 1000);

        $dailyUsed = $this->trust->executedCount($tenant, $actionType, $location?->id, $now->copy()->startOfDay());
        $weeklyUsed = $this->trust->executedCount($tenant, $actionType, $location?->id, $now->copy()->subDays(7));

        if ($plannedCount > 0 && $dailyUsed + $plannedCount > $dailyLimit) {
            return 'daily_limit_reached';
        }

        if ($plannedCount > 0 && $weeklyUsed + $plannedCount > $weeklyLimit) {
            return 'weekly_limit_reached';
        }

        return null;
    }

    /**
     * Deterministic manager/provider state checks for the V1 executor.
     *
     * @param  array<string, mixed>  $context
     * @return array{reason: string, limit_state?: string}|null
     */
    private function managerState(string $actionType, array $context): ?array
    {
        if ($actionType === GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND) {
            if (! (bool) config('services.greplio.review_request_sending.enabled', false)) {
                return ['reason' => 'The review request send gate is disabled.'];
            }

            if (($context['campaign_status'] ?? null) === 'completed') {
                return ['reason' => 'Campaign is already completed.'];
            }
        }

        if ($actionType === GreplioActionType::GOOGLE_POST_PUBLICATION) {
            if (! ($context['google_connected'] ?? false)) {
                return ['reason' => 'Google is not connected for this location.'];
            }

            if (in_array($context['post_status'] ?? null, ['published', 'submitted', 'scheduled', 'publishing'], true)) {
                return ['reason' => 'Post is already published, submitted, or scheduled.'];
            }

            if (in_array($context['post_status'] ?? null, ['rejected', 'archived'], true)) {
                return ['reason' => 'Post was rejected or archived by a human.'];
            }
        }

        return null;
    }
}
