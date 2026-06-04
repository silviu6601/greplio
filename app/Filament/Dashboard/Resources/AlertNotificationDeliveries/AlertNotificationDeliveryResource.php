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

    protected static ?int $navigationSort = 40;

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
        return false;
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
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = app(InAppNotificationService::class)->unreadCount(
            Filament::getTenant(),
            auth()->user(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Reputation Overview');
    }

    public static function getNavigationLabel(): string
    {
        return __('Notifications');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Notifications');
    }

    public static function getModelLabel(): string
    {
        return __('Notification');
    }
}
