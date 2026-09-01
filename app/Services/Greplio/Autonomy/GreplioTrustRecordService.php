<?php

namespace App\Services\Greplio\Autonomy;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioAutonomyPolicy;
use App\Models\GreplioTrustRecord;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 10A — durable Trust Record (append-only).
 *
 * Every meaningful Greplio action is a chain of immutable lifecycle facts.
 * Stages are NEVER rewritten into each other; corrections append. No raw
 * payloads, no PII, no secrets.
 */
class GreplioTrustRecordService
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        Tenant $tenant,
        string $actionType,
        string $eventType,
        ?int $locationId = null,
        ?string $sourceManager = null,
        ?string $resourceType = null,
        ?int $resourceId = null,
        ?string $correlationId = null,
        ?User $actor = null,
        string $actorType = GreplioTrustActorType::GREPLIO,
        ?GreplioAutonomyPolicy $policy = null,
        ?string $decisionReason = null,
        ?string $verificationState = null,
        ?string $outcomeState = null,
        ?string $limitState = null,
        array $metadata = [],
        ?Carbon $occurredAt = null,
    ): GreplioTrustRecord {
        return GreplioTrustRecord::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationId,
            'correlation_id' => $correlationId ?? Str::uuid()->toString(),
            'source_manager' => $sourceManager,
            'action_type' => $actionType,
            'risk_class' => $metadata['risk_class'] ?? null,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'event_type' => $eventType,
            'actor_type' => $actorType,
            'actor_id' => $actor?->id,
            'policy_id' => $policy?->id,
            'decision_reason' => $decisionReason,
            'verification_state' => $verificationState,
            'outcome_state' => $outcomeState,
            'limit_state' => $limitState,
            'metadata' => $metadata,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    /**
     * Count EXECUTED events (used for autonomous execution limits).
     */
    public function executedCount(Tenant $tenant, string $actionType, ?int $locationId, Carbon $since): int
    {
        return GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->when(! in_array($actionType, ['%', '*'], true), fn ($query) => $query->where('action_type', $actionType))
            ->where('event_type', GreplioTrustEventType::EXECUTED)
            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
            ->where('occurred_at', '>=', $since)
            ->count();
    }

    /**
     * Consecutive autonomous failures for one action type + location.
     */
    public function consecutiveFailures(Tenant $tenant, string $actionType, ?int $locationId): int
    {
        $events = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('action_type', $actionType)
            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
            ->whereIn('event_type', [GreplioTrustEventType::EXECUTED, GreplioTrustEventType::FAILED])
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('event_type');

        $consecutive = 0;
        foreach ($events as $eventType) {
            if ($eventType === GreplioTrustEventType::FAILED) {
                $consecutive++;

                continue;
            }

            break;
        }

        return $consecutive;
    }

    /**
     * @return array<string, int>
     */
    public function lifecycleCounts(Tenant $tenant): array
    {
        $counts = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->selectRaw('event_type, count(*) as aggregate')
            ->groupBy('event_type')
            ->pluck('aggregate', 'event_type');

        return [
            'observed' => (int) ($counts[GreplioTrustEventType::OBSERVED] ?? 0),
            'decided' => (int) ($counts[GreplioTrustEventType::DECIDED] ?? 0),
            'prepared' => (int) ($counts[GreplioTrustEventType::PREPARED] ?? 0),
            'human_approved' => (int) ($counts[GreplioTrustEventType::HUMAN_APPROVED] ?? 0),
            'policy_authorized' => (int) ($counts[GreplioTrustEventType::POLICY_AUTHORIZED] ?? 0),
            'executed' => (int) ($counts[GreplioTrustEventType::EXECUTED] ?? 0),
            'verified' => (int) ($counts[GreplioTrustEventType::VERIFIED] ?? 0),
            'outcome_observed' => (int) ($counts[GreplioTrustEventType::OUTCOME_OBSERVED] ?? 0),
            'failed' => (int) ($counts[GreplioTrustEventType::FAILED] ?? 0),
            'rejected_cancelled' => (int) ($counts[GreplioTrustEventType::REJECTED] ?? 0) + (int) ($counts[GreplioTrustEventType::CANCELLED] ?? 0),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, GreplioTrustRecord>
     */
    public function timeline(Tenant $tenant, array $locationIds, ?string $actionType = null, ?string $eventType = null, ?string $actorType = null, ?int $days = 30): Collection
    {
        return GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->when($actionType !== null, fn ($query) => $query->where('action_type', $actionType))
            ->when($eventType !== null, fn ($query) => $query->where('event_type', $eventType))
            ->when($actorType !== null, fn ($query) => $query->where('actor_type', $actorType))
            ->when($days !== null, fn ($query) => $query->where('occurred_at', '>=', now()->subDays($days)))
            ->orderByDesc('occurred_at')
            ->limit(200)
            ->get();
    }
}
