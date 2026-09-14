<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages\ListAlertNotificationDeliveries;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages\ViewAlertNotificationDelivery;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Schemas\AlertNotificationDeliveryInfolist;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Tables\AlertNotificationDeliveriesTable;
use App\Models\AlertNotificationDelivery;
use App\Services\Greplio\InAppNotificationService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AlertNotificationDeliveryResource extends Resource
{
    protected static ?string $model = AlertNotificationDelivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    /** Step 24H.3 — topbar inbox is primary; delivery history stays routable. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 30;

    public static function infolist(Schema $schema): Schema
    {
        return AlertNotificationDeliveryInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AlertNotificationDeliveriesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAlertNotificationDeliveries::route('/'),
            'view' => ViewAlertNotificationDelivery::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return app(InAppNotificationService::class)->visibleDeliveriesQuery(
            Filament::getTenant(),
            auth()->user(),
        );
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageNotifications();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageNotifications();
    }

    public static function canUpdate(Model $record): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && auth()->user()->canAccessTenant(Filament::getTenant());
    }

    private static function canManageNotifications(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public static function getNavigationBadge(): ?string
    {
        // Step 24A.1 — notification delivery history (2,619 unread rows here)
        // is not a navigation-level action indicator.
        return null;
    }

    /**
     * Canonical unread in-app notification count (product fact; not rendered
     * in navigation).
     */
    public static function unreadNotificationCount(): int
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return 0;
        }

        return app(InAppNotificationService::class)->unreadCount($tenant, $user);
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Activity');
    }

    public static function getNavigationLabel(): string
    {
        return __('Greplio Notifications');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Greplio Notifications');
    }

    public static function getModelLabel(): string
    {
        return __('Notification');
    }
}
