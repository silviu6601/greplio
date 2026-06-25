<?php

namespace App\Filament\Dashboard\Resources\GoogleLiveChecks;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\Pages\ListGoogleLiveChecks;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoProviderTask;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class GoogleLiveCheckResource extends Resource
{
    protected static ?string $model = LocationSeoProviderTask::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->tooltip(__('The monitored location this item belongs to.'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (?string $state): string => static::statusColor($state))
                    ->formatStateUsing(fn (?string $state): string => static::statusLabel($state))
                    ->sortable(),
                TextColumn::make('result_summary')
                    ->label(__('Result Summary'))
                    ->state(fn (LocationSeoProviderTask $record): string => static::resultSummary($record))
                    ->wrap(),
                TextColumn::make('last_checked_at')
                    ->label(__('Finished At'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder(fn (LocationSeoProviderTask $record): string => $record->updated_at?->format(config('app.datetime_format')) ?? '-')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        'pending' => __('Waiting'),
                        'running' => __('Running'),
                        'processing' => __('Running'),
                        'completed' => __('Completed'),
                        'failed' => __('Failed'),
                    ]),
            ])
            ->emptyStateHeading(__('No Google live checks yet'))
            ->emptyStateDescription(__('Live check history appears here after Greplio stores live Google data checks for connected locations.'))
            ->recordActions([
                ActionGroup::make([
                    self::viewJsonAction(),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGoogleLiveChecks::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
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

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationParentItem(): ?string
    {
        return __('Advanced Monitoring');
    }

    public static function getNavigationLabel(): string
    {
        return __('Google Live Checks');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Google Live Checks');
    }

    public static function getModelLabel(): string
    {
        return __('Google Live Check');
    }

    public static function statusLabel(?string $status): string
    {
        return match (strtolower((string) $status)) {
            ReviewSyncStatus::COMPLETED, 'complete', 'done', 'success' => __('Completed'),
            ReviewSyncStatus::RUNNING, 'processing', 'in_progress', 'queued' => __('Running'),
            ReviewSyncStatus::FAILED, 'error' => __('Failed'),
            default => __('Waiting'),
        };
    }

    public static function statusColor(?string $status): string
    {
        return match (strtolower((string) $status)) {
            ReviewSyncStatus::COMPLETED, 'complete', 'done', 'success' => 'success',
            ReviewSyncStatus::RUNNING, 'processing', 'in_progress', 'queued' => 'info',
            ReviewSyncStatus::FAILED, 'error' => 'danger',
            default => 'gray',
        };
    }

    public static function resultSummary(LocationSeoProviderTask $record): string
    {
        if (static::statusLabel($record->status) === __('Failed')) {
            return __('Failed: connection issue');
        }

        $metadata = $record->metadata ?? [];
        $count = $metadata['result_count']
            ?? $metadata['results_count']
            ?? $metadata['items_count']
            ?? $metadata['count']
            ?? null;

        if (is_numeric($count) && (int) $count > 0) {
            return __('Google data found');
        }

        if (static::statusLabel($record->status) === __('Completed')) {
            return __('Live check completed');
        }

        return __('Waiting for live check result');
    }

    private static function viewJsonAction(): Action
    {
        return Action::make('viewJson')
            ->label(__('View JSON'))
            ->icon('heroicon-o-code-bracket-square')
            ->url(fn (LocationSeoProviderTask $record): string => route('dashboard.advanced-monitoring.json', [
                'tenant' => Filament::getTenant()?->uuid,
                'type' => 'google-live-check',
                'record' => $record->id,
            ]))
            ->openUrlInNewTab();
    }
}
