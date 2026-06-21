<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ViewReviewRiskAlert;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas\ReviewRiskAlertInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRiskAlert;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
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

class ReviewRiskAlertResource extends Resource
{
    protected static ?string $model = ReviewRiskAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReviewRiskAlertInfolist::configure($schema);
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
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('category')
                    ->label(__('Category'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->tooltip(__('How urgently this item may need attention.'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('matched_keyword')
                    ->label(__('Matched Keyword'))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Shows whether this item is ready, waiting, complete, or needs attention.'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewRiskAlertStatus::OPEN => __('Open'),
                        ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
                    ]),
                SelectFilter::make('severity')
                    ->label(__('Severity'))
                    ->options(fn () => ReviewRiskAlert::query()
                        ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
                        ->distinct()
                        ->pluck('severity', 'severity')
                        ->toArray()),
            ])
            ->emptyStateHeading(__('No risk alerts yet'))
            ->emptyStateDescription(__('Risk alerts appear after reviews are synced and analyzed for urgent language, low ratings, or sensitive issues. Add a location and sync reviews first; Greplio will then show alerts that need attention.'))
            ->recordActions([
                ViewAction::make(),
                Action::make('resolve')
                    ->label(__('Resolve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (ReviewRiskAlert $record): bool => $record->status !== ReviewRiskAlertStatus::RESOLVED)
                    ->requiresConfirmation()
                    ->action(function (ReviewRiskAlert $record): void {
                        if ($record->tenant_id !== Filament::getTenant()->id) {
                            return;
                        }

                        $record->update([
                            'status' => ReviewRiskAlertStatus::RESOLVED,
                            'resolved_at' => now(),
                        ]);

                        Notification::make()
                            ->title(__('Risk alert resolved.'))
                            ->success()
                            ->send();
                    }),
                Action::make('reopen')
                    ->label(__('Reopen'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (ReviewRiskAlert $record): bool => $record->status === ReviewRiskAlertStatus::RESOLVED)
                    ->requiresConfirmation()
                    ->action(function (ReviewRiskAlert $record): void {
                        if ($record->tenant_id !== Filament::getTenant()->id) {
                            return;
                        }

                        $record->update([
                            'status' => ReviewRiskAlertStatus::OPEN,
                            'resolved_at' => null,
                        ]);

                        Notification::make()
                            ->title(__('Risk alert reopened.'))
                            ->success()
                            ->send();
                    }),
                DeleteAction::make()
                    ->visible(fn (ReviewRiskAlert $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('resolveSelected')
                        ->label(__('Resolve Selected'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    continue;
                                }

                                $record->update([
                                    'status' => ReviewRiskAlertStatus::RESOLVED,
                                    'resolved_at' => now(),
                                ]);
                                $updated++;
                            }

                            Notification::make()
                                ->title(__('Resolved :count selected risk alerts.', ['count' => $updated]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('reopenSelected')
                        ->label(__('Reopen Selected'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    continue;
                                }

                                $record->update([
                                    'status' => ReviewRiskAlertStatus::OPEN,
                                    'resolved_at' => null,
                                ]);
                                $updated++;
                            }

                            Notification::make()
                                ->title(__('Reopened :count selected risk alerts.', ['count' => $updated]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRiskAlerts::route('/'),
            'view' => ViewReviewRiskAlert::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review'])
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
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Review Management');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewRiskAlert::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationLabel(): string
    {
        return __('Risk Alerts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Risk Alerts');
    }

    public static function getModelLabel(): string
    {
        return __('Risk Alert');
    }
}
