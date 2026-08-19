<?php

namespace App\Filament\Dashboard\Resources\SocialDestinations;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\SocialDestinations\Pages\CreateSocialDestination;
use App\Filament\Dashboard\Resources\SocialDestinations\Pages\EditSocialDestination;
use App\Filament\Dashboard\Resources\SocialDestinations\Pages\ListSocialDestinations;
use App\Filament\Dashboard\Resources\SocialDestinations\Schemas\SocialDestinationForm;
use App\Filament\Dashboard\Resources\SocialDestinations\Tables\SocialDestinationsTable;
use App\Models\SocialDestination;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SocialDestinationResource extends Resource
{
    protected static ?string $model = SocialDestination::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Locations';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return SocialDestinationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SocialDestinationsTable::configure($table);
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
            'index' => ListSocialDestinations::route('/'),
            'create' => CreateSocialDestination::route('/create'),
            'edit' => EditSocialDestination::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Filament::getTenant()?->getKey());
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        );
    }

    public static function getNavigationLabel(): string
    {
        return __('Social Accounts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Provider Destinations');
    }

    public static function getModelLabel(): string
    {
        return __('Provider Destination');
    }
}
