<?php

namespace App\Services\Greplio\Billing;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioTrustRecord;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use Illuminate\Support\Carbon;

/**
 * Step 18A — factual commercial lifecycle audit.
 *
 * Records only meaningful transitions (plan entitlements changed, capacity
 * exceeded, premium execution blocked). Never copies billing provider
 * payloads or sensitive identifiers; metadata carries stable internal keys
 * and counts only.
 */
class GreplioCommercialAuditService
{
    public function __construct(
        private GreplioTrustRecordService $trust,
        private GreplioEntitlementService $entitlements,
    ) {}

    public function syncSubscription(Subscription $subscription): void
    {
        $tenant = $subscription->tenant;
        if ($tenant === null) {
            return;
        }

        $planKey = $subscription->plan?->product?->slug;
        $fingerprint = md5(json_encode([
            'plan_id' => $subscription->plan_id,
            'product_slug' => $planKey,
            'status' => $subscription->status,
            'canceled_end_of_cycle' => (bool) $subscription->is_canceled_at_end_of_cycle,
            /*
             * The Subscription model does not cast ends_at, so webhook-driven
             * updates can leave a raw date string here. Parse defensively so
             * the audit fingerprint never crashes the billing webhook.
             */
            'ends_at' => $subscription->ends_at
                ? Carbon::parse($subscription->ends_at)->toDateString()
                : null,
        ], JSON_UNESCAPED_SLASHES));

        $existing = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::PLAN_ENTITLEMENTS_CHANGED)
            ->where('resource_type', 'subscription')
            ->where('resource_id', $subscription->id)
            ->latest('occurred_at')
            ->first();

        if ($existing !== null && ($existing->metadata['fingerprint'] ?? null) === $fingerprint) {
            return;
        }

        $this->trust->record(
            $tenant,
            'commercial',
            GreplioTrustEventType::PLAN_ENTITLEMENTS_CHANGED,
            null,
            'billing_sync',
            'subscription',
            (int) $subscription->id,
            $subscription->uuid,
            null,
            GreplioTrustActorType::GREPLIO,
            null,
            'Subscription state synced from the billing provider changed the effective plan entitlements.',
            null,
            null,
            null,
            [
                'plan_key' => $planKey,
                'status' => $subscription->status,
                'canceled_end_of_cycle' => (bool) $subscription->is_canceled_at_end_of_cycle,
                'fingerprint' => $fingerprint,
                'causality' => 'not_claimed',
            ],
            now(),
        );

        $entitlement = $this->entitlements->resolve($tenant);
        if ($entitlement['over_capacity_locations']) {
            $this->recordCapacityExceeded($tenant, $subscription, 'locations', [
                'used' => $entitlement['location_summary']['current_location_count'],
                'capacity' => $entitlement['max_locations'],
            ]);
        }
    }

    public function recordPremiumBlocked(Tenant $tenant, string $capability, string $reason): void
    {
        $this->trust->record(
            $tenant,
            'commercial',
            GreplioTrustEventType::PREMIUM_EXECUTION_BLOCKED,
            null,
            'entitlement_enforcement',
            'capability',
            null,
            null,
            null,
            GreplioTrustActorType::GREPLIO,
            null,
            'Premium execution was blocked by the effective plan entitlement.',
            null,
            null,
            null,
            [
                'capability' => $capability,
                'reason' => $reason,
                'causality' => 'not_claimed',
            ],
            now(),
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function recordCapacityExceeded(Tenant $tenant, Subscription $subscription, string $resourceType, array $facts): void
    {
        $this->trust->record(
            $tenant,
            'commercial',
            GreplioTrustEventType::CAPACITY_EXCEEDED,
            null,
            'entitlement_enforcement',
            $resourceType,
            (int) $subscription->id,
            $subscription->uuid,
            null,
            GreplioTrustActorType::GREPLIO,
            null,
            'Tenant is over plan capacity for a resource; existing data remains intact and new additions are blocked.',
            null,
            null,
            null,
            array_merge($facts, ['causality' => 'not_claimed']),
            now(),
        );
    }
}
