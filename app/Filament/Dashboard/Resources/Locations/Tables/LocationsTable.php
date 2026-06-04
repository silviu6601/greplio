<?php

namespace App\Filament\Dashboard\Resources\Locations\Tables;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\Location;
use App\Services\Greplio\DataForSeoLocationSyncDispatchService;
use App\Services\Greplio\LocationScorecardService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Throwable;

class LocationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('city')
                    ->label(__('City'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('region')
                    ->label(__('Region'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('scorecard_score')
                    ->label(__('Location Score'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['score'])
                    ->badge()
                    ->sortable(false),
                TextColumn::make('scorecard_risk_level')
                    ->label(__('Risk Level'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => $service->scorecardForLocation($record)['risk_level'])
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(false),
                TextColumn::make('scorecard_average_rating')
                    ->label(__('Avg Rating'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => number_format($service->scorecardForLocation($record)['metrics']['average_rating'], 2))
                    ->sortable(false),
                TextColumn::make('scorecard_unanswered_reviews')
                    ->label(__('Unanswered'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['unanswered_reviews'])
                    ->sortable(false),
                TextColumn::make('scorecard_open_risk_alerts')
                    ->label(__('Open Alerts'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['open_risk_alerts'])
                    ->sortable(false),
                TextColumn::make('scorecard_reply_drafts_needing_approval')
                    ->label(__('Drafts Need Approval'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['reply_drafts_needing_approval'])
                    ->sortable(false),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        LocationStatus::ACTIVE => __('Active'),
                        LocationStatus::INACTIVE => __('Inactive'),
                        LocationStatus::ARCHIVED => __('Archived'),
                    ]),
                SelectFilter::make('region')
                    ->label(__('Region'))
                    ->options(fn () => Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereNotNull('region')
                        ->distinct()
                        ->pluck('region', 'region')
                        ->toArray()),
            ])
            ->recordActions([
                Action::make('syncReviewsNow')
                    ->label(__('Sync Reviews Now'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchReviewSync(Filament::getTenant(), $record),
                        __('Review sync queued'),
                    )),
                Action::make('syncBusinessProfileNow')
                    ->label(__('Sync Business Profile Now'))
                    ->icon('heroicon-o-building-storefront')
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchBusinessProfileSync(Filament::getTenant(), $record),
                        __('Business profile sync queued'),
                    )),
                Action::make('syncAllNow')
                    ->label(__('Sync All Now'))
                    ->icon('heroicon-o-bolt')
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchAllSyncs(Filament::getTenant(), $record),
                        __('Review and business profile syncs queued'),
                    )),
                Action::make('viewReviewSyncs')
                    ->label(__('Review Syncs'))
                    ->icon('heroicon-o-clock')
                    ->url(fn (): string => ReviewSyncRunResource::getUrl('index')),
                Action::make('viewProfileSyncs')
                    ->label(__('Profile Syncs'))
                    ->icon('heroicon-o-queue-list')
                    ->url(fn (): string => BusinessProfileSyncRunResource::getUrl('index')),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    private static function dispatchSafely(callable $callback, string $successTitle): null
    {
        try {
            $callback();

            Notification::make()
                ->success()
                ->title($successTitle)
                ->body(__('DataForSEO sync has been queued.'))
                ->send();
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->warning()
                ->title(__('Sync not queued'))
                ->body($exception->getMessage())
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->warning()
                ->title(__('Sync not queued'))
                ->body(self::safeExceptionMessage($exception))
                ->send();
        }

        return null;
    }

    private static function canManageSyncs(): bool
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

    private static function safeExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        foreach (self::configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return blank($message)
            ? __('DataForSEO sync could not be queued. Check the location and try again.')
            : $message;
    }

    /**
     * @return array<int, string>
     */
    private static function configuredSecretValues(): array
    {
        return collect(Arr::dot(config('services')))
            ->filter(fn (mixed $value, string $key): bool => is_string($value)
                && filled($value)
                && strlen($value) >= 4
                && str($key)->contains(['key', 'secret', 'password', 'token', 'login']))
            ->values()
            ->all();
    }
}
