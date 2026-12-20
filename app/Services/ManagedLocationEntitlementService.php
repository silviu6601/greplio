<?php

namespace App\Services;

use App\Constants\SubscriptionStatus;
use App\Models\Location;
use App\Models\Subscription;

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
        $subscription = $this->governingSubscription($location);

        if (! $subscription instanceof Subscription) {
            return false;
        }

        $quantity = (int) ($subscription->quantity ?? 0);

        if ($quantity < 1 || $location->googleStatus()->value !== 'connected') {
            return false;
        }

        return $location->tenant->locations()
            ->where('google_connection_status', 'connected')
            ->orderBy('id')
            ->limit($quantity)
            ->pluck('id')
            ->contains($location->getKey());
    }

    /**
     * The active subscription that actually pays for the Greplio AI Manager.
     * Any other SaaSykit product never grants managed-location entitlement.
     */
    private function governingSubscription(Location $location): ?Subscription
    {
        $productSlug = (string) config('greplio-ai-manager.billing.product_slug', 'greplio-ai-manager');

        return $location->tenant
            ->subscriptions()
            ->where('status', SubscriptionStatus::ACTIVE->value)
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->whereHas('plan.product', fn ($query) => $query->where('slug', $productSlug))
            ->latest('created_at')
            ->first();
    }

    public function enforce(Location $location): void
    {
        abort_unless($this->isEntitled($location), 402, 'This location is not covered by an active subscription.');
    }
}
