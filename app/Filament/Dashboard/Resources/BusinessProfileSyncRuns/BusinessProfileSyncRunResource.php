<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages\ManageBusinessProfileSyncRuns;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
                    ->tooltip(__('The monitored location this item belongs to.'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Google monitoring status'))
                    ->tooltip(__('Latest Google profile data import state.'))
                    ->badge()
                    ->sortable()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('businessProfileSnapshot.business_name')
                    ->label(__('Google profile data'))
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
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewSyncStatus::PENDING => __('Pending'),
                        ReviewSyncStatus::RUNNING => __('Running'),
                        ReviewSyncStatus::COMPLETED => __('Completed'),
                        ReviewSyncStatus::FAILED => __('Failed'),
                    ]),
            ])
            ->emptyStateHeading(__('Greplio has not imported Google profile data yet'))
            ->emptyStateDescription(__('Google profile data import history appears after a location is added. Start from Locations; this route remains available for authorized monitoring checks.'))
            ->recordActions([
                Action::make('retryFailed')
                    ->label(__('Retry Failed'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (BusinessProfileSyncRun $record): bool => $record->status === ReviewSyncStatus::FAILED)
                    ->requiresConfirmation()
                    ->action(function (BusinessProfileSyncRun $record): void {
                        if ($record->tenant_id !== Filament::getTenant()->id || $record->location_id === null) {
                            return;
                        }

                        $record->update([
                            'status' => ReviewSyncStatus::PENDING,
                            'error_message' => null,
                            'finished_at' => null,
                        ]);

                        DataForSeoBusinessProfileSyncJob::dispatch($record->location_id, $record->external_location_identity_id, ['force' => true], $record->id);

                        Notification::make()
                            ->title(__('Google profile data retry queued.'))
                            ->success()
                            ->send();
                    }),
                DeleteAction::make()
                    ->visible(fn (BusinessProfileSyncRun $record): bool => static::canDelete($record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('retryFailedSelected')
                        ->label(__('Retry Failed Selected'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $queued = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id || $record->status !== ReviewSyncStatus::FAILED || $record->location_id === null) {
                                    $skipped++;

                                    continue;
                                }

                                $record->update([
                                    'status' => ReviewSyncStatus::PENDING,
                                    'error_message' => null,
                                    'finished_at' => null,
                                ]);

                                DataForSeoBusinessProfileSyncJob::dispatch($record->location_id, $record->external_location_identity_id, ['force' => true], $record->id);
                                $queued++;
                            }

                            Notification::make()
                                ->title(__('Retry queued: :queued. Skipped: :skipped.', [
                                    'queued' => $queued,
                                    'skipped' => $skipped,
                                ]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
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
}
