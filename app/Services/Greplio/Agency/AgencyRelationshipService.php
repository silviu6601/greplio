<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyAuditEventType;
use App\Constants\AgencyRelationshipType;
use App\Constants\AgencyTenantStatus;
use App\Models\AgencyAccount;
use App\Models\AgencyAuditEvent;
use App\Models\AgencyTenant;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Step 16A — agency <-> client tenant relationship lifecycle.
 *
 * Linking an existing tenant requires the tenant owner's authorization
 * (tenant admin membership on the operator's side). Revocation removes
 * agency access only; tenant data, billing, and automation remain intact.
 */
class AgencyRelationshipService
{
    public function __construct(
        private AgencyAccessService $access,
        private TenantPermissionService $tenantPermissionService,
        private GreplioEntitlementService $entitlements,
    ) {}

    public function linkClient(
        AgencyAccount $agency,
        Tenant $tenant,
        User $actor,
        ?string $displayNameOverride = null,
        bool $tenantOwnerAuthorized = true,
    ): AgencyTenant {
        $existing = $this->access->relationshipFor($agency, $tenant);
        if ($existing !== null && $existing->status !== AgencyTenantStatus::REVOKED) {
            throw new InvalidArgumentException(__('This client tenant is already linked to the agency.'));
        }

        if (! $this->entitlements->canAddAgencyClient($agency)) {
            $summary = $this->entitlements->agencyEntitlements($agency);
            throw new InvalidArgumentException(__(
                'Agency client capacity reached (:used of :capacity). Upgrade the agency plan or free capacity before linking more clients.',
                ['used' => $summary['clients_used'], 'capacity' => $summary['client_capacity']],
            ));
        }

        if (! $tenantOwnerAuthorized && ! $this->tenantOwnerAuthorized($agency, $tenant, $actor)) {
            throw new InvalidArgumentException(__('Linking this tenant requires the tenant owner authorization.'));
        }

        $relationship = DB::transaction(function () use ($agency, $tenant, $actor, $displayNameOverride, $existing): AgencyTenant {
            $attributes = [
                'agency_id' => $agency->id,
                'tenant_id' => $tenant->id,
                'status' => AgencyTenantStatus::ACCEPTED,
                'relationship_type' => AgencyRelationshipType::MANAGED_CLIENT,
                'display_name_override' => $displayNameOverride,
                'managed_since' => $existing?->managed_since ?? now(),
                'created_by_user_id' => $actor->id,
            ];

            $relationship = $existing?->update($attributes)
                ? $existing
                : AgencyTenant::query()->create($attributes);

            $this->recordAudit($agency, $actor, AgencyAuditEventType::AGENCY_CLIENT_LINKED, 'tenant', $tenant->id, [
                'tenant_id' => $tenant->id,
                'tenant_uuid' => $tenant->uuid,
            ]);

            return $relationship;
        });

        return $relationship;
    }

    public function revokeClient(AgencyAccount $agency, Tenant $tenant, User $actor): void
    {
        $relationship = $this->access->relationshipFor($agency, $tenant);
        if ($relationship === null || $relationship->status === AgencyTenantStatus::REVOKED) {
            return;
        }

        DB::transaction(function () use ($agency, $tenant, $actor, $relationship): void {
            $relationship->update(['status' => AgencyTenantStatus::REVOKED]);

            // Agency user scopes and staff tenant memberships for this client
            // are removed; the client tenant itself is untouched.
            DB::table('agency_user_tenant_scopes')
                ->where('agency_id', $agency->id)
                ->where('tenant_id', $tenant->id)
                ->delete();

            $this->recordAudit($agency, $actor, AgencyAuditEventType::AGENCY_CLIENT_UNLINKED, 'tenant', $tenant->id, [
                'tenant_id' => $tenant->id,
                'tenant_uuid' => $tenant->uuid,
            ]);
        });
    }

    /**
     * @return array<int, AgencyTenant>
     */
    public function clientsFor(AgencyAccount $agency, string $status = AgencyTenantStatus::ACCEPTED): array
    {
        return AgencyTenant::query()
            ->where('agency_id', $agency->id)
            ->where('status', $status)
            ->with('tenant')
            ->orderBy('managed_since')
            ->get()
            ->all();
    }

    public function recordAudit(
        AgencyAccount $agency,
        ?User $actor,
        string $eventType,
        ?string $entityType = null,
        ?int $entityId = null,
        array $metadata = [],
    ): AgencyAuditEvent {
        return AgencyAuditEvent::query()->create([
            'agency_id' => $agency->id,
            'actor_user_id' => $actor?->id,
            'event_type' => $eventType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    private function tenantOwnerAuthorized(AgencyAccount $agency, Tenant $tenant, User $actor): bool
    {
        if (! $tenant->users()->where('users.id', $actor->id)->exists()) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $actor,
            'tenancy: update tenant settings',
        );
    }
}
