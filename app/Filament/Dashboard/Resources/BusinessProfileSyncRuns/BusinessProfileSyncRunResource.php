<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages\ManageBusinessProfileSyncRuns;
use App\Filament\Dashboard\Support\AdvancedMonitoringRecordDetails;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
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
                    ->tooltip(__('The monitored location this item belongs to.'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Whether the latest Google profile data import completed, is waiting, is running, or failed.'))
                    ->badge()
                    ->color(fn (?string $state): string => static::statusColor($state))
                    ->sortable()
                    ->formatStateUsing(fn (?string $state): string => static::statusLabel($state)),
                TextColumn::make('profile_summary')
                    ->label(__('Google Profile Data'))
                    ->state(fn (BusinessProfileSyncRun $record): string => static::profileDataSummary($record))
                    ->wrap(),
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
            ->emptyStateHeading(__('Greplio has not imported Google profile data yet'))
            ->emptyStateDescription(__('Google profile data import history appears after a location is added. Start from Locations; this route remains available for authorized monitoring checks.'))
            ->recordActions([
                ActionGroup::make([
                    self::viewJsonAction(),
                    self::viewDetailsAction(),
                    DeleteAction::make()
                        ->visible(fn (BusinessProfileSyncRun $record): bool => static::canDelete($record)),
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
            'index' => ManageBusinessProfileSyncRuns::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'businessProfileSnapshot'])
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
        return __('Google Profile Data Updates');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Google Profile Data Updates');
    }

    public static function getModelLabel(): string
    {
        return __('Google Profile Data Update');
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

    public static function profileDataSummary(BusinessProfileSyncRun $record): string
    {
        if ($record->status === ReviewSyncStatus::FAILED) {
            return __('Profile update failed');
        }

        $snapshot = $record->businessProfileSnapshot;

        if (! $snapshot instanceof BusinessProfileSnapshot) {
            return $record->status === ReviewSyncStatus::COMPLETED
                ? __('Profile data imported')
                : __('Waiting for profile data');
        }

        $parts = array_values(array_filter([
            $snapshot->rating !== null ? __(':rating rating', ['rating' => number_format((float) $snapshot->rating, 1)]) : null,
            $snapshot->review_count !== null ? trans_choice(':count review|:count reviews', (int) $snapshot->review_count, ['count' => number_format((int) $snapshot->review_count)]) : null,
            static::profileCompletenessLabel($snapshot),
            $snapshot->total_photos !== null ? trans_choice(':count photo|:count photos', (int) $snapshot->total_photos, ['count' => number_format((int) $snapshot->total_photos)]) : null,
            filled($snapshot->website) || filled($snapshot->domain) ? __('Website present') : __('Website missing'),
            filled($snapshot->phone) ? __('Phone present') : __('Phone missing'),
        ]));

        return $parts === [] ? __('Profile data imported') : implode(' · ', $parts);
    }

    public static function profileCompletenessLabel(BusinessProfileSnapshot $snapshot): string
    {
        return __(':score% complete', ['score' => static::profileCompletenessScore($snapshot)]);
    }

    private static function profileCompletenessScore(BusinessProfileSnapshot $snapshot): int
    {
        $checks = [
            filled($snapshot->business_name),
            filled($snapshot->primary_category),
            filled($snapshot->address),
            filled($snapshot->phone),
            filled($snapshot->website) || filled($snapshot->domain),
            filled($snapshot->work_hours),
            filled($snapshot->main_image_url),
            ((int) ($snapshot->total_photos ?? 0)) > 0,
        ];

        return (int) round((collect($checks)->filter()->count() / count($checks)) * 100);
    }

    private static function viewDetailsAction(): Action
    {
        return Action::make('viewDetails')
            ->label(__('View details'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Google Profile Data Update Details'))
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
                Placeholder::make('details')
                    ->label('')
                    ->content(fn (BusinessProfileSyncRun $record): HtmlString => new HtmlString(view('filament.dashboard.advanced-monitoring.details', [
                        'sections' => AdvancedMonitoringRecordDetails::businessProfileSyncRunSections($record),
                    ])->render())),
            ]);
    }

    private static function viewJsonAction(): Action
    {
        return Action::make('viewJson')
            ->label(__('View JSON'))
            ->icon('heroicon-o-code-bracket-square')
            ->url(fn (BusinessProfileSyncRun $record): string => route('dashboard.advanced-monitoring.json', [
                'tenant' => Filament::getTenant()?->uuid,
                'type' => 'business-profile-sync-run',
                'record' => $record->id,
            ]))
            ->openUrlInNewTab();
    }
}
