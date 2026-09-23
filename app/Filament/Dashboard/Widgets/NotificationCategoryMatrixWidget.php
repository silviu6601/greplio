<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\TenancyPermissionConstants;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Step 37B — the customer-level notification matrix.
 *
 * One row per thing a customer cares about, one column per channel. Writing a
 * cell writes the whole internal event family behind the category, so the
 * engine keeps its events and the customer never has to see them.
 */
class NotificationCategoryMatrixWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.notification-category-matrix';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -4;

    protected static bool $isLazy = false;

    public ?int $userId = null;

    public function mount(): void
    {
        /*
         * Step 37C.1 — the page opens on the signed-in person's effective state so
         * the matrix and the mobile section describe the same subject. Workspace
         * defaults stay one selection away.
         */
        $this->userId = auth()->id();
    }

    public function toggle(string $category, string $channel): void
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! $this->canManage()) {
            return;
        }

        if (! in_array($category, CustomerNotificationCategory::CATEGORIES, true)) {
            return;
        }

        $service = app(AlertNotificationPreferenceService::class);
        $member = $this->member();
        $enabled = ! $service->categoryChannelEnabled($tenant, $member, $channel, $category);

        $service->setCategoryChannel($tenant, $member, $channel, $category, $enabled);

        Notification::make()
            ->title($enabled ? __('Notifications turned on.') : __('Notifications turned off.'))
            ->success()
            ->send();
    }

    public function selectMember(string $userId): void
    {
        $this->userId = $userId === '' ? null : (int) $userId;
    }

    /**
     * @return array<string, string>
     */
    public function channels(): array
    {
        return [
            AlertNotificationChannel::IN_APP => __('In-app'),
            AlertNotificationChannel::EMAIL => __('Email'),
            AlertNotificationChannel::NTFY => __('Mobile'),
        ];
    }

    /**
     * @return array<string, array{label: string, description: string, channels: array<string, bool>}>
     */
    public function matrix(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        return app(AlertNotificationPreferenceService::class)->categoryMatrix($tenant, $this->member());
    }

    /**
     * @return Collection<int, string>
     */
    public function members()
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    public function canManage(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        if ($this->userId !== null && $this->userId !== (int) $user->id) {
            return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_MANAGE_TEAM,
            );
        }

        return true;
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    private function member(): ?User
    {
        $tenant = Filament::getTenant();

        if ($this->userId === null || $tenant === null) {
            return null;
        }

        return User::query()
            ->whereKey($this->userId)
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->first();
    }
}
