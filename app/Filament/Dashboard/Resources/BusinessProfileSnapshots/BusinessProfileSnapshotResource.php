<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages\ListBusinessProfileSnapshots;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages\ViewBusinessProfileSnapshot;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Schemas\BusinessProfileSnapshotForm;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Schemas\BusinessProfileSnapshotInfolist;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Tables\BusinessProfileSnapshotsTable;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\BusinessProfileSnapshot;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BusinessProfileSnapshotResource extends Resource
{
    protected static ?string $model = BusinessProfileSnapshot::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return BusinessProfileSnapshotForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return BusinessProfileSnapshotInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BusinessProfileSnapshotsTable::configure($table);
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
            'index' => ListBusinessProfileSnapshots::route('/'),
            'view' => ViewBusinessProfileSnapshot::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->whereIn('id', BusinessProfileSnapshot::query()
                ->selectRaw('MAX(id)')
                ->where('tenant_id', Filament::getTenant()->id)
                ->whereIn('location_id', LocationScopedDashboardResource::locationIds())
                ->groupBy('location_id'));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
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
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Locations');
    }

    public static function getNavigationLabel(): string
    {
        return __('Google Profile Data');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Google Profile Data');
    }

    public static function getModelLabel(): string
    {
        return __('Google Profile Data');
    }
}
