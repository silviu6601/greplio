<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages\ManageBusinessProfileSyncRuns;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BusinessProfileSyncRunResource extends Resource
{
    protected static ?string $model = BusinessProfileSyncRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('provider_slug')
                    ->label(__('Provider'))
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->sortable()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('businessProfileSnapshot.business_name')
                    ->label(__('Business Profile'))
                    ->placeholder(__('Not synced yet'))
                    ->searchable(),
                TextColumn::make('started_at')
                    ->label(__('Started At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('finished_at')
                    ->label(__('Finished At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('error_message')
                    ->label(__('Error'))
                    ->limit(80)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->toArray()),
                SelectFilter::make('provider_slug')
                    ->label(__('Provider'))
                    ->options(fn () => BusinessProfileSyncRun::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereNotNull('provider_slug')
                        ->distinct()
                        ->pluck('provider_slug', 'provider_slug')
                        ->toArray()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewSyncStatus::PENDING => __('Pending'),
                        ReviewSyncStatus::RUNNING => __('Running'),
                        ReviewSyncStatus::COMPLETED => __('Completed'),
                        ReviewSyncStatus::FAILED => __('Failed'),
                    ]),
            ])
            ->defaultSort('started_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBusinessProfileSyncRuns::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'businessProfileSnapshot'])
            ->where('tenant_id', Filament::getTenant()->id);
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

    public static function canUpdateAny(): bool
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

    public static function getNavigationGroup(): ?string
    {
        return __('Business Profiles');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = BusinessProfileSyncRun::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereIn('status', [ReviewSyncStatus::PENDING, ReviewSyncStatus::RUNNING, ReviewSyncStatus::FAILED])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'gray';
    }

    public static function getNavigationLabel(): string
    {
        return __('Profile Syncs');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Profile Syncs');
    }

    public static function getModelLabel(): string
    {
        return __('Profile Sync');
    }
}
