<?php

namespace App\Services\Greplio\Billing;

use App\Models\AgencyAccount;
use App\Models\Subscription;
use App\Models\Tenant;

/**
 * Step 18A — persisted-state commercial readiness.
 *
 * Read-only summary for customer UI and setup. Never calls a payment
 * provider on page render; uses canonical subscription state and the
 * entitlement service. No opaque billing codes, no fake paid status.
 */
class GreplioCommercialReadinessService
{
    public function __construct(
        private GreplioEntitlementService $entitlements,
        private LocationEntitlementService $locationEntitlements,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function readiness(Tenant $tenant): array
    {
        $entitlement = $this->entitlements->resolve($tenant);
        $subscription = $this->activeSubscription($tenant);
        $location = $this->locationEntitlements->summary($tenant);

        return [
            'subscription_valid' => $subscription !== null,
            'subscription_status' => $entitlement['subscription_status'],
            'plan_resolved' => $entitlement['plan_key'] !== null,
            'plan_key' => $entitlement['plan_key'],
            'entitlements_resolved' => true,
            'capacity_state' => $location['reason'],
            'locations_used' => $location['current_location_count'],
            'location_capacity' => $location['max_locations'],
            'over_capacity' => $entitlement['over_capacity_locations'],
            'billing_action_required' => $this->billingActionRequired($subscription),
            'trial_state' => $entitlement['trial'] ? 'on_trial' : ($subscription !== null ? 'no_trial' : 'no_subscription'),
            'features_included_count' => count($entitlement['capabilities']),
            'features_locked_count' => count($entitlement['locked_capabilities']),
            'no_opaque_score' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function agencyReadiness(AgencyAccount $agency): array
    {
        $entitlement = $this->entitlements->agencyEntitlements($agency);

        return [
            'plan_source' => $entitlement['source'],
            'client_capacity' => $entitlement['client_capacity'],
            'clients_used' => $entitlement['clients_used'],
            'over_capacity' => $entitlement['over_capacity_clients'],
            'staff_capacity' => $entitlement['staff_capacity'],
            'white_label_entitled' => $entitlement['white_label_entitled'],
            'command_center_entitled' => $entitlement['command_center_entitled'],
            'monthly_reports_entitled' => $entitlement['monthly_reports_entitled'],
            'no_opaque_score' => true,
        ];
    }

    /**
     * Truthful capability state for setup/HQ surfaces:
     * included / upgrade_required / deployment_disabled.
     */
    public function capabilityState(Tenant $tenant, string $capability): string
    {
        $resolution = $this->entitlements->resolution($tenant, $capability);
        if ($resolution['final_access']) {
            return 'included';
        }
        if (! $resolution['deployment_available']) {
            return 'deployment_disabled';
        }

        return 'upgrade_required';
    }

    private function activeSubscription(Tenant $tenant): ?Subscription
    {
        return Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where(function ($query): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', now())
                    ->orWhere('trial_ends_at', '>', now());
            })
            ->latest('created_at')
            ->first();
    }

    private function billingActionRequired(?Subscription $subscription): string
    {
        if ($subscription === null) {
            return 'no_active_subscription';
        }
        if ($subscription->is_canceled_at_end_of_cycle) {
            return 'renewal_cancelled';
        }

        return 'none';
    }
}
