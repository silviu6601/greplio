<?php

namespace App\Services\Greplio\Billing;

use App\Constants\LocationStatus;
use App\Constants\SubscriptionStatus;
use App\Models\Location;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class LocationEntitlementService
{
    public const UPGRADE_MESSAGE = 'Your Greplio plan has reached its monitored location limit. Upgrade your plan or contact sales to add more locations.';

    /**
     * @return array{
     *     current_location_count:int,
     *     max_locations:int|null,
     *     remaining_locations:int|null,
     *     can_add_location:bool,
     *     is_unlimited_or_enterprise:bool,
     *     reason:string,
     *     subscription_id:int|null,
     *     plan_id:int|null,
     *     product_id:int|null
     * }
     */
    public function summary(Tenant $tenant): array
    {
        $subscription = $this->subscription($tenant);
        $maxLocations = $this->maxLocations($subscription);
        $currentCount = $this->currentLocationCount($tenant);
        $unlimited = $maxLocations === null;
        $canAdd = $unlimited || $currentCount < $maxLocations;

        if ($subscription === null) {
            $reason = 'no_active_subscription';
        } elseif ($unlimited) {
            $reason = 'unlimited_or_enterprise';
        } elseif ($canAdd) {
            $reason = 'within_limit';
        } else {
            $reason = 'location_limit_reached';
        }

        return [
            'current_location_count' => $currentCount,
            'max_locations' => $maxLocations,
            'remaining_locations' => $unlimited ? null : max(0, $maxLocations - $currentCount),
            'can_add_location' => $canAdd,
            'is_unlimited_or_enterprise' => $unlimited,
            'reason' => $reason,
            'subscription_id' => $subscription?->id,
            'plan_id' => $subscription?->plan_id,
            'product_id' => $subscription?->plan?->product_id,
        ];
    }

    public function canAddMonitoredLocation(Tenant $tenant, ?User $actor = null): bool
    {
        if ($actor?->isAdmin()) {
            return true;
        }

        return $this->summary($tenant)['can_add_location'];
    }

    public function ensureCanAddMonitoredLocation(Tenant $tenant, ?User $actor = null): void
    {
        if ($this->canAddMonitoredLocation($tenant, $actor)) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => __(self::UPGRADE_MESSAGE),
        ]);
    }

    public function currentLocationCount(Tenant $tenant): int
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->count();
    }

    private function subscription(Tenant $tenant): ?Subscription
    {
        return Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                SubscriptionStatus::ACTIVE->value,
                SubscriptionStatus::PENDING_USER_VERIFICATION->value,
            ])
            ->where(function ($query): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', now())
                    ->orWhere('trial_ends_at', '>', now());
            })
            ->with('plan.product')
            ->latest('created_at')
            ->first();
    }

    private function maxLocations(?Subscription $subscription): ?int
    {
        if ($subscription === null) {
            return max(0, (int) config('services.greplio.location_billing_default_max_locations', 0));
        }

        $metadata = $subscription->plan?->product?->metadata ?? [];

        if (filter_var($metadata['enterprise'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }

        $rawValue = $metadata['max_locations'] ?? null;

        if (is_string($rawValue) && in_array(strtolower($rawValue), ['unlimited', 'enterprise'], true)) {
            return null;
        }

        if ($rawValue === null || $rawValue === '') {
            return max(0, (int) config('services.greplio.location_billing_default_max_locations', 0));
        }

        return max(0, (int) $rawValue);
    }
}
