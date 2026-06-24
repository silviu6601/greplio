<?php

namespace App\Filament\Dashboard\Resources\Locations\Tables;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationSyncDispatchService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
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
                    ->label(__('Location'))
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
                    ->tooltip(__('Shows whether this location is ready, waiting, complete, or needs attention.'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('scorecard_score')
                    ->label(__('Location Score'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['score'])
                    ->badge()
                    ->sortable(false),
                TextColumn::make('scorecard_risk_level')
                    ->label(__('Risk Level'))
                    ->tooltip(__('How urgently this location may need attention.'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['health_label'])
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __($state))
                    ->sortable(false),
                TextColumn::make('scorecard_average_rating')
                    ->label(__('Avg Rating'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => number_format($service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['average_rating'], 2))
                    ->sortable(false),
                TextColumn::make('scorecard_unanswered_reviews')
                    ->label(__('Unanswered'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['unanswered_reviews'])
                    ->sortable(false),
                TextColumn::make('scorecard_open_risk_alerts')
                    ->label(__('Open Alerts'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['risky_reviews_open'])
                    ->sortable(false),
                TextColumn::make('latest_seo_post_date')
                    ->label(__('Latest SEO Post'))
                    ->state(fn (Location $record): string => optional(LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->first()?->latest_post_at)->format(config('app.date_format')) ?? '-')
                    ->sortable(false)
                    ->toggleable(),
                TextColumn::make('seo_days_since_last_post')
                    ->label(__('Days Since Post'))
                    ->state(fn (Location $record): string => (string) (LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->value('days_since_latest_post') ?? '-'))
                    ->badge()
                    ->sortable(false)
                    ->toggleable(),
                TextColumn::make('seo_total_photos')
                    ->label(__('Total Photos'))
                    ->state(fn (Location $record): string => (string) (LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->value('total_photos') ?? '-'))
                    ->sortable(false)
                    ->toggleable(),
                TextColumn::make('open_seo_suggestion_count')
                    ->label(__('Open SEO Suggestions'))
                    ->state(fn (Location $record): int => LocationSeoSuggestion::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->whereIn('status', ['suggested', 'accepted', 'planned'])->count())
                    ->badge()
                    ->sortable(false),
                TextColumn::make('seo_profile_completeness_score')
                    ->label(__('Profile Completeness'))
                    ->state(fn (Location $record): string => (string) (LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->value('profile_completeness_score') ?? '-'))
                    ->suffix('%')
                    ->sortable(false)
                    ->toggleable(),
                TextColumn::make('upcoming_event_opportunity_count')
                    ->label(__('SEO Opportunities'))
                    ->state(fn (Location $record): int => LocationSeoEventOpportunity::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->whereIn('status', ['discovered', 'suggested'])->where(fn ($query) => $query->whereNull('event_date')->orWhereDate('event_date', '>=', now()->toDateString()))->count())
                    ->badge()
                    ->sortable(false),
                TextColumn::make('scorecard_reply_drafts_needing_approval')
                    ->label(__('Drafts Need Approval'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['reply_drafts_pending_approval'])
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
                    ->options(fn () => LocationScopedDashboardResource::locations()
                        ->whereNotNull('region')
                        ->distinct()
                        ->pluck('region', 'region')
                        ->toArray()),
            ])
            ->recordActions([
                Action::make('syncReviewsNow')
                    ->label(__('Sync Reviews Now'))
                    ->icon('heroicon-o-arrow-path')
                    ->tooltip(__('Queue a safe review import for this location. Nothing is posted publicly.'))
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchReviewSync(Filament::getTenant(), $record),
                        __('Review sync queued'),
                    )),
                Action::make('syncBusinessProfileNow')
                    ->label(__('Refresh Google profile data'))
                    ->icon('heroicon-o-building-storefront')
                    ->tooltip(__('Queue a Google profile data refresh so ratings, review counts, categories, and profile details can appear.'))
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchBusinessProfileSync(Filament::getTenant(), $record),
                        __('Business profile sync queued'),
                    )),
                Action::make('syncAllNow')
                    ->label(__('Refresh monitoring now'))
                    ->icon('heroicon-o-bolt')
                    ->tooltip(__('Queue review monitoring and Google profile data refreshes for this location.'))
                    ->visible(fn (): bool => self::canManageSyncs())
                    ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchSafely(
                        fn () => $syncDispatchService->dispatchAllSyncs(Filament::getTenant(), $record),
                        __('Review and business profile syncs queued'),
                    )),
                Action::make('viewReviewSyncs')
                    ->label(__('Review Import History'))
                    ->icon('heroicon-o-clock')
                    ->url(fn (): string => ReviewSyncRunResource::getUrl('index')),
                Action::make('viewProfileSyncs')
                    ->label(__('Google Profile Data Updates'))
                    ->icon('heroicon-o-queue-list')
                    ->url(fn (): string => BusinessProfileSyncRunResource::getUrl('index')),
                Action::make('seoSuggestions')
                    ->label(__('SEO Suggestions'))
                    ->icon('heroicon-o-sparkles')
                    ->tooltip(__('Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'))
                    ->url(fn (): string => LocationSeoSuggestionResource::getUrl('index')),
                Action::make('growthPlan')
                    ->label(__('Growth Plan'))
                    ->icon('heroicon-o-rocket-launch')
                    ->url(fn (): string => LocationGrowthPlanResource::getUrl('index')),
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (Location $record): bool => auth()->user()?->can('update', $record) ?? false),
                DeleteAction::make()
                    ->visible(fn (Location $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    GreplioActionStyle::deleteBulk(
                        DeleteBulkAction::make(),
                        __('Delete selected records?')
                    ),
                ]),
            ])
            ->emptyStateHeading(__('Add your first location'))
            ->emptyStateDescription(__('Choose the business location Greplio should monitor. Greplio uses Google profile data for official rating and review totals, then starts review monitoring after the location is added.'))
            ->emptyStateActions([
                GreplioActionStyle::primary(
                    Action::make('connectGoogleLocation')
                        ->label(__('Add Location'))
                        ->url(fn (): string => LocationResource::getUrl('add-from-google'))
                        ->visible(fn (): bool => self::canUseAction(TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS))
                        ->button()
                ),
                ActionGroup::make([
                    GreplioActionStyle::secondary(
                        Action::make('addManually')
                            ->label(__('Add manually'))
                            ->url(fn (): string => LocationResource::getUrl('create'))
                            ->visible(fn (): bool => self::canUseAction(TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS))
                    ),
                ])
                    ->label(__('More actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ]);
    }

    private static function dispatchSafely(callable $callback, string $successTitle): null
    {
        try {
            $callback();

            Notification::make()
                ->success()
                ->title($successTitle)
                ->body(__('Greplio sync has been queued.'))
                ->send();
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->warning()
                ->title(__('Sync not queued'))
                ->body($exception->getMessage())
                ->send();
        } catch (Throwable $exception) {
            app(DataForSeoDiagnosticsLogger::class)->warning('dataforseo.sync.dispatch_exception', [
                'tenant_id' => Filament::getTenant()?->id,
                'exception_class' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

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
        return self::canUseAction(TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS);
    }

    private static function canUseAction(string $permission): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            $permission,
        );
    }

    private static function safeExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        foreach (self::configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return blank($message)
            ? __('Google monitoring could not be queued. Check the location and try again.')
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
