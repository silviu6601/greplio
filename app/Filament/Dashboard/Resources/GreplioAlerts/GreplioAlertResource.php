<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GreplioAlerts\Pages\ListGreplioAlerts;
use App\Filament\Dashboard\Resources\GreplioAlerts\Pages\ViewGreplioAlert;
use App\Filament\Dashboard\Resources\GreplioAlerts\Schemas\GreplioAlertForm;
use App\Filament\Dashboard\Resources\GreplioAlerts\Schemas\GreplioAlertInfolist;
use App\Filament\Dashboard\Resources\GreplioAlerts\Tables\GreplioAlertsTable;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\GreplioAlert;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class GreplioAlertResource extends Resource
{
    protected static ?string $model = GreplioAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    /** Step 24H.3 — Dashboard is the attention surface; full workspace stays routable. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return GreplioAlertForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return GreplioAlertInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return GreplioAlertsTable::configure($table);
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
            'index' => ListGreplioAlerts::route('/'),
            'view' => ViewGreplioAlert::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review', 'reviewRiskAlert'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageAlerts();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageAlerts();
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

    private static function canManageAlerts(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Activity');
    }

    public static function getNavigationBadge(): ?string
    {
        // Step 24A.1 — pending-alert backlog is historical volume, not the
        // current decision the Dashboard hero already names.
        return null;
    }

    /**
     * Canonical pending-alert count (product fact; not rendered in navigation).
     */
    public static function pendingAlertCount(): int
    {
        return GreplioAlert::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('status', GreplioAlertStatus::PENDING)
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationLabel(): string
    {
        return __('Alerts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Alerts');
    }

    public static function getModelLabel(): string
    {
        return __('Alert');
    }
}
