<?php

namespace App\Filament\Dashboard\Resources\Locations;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Filament\Dashboard\Resources\Locations\Pages\ConnectGoogleForLocation;
use App\Filament\Dashboard\Resources\Locations\Pages\CreateLocation;
use App\Filament\Dashboard\Resources\Locations\Pages\EditLocation;
use App\Filament\Dashboard\Resources\Locations\Pages\ImportLocations;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\Locations\Pages\ViewLocation;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\ExternalLocationIdentitiesRelationManager;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\SocialAccountsRelationManager;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\TeamAssignmentsRelationManager;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\UserAssignmentsRelationManager;
use App\Filament\Dashboard\Resources\Locations\Schemas\LocationForm;
use App\Filament\Dashboard\Resources\Locations\Schemas\LocationInfolist;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return LocationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return LocationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LocationsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            UserAssignmentsRelationManager::class,
            TeamAssignmentsRelationManager::class,
            ExternalLocationIdentitiesRelationManager::class,
            SocialAccountsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocations::route('/'),
            'add-from-google' => AddLocationFromGoogle::route('/add-from-google'),
            'import' => ImportLocations::route('/import'),
            'create' => CreateLocation::route('/create'),
            'view' => ViewLocation::route('/{record}'),
            'edit' => EditLocation::route('/{record}/edit'),
            'connect-google' => ConnectGoogleForLocation::route('/{record}/connect-google'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['latestSetupSyncRun'])
            ->tap(fn (Builder $q): Builder => LocationScopedDashboardResource::scope($q, 'id'));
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
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return __('Locations');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Locations');
    }

    public static function getModelLabel(): string
    {
        return __('Location');
    }
}
