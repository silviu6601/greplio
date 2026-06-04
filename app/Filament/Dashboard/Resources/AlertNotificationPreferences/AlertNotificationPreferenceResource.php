<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\CreateAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\EditAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Schemas\AlertNotificationPreferenceForm;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Tables\AlertNotificationPreferencesTable;
use App\Models\AlertNotificationPreference;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AlertNotificationPreferenceResource extends Resource
{
    protected static ?string $model = AlertNotificationPreference::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return AlertNotificationPreferenceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AlertNotificationPreferencesTable::configure($table);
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
            'index' => ListAlertNotificationPreferences::route('/'),
            'create' => CreateAlertNotificationPreference::route('/create'),
            'edit' => EditAlertNotificationPreference::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('user')
            ->where('tenant_id', Filament::getTenant()->id);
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
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Notification Preferences');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Notification Preferences');
    }

    public static function getModelLabel(): string
    {
        return __('Notification Preference');
    }
}
