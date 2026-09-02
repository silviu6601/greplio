<?php

namespace App\Services\Greplio\Billing;

use App\Constants\GreplioCapability;
use App\Constants\SubscriptionStatus;
use App\Models\AgencyAccount;
use App\Models\AgencyTenant;
use App\Models\Location;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Step 18A — deterministic Greplio commercial entitlements.
 *
 * Plan checks live here, not scattered across controllers/views. Source of
 * truth is the canonical SaaSykit subscription -> product slug -> capability
 * catalog. Deployment feature gates, customer policy, and domain readiness
 * remain authoritative ABOVE plan entitlement; this service only reports the
 * per-tenant effective resolution. No provider calls, no AI, no mutation.
 */
class GreplioEntitlementService
{
    private const DEPLOYMENT_GATES = [
        GreplioCapability::AUTONOMY => 'services.greplio.autonomy.enabled',
        GreplioCapability::REVIEW_GROWTH => 'services.greplio.review_growth.enabled',
        GreplioCapability::LOCAL_VISIBILITY => 'services.greplio.local_visibility.enabled',
        GreplioCapability::MULTI_SOURCE_REPUTATION => 'services.greplio.reputation_sources.yelp.enabled',
        GreplioCapability::REVIEW_REPLY_AI => 'services.greplio.ai_reply_drafts_enabled',
    ];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $tenantCache = [];

    /**
     * @return array<string, mixed>
     */
    public function resolve(Tenant $tenant): array
    {
        if (isset($this->tenantCache[(int) $tenant->id])) {
            return $this->tenantCache[(int) $tenant->id];
        }

        $subscription = $this->subscription($tenant);
        $productSlug = $subscription?->plan?->product?->slug;
        $bundle = is_string($productSlug) ? (config('greplio-entitlements.bundles.'.$productSlug) ?? []) : [];
        $devUnlock = (bool) config('greplio-entitlements.dev_unlock_all', false);

        $capabilities = $devUnlock
            ? $this->allTenantCapabilities()
            : array_values(array_unique(array_merge(
                (array) config('greplio-entitlements.base_capabilities', []),
                (array) ($bundle['capabilities'] ?? []),
            )));

        $catalogMaxLocations = $bundle['limits']['max_locations'] ?? null;
        $locationSummary = app(LocationEntitlementService::class)->summary($tenant);
        $maxLocations = $catalogMaxLocations !== null
            ? (int) $catalogMaxLocations
            : $locationSummary['max_locations'];

        $result = [
            'resolved' => true,
            'source' => $subscription !== null ? 'subscription' : 'none',
            'plan_resolved' => $productSlug !== null,
            'enforcement' => $productSlug !== null ? 'plan' : 'legacy_unresolved',
            'subscription_status' => $subscription?->status,
            'subscription_id' => $subscription?->id,
            'plan_id' => $subscription?->plan_id,
            'product_id' => $subscription?->plan?->product_id,
            'product_slug' => $productSlug,
            'plan_key' => $productSlug,
            'bundle_name' => $productSlug ?? null,
            'dev_unlock' => $devUnlock,
            'capabilities' => $capabilities,
            'capability_labels' => $this->labelsFor($capabilities),
            'locked_capabilities' => array_values(array_diff($this->allTenantCapabilities(), $capabilities)),
            'locked_labels' => $this->labelsFor(array_values(array_diff($this->allTenantCapabilities(), $capabilities))),
            'max_locations' => $maxLocations,
            'location_summary' => $locationSummary,
            'over_capacity_locations' => $maxLocations !== null
                && $locationSummary['current_location_count'] > $maxLocations,
            'trial' => $this->isTrialing($subscription),
            'causality' => 'not_claimed',
        ];

        $this->tenantCache[(int) $tenant->id] = $result;

        return $result;
    }

    public function canUse(Tenant $tenant, string $capability): bool
    {
        $resolved = $this->resolve($tenant);

        // Pre-commercial tenants without any resolved Greplio subscription
        // keep today's behavior (location cap 0 already governs onboarding);
        // once a plan is resolved, capabilities are strictly enforced.
        if (! $resolved['plan_resolved']) {
            return true;
        }

        return in_array($capability, $resolved['capabilities'], true);
    }

    /**
     * Deployment availability for a capability (rollout/safety gates).
     */
    public function deploymentAvailable(string $capability): bool
    {
        $path = self::DEPLOYMENT_GATES[$capability] ?? null;
        if ($path === null) {
            return true;
        }

        return (bool) config($path, false);
    }

