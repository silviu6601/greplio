<?php

namespace App\Services\Greplio\DataHub;

use App\Constants\CustomerDataConnectionStatus;
use App\Constants\CustomerDataSourceHealth;
use App\Models\CustomerDataConnection;
use App\Models\CustomerVisitEvent;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 9A — deterministic customer-source health per location.
 *
 * No AI. State derives from active connections, their external location
 * mapping, and the recency of accepted events.
 */
class CustomerDataSourceHealthService
{
    public function healthForLocation(Location $location, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $staleAfterDays = max(1, (int) config('services.greplio.customer_data.stale_after_days', 30));

        $connections = CustomerDataConnection::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('status', CustomerDataConnectionStatus::ACTIVE)
            ->get();

        $mapped = $connections->filter(fn (CustomerDataConnection $connection): bool => in_array((int) $location->id, array_values($connection->externalLocationMap()), true))
            ->values();

        if ($mapped->isEmpty()) {
            $revoked = CustomerDataConnection::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('status', CustomerDataConnectionStatus::REVOKED)
                ->get()
                ->filter(fn (CustomerDataConnection $connection): bool => in_array((int) $location->id, array_values($connection->externalLocationMap()), true));

            return [
                'state' => $revoked->isNotEmpty() ? CustomerDataSourceHealth::ERROR : CustomerDataSourceHealth::NOT_CONFIGURED,
                'connections' => $mapped->count(),
                'last_ingestion_at' => null,
                'events_received' => 0,
                'recent_events' => 0,
            ];
        }

        $lastIngestion = $mapped
            ->filter(fn (CustomerDataConnection $connection): bool => $connection->last_ingestion_at !== null)
            ->sortByDesc('last_ingestion_at')
            ->first()?->last_ingestion_at;

        $recentEvents = CustomerVisitEvent::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', 'accepted')
            ->where('test_data', false)
            ->where('ingested_at', '>=', $now->copy()->subDays($staleAfterDays))
            ->count();

        $eventsReceived = CustomerVisitEvent::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('test_data', false)
            ->count();

        if ($recentEvents > 0) {
            $state = CustomerDataSourceHealth::ACTIVE;
        } elseif ($lastIngestion !== null) {
            $state = CustomerDataSourceHealth::STALE;
        } else {
            $state = CustomerDataSourceHealth::CONNECTED;
        }

        return [
            'state' => $state,
            'connections' => $mapped->count(),
            'last_ingestion_at' => $lastIngestion,
            'events_received' => $eventsReceived,
            'recent_events' => $recentEvents,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function healthForLocations(Tenant $tenant, array $locationIds, ?Carbon $now = null): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get();

        return $locations
            ->map(fn (Location $location): array => [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                ...$this->healthForLocation($location, $now),
            ])
            ->values();
    }
}
