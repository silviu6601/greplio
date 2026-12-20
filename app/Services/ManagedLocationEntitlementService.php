<?php

namespace App\Services;

use App\Constants\SubscriptionStatus;
use App\Models\Location;

/**
 * Paid recurring functionality boundary for one managed location.
 *
 * Deterministic entitlement is kept outside AI and outside every provider
 * adapter. A location is entitled only when its tenant has an active
 * subscription and the location is within the subscribed quantity. Cancelled,
 * expired or disconnected locations must never keep consuming paid recurring
 * operations through jobs, workers or scheduled commands.
 */
class ManagedLocationEntitlementService
{
    public function isEntitled(Location $location): bool
    {
        $active = $location->tenant
            ->subscriptions()
            ->where('status', SubscriptionStatus::ACTIVE->value)
            ->get();

        if ($active->isEmpty()) {
            return false;
        }

        $quantity = $active->max(fn ($subscription): int => (int) ($subscription->quantity ?? 1));

        return $location->tenant->locations()
            ->where('google_connection_status', 'connected')
            ->orderBy('id')
            ->limit(max(1, $quantity))
            ->pluck('id')
            ->contains($location->getKey());
    }

    public function enforce(Location $location): void
    {
        abort_unless($this->isEntitled($location), 402, 'This location is not covered by an active subscription.');
    }
}