    /**
     * Entitlement resolution contract. Deployment gate + plan entitlement +
     * customer policy + domain readiness must all permit.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function resolution(Tenant $tenant, string $capability, array $context = []): array
    {
        $resolved = $this->resolve($tenant);
        $deployment = $this->deploymentAvailable($capability);
        $planEntitled = $this->canUse($tenant, $capability);
        $customerEnabled = (bool) ($context['customer_enabled'] ?? true);
        $domainReady = (bool) ($context['domain_ready'] ?? true);
        $capacity = $this->capacityAvailable($tenant, $capability, $context);
        $final = $deployment && $planEntitled && $customerEnabled && $domainReady && $capacity;

        return [
            'feature' => $capability,
            'deployment_available' => $deployment,
            'plan_entitled' => $planEntitled,
            'capacity_available' => $capacity,
            'customer_enabled' => $customerEnabled,
            'domain_ready' => $domainReady,
            'final_access' => $final,
            'reason' => $final ? 'allowed' : $this->blockReason($deployment, $planEntitled, $customerEnabled, $domainReady, $capacity),
        ];
    }

    /**
     * Capacity check for a capability (boolean/capacity split).
     *
     * @param  array<string, mixed>  $context
     */
    public function capacityAvailable(Tenant $tenant, string $capability, array $context = []): bool
    {
        if ($capability === GreplioCapability::LOCAL_VISIBILITY) {
            $used = (int) ($context['terms_used'] ?? 0);
            $max = $this->effectiveVisibilityTermCap($tenant);

            return $max === null || $used < $max;
        }

        return true;
    }

    /**
     * Effective tracked-query cap = min(plan cap, system safety cap).
     */
    public function effectiveVisibilityTermCap(Tenant $tenant, ?int $planCap = null): ?int
    {
        $systemCap = max(1, (int) config('services.greplio.local_visibility.max_terms_per_location', 5));

        if ($planCap === null) {
            return $systemCap;
        }

        return max(1, min($planCap, $systemCap));
    }

    /**
     * @return array<string, mixed>
     */
    public function agencyEntitlements(AgencyAccount $agency): array
    {
        $metadata = $agency->metadata ?? [];
        $clientCapacity = array_key_exists('client_capacity', $metadata)
            ? (int) $metadata['client_capacity']
            : (int) config('greplio-entitlements.agency.default_client_capacity', 25);
        $staffCapacityRaw = array_key_exists('staff_capacity', $metadata)
            ? (int) $metadata['staff_capacity']
            : config('greplio-entitlements.agency.default_staff_capacity');
        $whiteLabel = array_key_exists('white_label', $metadata)
            ? (bool) $metadata['white_label']
            : (bool) config('greplio-entitlements.agency.default_white_label', false);
        $devUnlock = (bool) config('greplio-entitlements.dev_unlock_all', false);

        $clientsUsed = AgencyTenant::query()
            ->where('agency_id', $agency->id)
            ->where('status', 'accepted')
            ->count();

        $result = [
            'resolved' => true,
            'source' => 'agency_config_or_metadata',
            'plan_key' => $metadata['plan_key'] ?? 'greplio-agency-config',
            'client_capacity' => $clientCapacity,
            'clients_used' => $clientsUsed,
            'over_capacity_clients' => $clientsUsed > $clientCapacity,
            'staff_capacity' => $staffCapacityRaw,
            'white_label_entitled' => $devUnlock || $whiteLabel,
            'command_center_entitled' => $devUnlock || (bool) config('greplio-entitlements.bundles.greplio-agency.capabilities', false),
            'monthly_reports_entitled' => true,
            'dev_unlock' => $devUnlock,
        ];

        return $result;
    }

    public function canAddAgencyClient(AgencyAccount $agency): bool
    {
        $entitlements = $this->agencyEntitlements($agency);

        return $entitlements['clients_used'] < $entitlements['client_capacity'];
    }

    public function currentLocationCount(Tenant $tenant): int
    {
        return app(LocationEntitlementService::class)->currentLocationCount($tenant);
    }

    /**
     * @return array<int, string>
     */
    private function allTenantCapabilities(): array
    {
        $keys = [];
        foreach (config('greplio-entitlements.bundles', []) as $key => $bundle) {
            if ($key === 'greplio-agency') {
                continue;
            }
            $keys = array_merge($keys, (array) ($bundle['capabilities'] ?? []));
        }

        return array_values(array_unique(array_merge(
            (array) config('greplio-entitlements.base_capabilities', []),
            $keys,
        )));
    }

    /**
     * @param  array<int, string>  $capabilities
     * @return array<string, string>
     */
    private function labelsFor(array $capabilities): array
    {
        $labels = GreplioCapability::labels();
        $result = [];
        foreach ($capabilities as $capability) {
            $result[$capability] = $labels[$capability] ?? $capability;
        }

        return $result;
    }

    private function blockReason(bool $deployment, bool $planEntitled, bool $customerEnabled, bool $domainReady, bool $capacity): string
    {
        if (! $deployment) {
            return 'deployment_gate_disabled';
        }
        if (! $planEntitled) {
            return 'plan_not_entitled';
        }
        if (! $customerEnabled) {
            return 'customer_policy_disabled';
        }
        if (! $domainReady) {
            return 'domain_not_ready';
        }

        return 'capacity_unavailable';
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

    private function isTrialing(?Subscription $subscription): bool
    {
        return $subscription !== null
            && $subscription->trial_ends_at !== null
            && Carbon::parse($subscription->trial_ends_at)->isFuture();
    }
}
