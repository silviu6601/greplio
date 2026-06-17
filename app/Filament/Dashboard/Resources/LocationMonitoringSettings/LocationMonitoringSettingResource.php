<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages\CreateLocationMonitoringSetting;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages\EditLocationMonitoringSetting;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages\ListLocationMonitoringSettings;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\Schemas\LocationMonitoringSettingForm;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\Tables\LocationMonitoringSettingsTable;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationMonitoringSetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LocationMonitoringSettingResource extends Resource
{
    protected static ?string $model = LocationMonitoringSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return LocationMonitoringSettingForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LocationMonitoringSettingsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocationMonitoringSettings::route('/'),
            'create' => CreateLocationMonitoringSetting::route('/create'),
            'edit' => EditLocationMonitoringSetting::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        if (! static::canViewAdvanced()) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Advanced Monitoring Settings');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Advanced Monitoring Settings');
    }

    public static function getModelLabel(): string
    {
        return __('Advanced Monitoring Setting');
    }

    private static function canViewAdvanced(): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            || filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }
}
