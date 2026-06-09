<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\UnauthorizedException;

class InAppNotificationService
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService,
        private LocationAccessService $locationAccessService,
    ) {}

    public function visibleDeliveriesQuery(Tenant $tenant, User $user): Builder
    {
        if (! $user->canAccessTenant($tenant)) {
            return AlertNotificationDelivery::query()->whereRaw('1 = 0');
        }

        $query = AlertNotificationDelivery::query()
            ->with(['alert.location', 'user'])
            ->where('tenant_id', $tenant->id);

        if ($this->canViewTenantAudit($tenant, $user)) {
            return $query;
        }

        $accessibleLocationIds = $this->locationAccessService->accessibleLocationIds($user, $tenant);

        if ($accessibleLocationIds->isNotEmpty() && $this->canViewLocationAudit($tenant, $user)) {
            return $query->where(function (Builder $query) use ($user, $accessibleLocationIds): void {
                $query
                    ->whereHas('alert', fn (Builder $query): Builder => $query->whereIn('location_id', $accessibleLocationIds))
                    ->orWhere(function (Builder $query) use ($user): void {
                        $query
                            ->where('channel', AlertNotificationChannel::IN_APP)
                            ->where('user_id', $user->id);
                    });
            });
        }

        return $query
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->whereNull('dismissed_at')
            ->where(function (Builder $query) use ($user): void {
                $query
                    ->whereNull('user_id')
                    ->orWhere('user_id', $user->id);
            });
    }

    public function unreadCount(Tenant $tenant, User $user): int
    {
        return $this->visibleDeliveriesQuery($tenant, $user)
            ->whereNull('read_at')
            ->count();
    }

    public function markRead(Tenant $tenant, User $user, AlertNotificationDelivery $delivery): AlertNotificationDelivery
    {
        $this->authorizeVisibleDelivery($tenant, $user, $delivery);

        $delivery->forceFill([
            'read_at' => Carbon::now(),
        ])->save();

        return $delivery->refresh();
    }

    public function markAllRead(Tenant $tenant, User $user): int
    {
        return AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->whereNull('read_at')
            ->update([
                'read_at' => Carbon::now(),
            ]);
    }

    public function markUnread(Tenant $tenant, User $user, AlertNotificationDelivery $delivery): AlertNotificationDelivery
    {
        $this->authorizeVisibleDelivery($tenant, $user, $delivery);

        $delivery->forceFill([
            'read_at' => null,
        ])->save();

        return $delivery->refresh();
    }

    public function dismiss(Tenant $tenant, User $user, AlertNotificationDelivery $delivery): AlertNotificationDelivery
    {
        $this->authorizeVisibleDelivery($tenant, $user, $delivery);

        $delivery->forceFill([
            'dismissed_at' => Carbon::now(),
        ])->save();

        return $delivery->refresh();
    }

    private function authorizeVisibleDelivery(Tenant $tenant, User $user, AlertNotificationDelivery $delivery): void
    {
        $isVisible = $this->visibleDeliveriesQuery($tenant, $user)
            ->whereKey($delivery->id)
            ->exists();

        if (! $isVisible) {
            throw new UnauthorizedException('Notification does not belong to the current tenant or user.');
        }
    }

    public function canViewTenantAudit(Tenant $tenant, User $user): bool
    {
        if (! $user->canAccessTenant($tenant)) {
            return false;
        }

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    private function canViewLocationAudit(Tenant $tenant, User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }
}
