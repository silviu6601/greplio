<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Models\AlertNotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\UnauthorizedException;

class InAppNotificationService
{
    public function visibleDeliveriesQuery(Tenant $tenant, User $user): Builder
    {
        if (! $user->canAccessTenant($tenant)) {
            return AlertNotificationDelivery::query()->whereRaw('1 = 0');
        }

        return AlertNotificationDelivery::query()
            ->with(['alert.location'])
            ->where('tenant_id', $tenant->id)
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
}
