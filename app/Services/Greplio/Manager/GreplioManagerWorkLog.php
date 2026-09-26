<?php

namespace App\Services\Greplio\Manager;

use App\Models\ManagerActivityEntry;
use App\Models\ManagerRun;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 42 — the customer-safe factual work log.
 *
 * Every entry maps to real persisted evidence and is deduplicated by a stable
 * key, so running the cadence twice can never duplicate manager activity.
 */
class GreplioManagerWorkLog
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function record(Tenant $tenant, ?ManagerRun $run, array $rows, Carbon $occurredAt): int
    {
        $created = 0;

        foreach ($rows as $row) {
            $suffix = (string) ($row['dedupe_suffix'] ?? $row['display_summary'] ?? '');
            if ($suffix === '') {
                continue;
            }

            $dedupeKey = hash('sha256', $tenant->id.'|'.$suffix);
            $entry = ManagerActivityEntry::query()->firstOrCreate(
                ['dedupe_key' => $dedupeKey],
                [
                    'tenant_id' => $tenant->id,
                    'location_id' => $row['location_id'] ?? null,
                    'canonical_manager' => (string) ($row['canonical_manager'] ?? 'Greplio'),
                    'activity_type' => (string) ($row['activity_type'] ?? 'activity'),
                    'occurred_at' => $occurredAt,
                    'source_reference' => $row['source_reference'] ?? null,
                    'display_summary' => (string) ($row['display_summary'] ?? ''),
                    'human_attention_required' => (bool) ($row['human_attention_required'] ?? false),
                    'safe_internal_work' => (bool) ($row['safe_internal_work'] ?? true),
                    'manager_run_id' => $run?->id,
                ],
            );

            if ($entry->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * @return Collection<int, ManagerActivityEntry>
     */
    public function recentForTenant(Tenant $tenant, Carbon $since, ?int $locationId = null, int $limit = 40): Collection
    {
        return ManagerActivityEntry::query()
            ->with('location')
            ->where('tenant_id', $tenant->id)
            ->where('occurred_at', '>=', $since)
            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
