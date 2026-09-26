<?php

namespace App\Services\Greplio\Manager;

use App\Constants\ManagerAttentionState;
use App\Constants\ManagerComponentStatus;
use App\Models\Location;
use App\Models\ManagerRunComponent;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 42 — everything a component due/execute callback may read. Reads only:
 * no component callback is allowed to call a provider or an AI model unless the
 * due decision explicitly allowed it.
 */
final class ManagerRunContext
{
    /**
     * @param  Collection<int, Location>  $locations
     * @param  array<string, mixed>  $brief
     */
    public function __construct(
        public readonly Tenant $tenant,
        public readonly Collection $locations,
        public readonly bool $dryRun,
        public readonly Carbon $now,
        public readonly array $brief,
    ) {}

    /**
     * @return array<int, int>
     */
    public function locationIds(): array
    {
        return $this->locations->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    public function windowStart(int $days = 7): Carbon
    {
        return $this->now->copy()->subDays(max(1, $days));
    }

    /**
     * Latest successful execution of a component (a completed skip is still an
     * execution). Falls back to the freshness window when nothing is recorded.
     */
    public function lastSuccessfulAt(string $componentKey, int $defaultDays = 7): Carbon
    {
        $row = ManagerRunComponent::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('component_key', $componentKey)
            ->whereNotNull('completed_at')
            ->whereIn('status', [
                ManagerComponentStatus::COMPLETED,
                ManagerComponentStatus::SKIPPED,
                ManagerComponentStatus::WARNING,
            ])
            ->orderByDesc('completed_at')
            ->first();

        $completedAt = $row?->completed_at;

        return $completedAt !== null
            ? Carbon::parse((string) $completedAt)
            : $this->windowStart($defaultDays);
    }

    public function newReviewCount(): int
    {
        return Review::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('created_at', '>', $this->lastSuccessfulAt('reviews'))
            ->count();
    }

    /**
     * The canonical dashboard briefing owns the customer priority system; Step
     * 42 only reads it so it never invents a second one.
     */
    public function ownerState(string $owner): ?string
    {
        foreach ([
            ManagerAttentionState::NEEDS_YOU,
            ManagerAttentionState::READY_FOR_YOU,
            ManagerAttentionState::MONITORING,
        ] as $state) {
            if ($this->ownerCount($owner, $state) > 0) {
                return $state;
            }
        }

        return null;
    }

    public function ownerCount(string $owner, string $state): int
    {
        return collect($this->brief['needs_you'] ?? [])
            ->merge($this->brief['ready_for_you'] ?? [])
            ->merge($this->brief['watching'] ?? [])
            ->filter(fn (array $item): bool => ($item['canonical_owner'] ?? null) === $owner)
            ->filter(fn (array $item): bool => ($item['customer_state'] ?? null) === $state)
            ->count();
    }

    public function locationName(int $locationId): string
    {
        return (string) ($this->locations->firstWhere('id', $locationId)?->name ?? '');
    }
}
