<?php

namespace App\Filament\Dashboard\Resources\ReviewSyncRuns;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\Pages\ListReviewSyncRuns;
use App\Filament\Dashboard\Support\AdvancedMonitoringRecordDetails;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewSyncRun;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class ReviewSyncRunResource extends Resource
{
    protected static ?string $model = ReviewSyncRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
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
                    ->tooltip(__('Whether the latest review import completed, is waiting, is running, or failed.'))
                    ->badge()
                    ->color(fn (?string $state): string => static::statusColor($state))
                    ->sortable()
                    ->formatStateUsing(fn (?string $state): string => static::statusLabel($state)),
                TextColumn::make('reviews_found')
                    ->label(__('Reviews Found'))
                    ->badge()
                    ->color(fn (?int $state): string => ((int) $state) > 0 ? 'info' : 'gray')
                    ->formatStateUsing(fn (?int $state): string => ((int) $state) === 0 ? __('No reviews found') : (string) $state)
                    ->sortable(),
                TextColumn::make('new_reviews_count')
                    ->label(__('New'))
                    ->badge()
                    ->color(fn (?int $state): string => ((int) $state) > 0 ? 'success' : 'gray')
                    ->sortable(),
                TextColumn::make('updated_reviews_count')
                    ->label(__('Updated'))
                    ->badge()
                    ->color(fn (?int $state): string => ((int) $state) > 0 ? 'info' : 'gray')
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
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewSyncStatus::PENDING => __('Waiting'),
                        ReviewSyncStatus::RUNNING => __('Running'),
                        ReviewSyncStatus::COMPLETED => __('Completed'),
                        ReviewSyncStatus::FAILED => __('Failed'),
                    ]),
            ])
            ->emptyStateHeading(__('No review sync runs yet'))
            ->emptyStateDescription(__('Review sync runs show when Greplio imports reviews for a connected location. Add a location and connect its profile first; then run Sync Reviews Now or wait for monitoring to queue a sync.'))
            ->recordActions([
                ActionGroup::make([
                    self::viewJsonAction(),
                    self::viewDetailsAction(),
                    DeleteAction::make()
                        ->visible(fn (ReviewSyncRun $record): bool => static::canDelete($record)),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('started_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewSyncRuns::route('/'),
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
        return $record->tenant_id === Filament::getTenant()?->id && static::canAccess();
    }

    public static function canDeleteAny(): bool
    {
        return static::canAccess();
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

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewSyncRun::query()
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
        return __('Review Import History');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Review Import History');
    }

    public static function getModelLabel(): string
    {
        return __('Review Import History');
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            ReviewSyncStatus::COMPLETED => __('Completed'),
            ReviewSyncStatus::PENDING => __('Waiting'),
            ReviewSyncStatus::RUNNING => __('Running'),
            ReviewSyncStatus::FAILED => __('Failed'),
            default => __('Waiting'),
        };
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            ReviewSyncStatus::COMPLETED => 'success',
            ReviewSyncStatus::RUNNING => 'info',
            ReviewSyncStatus::FAILED => 'danger',
            default => 'gray',
        };
    }

    private static function viewDetailsAction(): Action
    {
        return Action::make('viewDetails')
            ->label(__('View details'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Review Import Details'))
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
                Placeholder::make('details')
                    ->label('')
                    ->content(fn (ReviewSyncRun $record): HtmlString => new HtmlString(view('filament.dashboard.advanced-monitoring.details', [
                        'sections' => AdvancedMonitoringRecordDetails::reviewSyncRunSections($record),
                    ])->render())),
            ]);
    }

    private static function viewJsonAction(): Action
    {
        return Action::make('viewJson')
            ->label(__('View JSON'))
            ->icon('heroicon-o-code-bracket-square')
            ->url(fn (ReviewSyncRun $record): string => route('dashboard.advanced-monitoring.json', [
                'tenant' => Filament::getTenant()?->uuid,
                'type' => 'review-sync-run',
                'record' => $record->id,
            ]))
            ->openUrlInNewTab();
    }
}
