<?php

namespace App\Filament\Dashboard\Resources\Locations\Tables;

use App\Constants\LocationConnectionState;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\TeamReviewRoutine;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationSyncDispatchService;
use App\Services\Greplio\LocationConnectionHealthService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use App\Services\LocalSeo\LocalSeoHealthService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

class LocationsTable
{
    private const MANUAL_REFRESH_DAILY_LIMIT = 10;

    /**
     * Step 36B.1 — factual monitoring state (never a risk score).
     */
    private static function monitoringLabel(Location $location): string
    {
        return match (self::monitoringState($location)) {
            'active' => __('Monitoring active'),
            'needs_setup' => __('Needs setup'),
            default => __('Insufficient data'),
        };
    }

    private static function monitoringColor(Location $location): string
    {
        return match (self::monitoringState($location)) {
            'active' => 'success',
            'needs_setup' => 'warning',
            default => 'gray',
        };
    }

    private static function monitoringState(Location $location): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        if ($snapshot !== null && $snapshot->synced_at !== null && $snapshot->synced_at->greaterThan(now()->subDays(30))) {
            return 'active';
        }

        $hasIdentity = ExternalLocationIdentity::query()
            ->where('location_id', $location->id)
            ->whereNotNull('place_id')
            ->exists();

        return $hasIdentity ? 'insufficient' : 'needs_setup';
    }

    private static function healthColor(string $state): string
    {
        return match ($state) {
            'needs_attention' => 'danger',
            'opportunity' => 'warning',
            'strong' => 'success',
            default => 'gray',
        };
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Location'))
                    ->tooltip(fn (Location $record): string => self::locationAddressTooltip($record))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('city')
                    ->label(__('City'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('region')
                    ->label(__('Region'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                /*
                 * Step 36B.1 — canonical monitoring truth: public monitoring is
                 * separate from owner write access, and neither is a risk score.
                 */
                TextColumn::make('monitoring_state')
                    ->label(__('Monitoring'))
                    ->tooltip(__('Whether Greplio can monitor this location’s public Google profile.'))
                    ->state(fn (Location $record): string => self::monitoringLabel($record))
                    ->badge()
                    ->color(fn (Location $record): string => self::monitoringColor($record))
                    ->sortable(false),
                TextColumn::make('local_seo_health')
                    ->label(__('Local SEO health'))
                    ->state(fn (Location $record): string => app(LocalSeoHealthService::class)->forLocation($record)['overall_label'])
                    ->badge()
                    ->color(fn (Location $record): string => self::healthColor(app(LocalSeoHealthService::class)->forLocation($record)['overall_state']))
                    ->sortable(false),
                TextColumn::make('responsible_person')
                    ->label(__('Responsible person'))
                    ->tooltip(__('Who handles important work and receives alerts, tasks and reports for this location.'))
                    ->state(fn (Location $record): string => app(LocationActivationSummaryService::class)->statusFor($record)['responsible'])
                    ->sortable(false),
                TextColumn::make('google_business_connection')
                    ->label(__('Google connection'))
                    ->state(fn (Location $record): string => self::googleBusinessConnectionState($record))
                    ->tooltip(fn (Location $record): string => self::googleBusinessConnectionTooltip($record))
                    ->badge()
                    ->color(fn (string $state): string => self::googleBusinessConnectionColor($state))
                    ->formatStateUsing(fn (string $state): string => self::googleBusinessConnectionLabel($state)),
                TextColumn::make('setup_sync_status')
                    ->label(__('Setup sync'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(function (Location $record): string {
                        $run = $record->latestSetupSyncRun;
                        if (! $run) {
                            return 'no_sync';
                        }

                        return $run->status;
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'dispatched' => __('Sync started'),
                        'blocked' => __('Blocked'),
                        'duplicate_skipped' => __('Duplicate skipped'),
                        'failed' => __('Failed'),
                        default => __('No sync yet'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'dispatched' => 'success',
                        'blocked' => 'danger',
                        'duplicate_skipped' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('scorecard_score')
                    ->visible(false)
                    ->label(__('Location Score'))
                    ->tooltip(__('A summary score based on reviews, alerts, profile data, and growth signals.'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['score'])
                    ->badge()
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('scorecard_risk_level')
                    ->label(__('Risk Level'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(false)
                    ->tooltip(__('How urgently this location may need attention.'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['health_label'])
                    ->badge()
                    ->color(fn (string $state): string => self::riskColor($state))
                    ->formatStateUsing(fn (string $state): string => __($state))
                    ->sortable(false),
                TextColumn::make('scorecard_average_rating')
                    ->label(__('Avg Rating'))
                    ->tooltip(__('Rating from the latest Google profile data.'))
                    ->state(fn (Location $record): string => self::latestProfileRatingLabel($record))
                    ->badge()
                    ->color(fn (Location $record): string => self::ratingColor(self::latestProfileSnapshot($record)?->rating))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('scorecard_unanswered_reviews')
                    ->label(__('Unanswered'))
                    ->tooltip(__('Reviews that may still need a reply.'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['unanswered_reviews'])
                    ->badge()
                    ->color(fn (int $state): string => self::countColor($state))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('scorecard_open_risk_alerts')
                    ->label(__('Open Alerts'))
                    ->tooltip(__('Open alerts for risky reviews or reputation issues.'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['risky_reviews_open'])
                    ->badge()
                    ->color(fn (int $state): string => self::countColor($state))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('latest_seo_post_date')
                    ->label(__('Latest SEO Post'))
                    ->tooltip(__('Most recent Google profile post date when available.'))
                    ->state(fn (Location $record): string => optional(LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->first()?->latest_post_at)->format(config('app.date_format')) ?? '-')
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('seo_days_since_last_post')
                    ->label(__('Days Since Post'))
                    ->tooltip(__('Days since the latest Google profile post.'))
                    ->state(fn (Location $record): string => (string) (LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->first()?->effectiveDaysSinceLatestPost() ?? '-'))
                    ->badge()
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('seo_total_photos')
                    ->label(__('Total Photos'))
                    ->tooltip(__('Photo count from the latest Google profile data.'))
                    ->state(fn (Location $record): string => (string) (self::latestProfileSnapshot($record)?->total_photos ?? '-'))
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('open_seo_suggestion_count')
                    ->label(__('Open SEO Suggestions'))
                    ->tooltip(__('Open suggestions to improve this location\'s Google presence.'))
                    ->state(fn (Location $record): int => LocationSeoSuggestion::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->whereIn('status', ['suggested', 'accepted', 'planned'])->count())
                    ->badge()
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('seo_profile_completeness_score')
                    ->label(__('Profile Completeness'))
                    ->tooltip(__('How complete the Google profile data appears.'))
                    ->state(fn (Location $record): string => (string) (LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->value('profile_completeness_score') ?? '-'))
                    ->suffix(fn (Location $record): string => LocationSeoSnapshot::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->latest('synced_at')->value('profile_completeness_score') === null ? '' : '%')
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('upcoming_event_opportunity_count')
                    ->label(__('SEO Opportunities'))
                    ->tooltip(__('Detected growth opportunities for this location.'))
                    ->state(fn (Location $record): int => LocationSeoEventOpportunity::query()->where('tenant_id', $record->tenant_id)->where('location_id', $record->id)->whereIn('status', ['discovered', 'suggested'])->where(fn ($query) => $query->whereNull('event_date')->orWhereDate('event_date', '>=', now()->toDateString()))->count())
                    ->badge()
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('scorecard_reply_drafts_needing_approval')
                    ->label(__('Drafts Need Approval'))
                    ->tooltip(__('AI reply drafts waiting for review.'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation(Filament::getTenant(), $record, auth()->user())['metrics']['reply_drafts_pending_approval'])
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('qr_total_scans')
                    ->label(__('QR scans'))
                    ->tooltip(__('Total QR scan count across all review request assets for this location.'))
                    ->state(fn (Location $record, QrScanMetricsService $service): int => $service->locationMetrics(Filament::getTenant(), $record)['qr_total_scans'])
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('qr_assets')
                    ->label(__('QR assets'))
                    ->tooltip(__('Active vs total QR review assets for this location.'))
                    ->state(fn (Location $record, QrScanMetricsService $service): string => $service->locationMetrics(Filament::getTenant(), $record)['qr_active_assets_count'].' / '.$service->locationMetrics(Filament::getTenant(), $record)['qr_total_assets_count'])
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('qr_last_scanned_at')
                    ->label(__('Last QR scan'))
                    ->tooltip(__('Most recent QR scan date for this location.'))
                    ->state(fn (Location $record, QrScanMetricsService $service): string => self::relativeDate($service->locationMetrics(Filament::getTenant(), $record)['qr_last_scanned_at']))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('review_requests_sent')
                    ->label(__('Review requests'))
                    ->tooltip(__('Total review requests sent from campaigns for this location.'))
                    ->state(fn (Location $record, ReviewRequestMetricsService $service): int => $service->locationMetrics(Filament::getTenant(), $record)['review_requests_total_sent'])
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(false),
                TextColumn::make('review_requests_last_sent_at')
                    ->label(__('Last request'))
                    ->tooltip(__('Most recent review request campaign sent for this location.'))
                    ->state(fn (Location $record, ReviewRequestMetricsService $service): string => self::relativeDate($service->locationMetrics(Filament::getTenant(), $record)['review_requests_last_sent_at']))
                    ->sortable(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('next_step')
                    ->label(__('Next step'))
                    ->tooltip(__('The canonical owner of the most useful next action for this location.'))
                    ->state(function (Location $record): string {
                        $health = app(LocalSeoHealthService::class)->forLocation($record);
                        $opportunity = $health['top_opportunity'] ?? null;

                        return $opportunity === null
                            ? (string) ($health['cta_label'] ?? __('No important change right now'))
                            : (string) $opportunity['title'];
                    })
                    ->description(fn (Location $record): string => (string) (app(LocalSeoHealthService::class)->forLocation($record)['canonical_owner'] ?? ''))
                    ->url(fn (Location $record): ?string => app(LocalSeoHealthService::class)->forLocation($record)['cta_url'])
                    ->color('primary')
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
                ActionGroup::make([
                    ViewAction::make(),
                    Action::make('manageGoogleBusinessConnection')
                        ->label(__('Manage Google Business connection'))
                        ->icon('heroicon-o-link')
                        ->tooltip(__('View or refresh this location’s Bundle.social Google Business connection.'))
                        ->visible(fn (Location $record): bool => self::canManageGoogleBusinessConnection()
                            && app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected'])
                        ->url(fn (Location $record): string => LocationResource::getUrl(
                            'connect-google',
                            ['record' => $record],
                            true,
                            'dashboard',
                            tenant: Filament::getTenant(),
                        )),
                    Action::make('connectGoogleBusiness')
                        ->label(__('Connect Google Business'))
                        ->icon('heroicon-o-link')
                        ->tooltip(__('Connect this location’s Google Business Profile with Bundle.social.'))
                        ->visible(fn (Location $record): bool => self::canManageGoogleBusinessConnection()
                            && ! app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected'])
                        ->url(fn (Location $record): string => LocationResource::getUrl(
                            'connect-google',
                            ['record' => $record],
                            true,
                            'dashboard',
                            tenant: Filament::getTenant(),
                        )),
                    EditAction::make()
                        ->visible(fn (Location $record): bool => auth()->user()?->can('update', $record) ?? false),
                    Action::make('teamReviewRoutine')
                        ->label(__('Review reminders'))
                        ->icon('heroicon-o-bell-alert')
                        ->tooltip(__('Send one short reminder on working days asking staff to invite honest Google reviews.'))
                        ->visible(fn (Location $record): bool => self::canManageTeamReviewRoutine($record))
                        ->fillForm(fn (Location $record): array => [
                            'is_enabled' => (bool) TeamReviewRoutine::query()
                                ->where('tenant_id', $record->tenant_id)
                                ->where('location_id', $record->id)
                                ->value('is_enabled'),
                        ])
                        ->schema([
                            Toggle::make('is_enabled')
                                ->label(__('Daily review reminder on working days'))
                                ->helperText(__('Staff who work that day and receive alerts for this location get one short reminder. Preferences, quiet hours and working hours still apply.')),
                        ])
                        ->modalHeading(__('Team review reminders'))
                        ->modalDescription(__('A lightweight nudge — not training. One reminder per working day, with the review link or QR guidance.'))
                        ->modalSubmitActionLabel(__('Save'))
                        ->action(function (array $data, Location $record): void {
                            TeamReviewRoutine::query()->updateOrCreate(
                                [
                                    'tenant_id' => $record->tenant_id,
                                    'location_id' => $record->id,
                                ],
                                [
                                    'is_enabled' => (bool) ($data['is_enabled'] ?? false),
                                    'created_by_user_id' => auth()->id(),
                                ],
                            );

                            Notification::make()
                                ->title(__('Team review reminders updated.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('seoSuggestions')
                        /*
                         * Step 29A — Content Ideas is the customer-facing "what
                         * to post next" page. The legacy SEO queue stays only
                         * as a rollback when Content Ideas is switched off.
                         */
                        ->label(fn (): string => app(ContentOpportunityPoolService::class)->enabled()
                            ? __('Content Ideas')
                            : __('SEO Suggestions'))
                        ->icon('heroicon-o-light-bulb')
                        ->tooltip(__('Ideas only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'))
                        ->url(fn (): string => app(ContentOpportunityPoolService::class)->enabled()
                            ? ContentIdeas::getUrl()
                            : LocationSeoSuggestionResource::getUrl('index')),
                    Action::make('growthPlan')
                        ->label(__('Growth Plan'))
                        ->icon('heroicon-o-rocket-launch')
                        ->url(fn (): string => LocationGrowthPlanResource::getUrl('index')),
                    Action::make('viewReviewSyncs')
                        ->label(__('Review Import History'))
                        ->icon('heroicon-o-clock')
                        ->url(fn (): string => ReviewSyncRunResource::getUrl('index')),
                    Action::make('viewProfileSyncs')
                        ->label(__('Google Profile Data Updates'))
                        ->icon('heroicon-o-queue-list')
                        ->url(fn (): string => BusinessProfileSyncRunResource::getUrl('index')),
                    Action::make('syncReviewsNow')
                        ->label(__('Sync Reviews Now'))
                        ->icon('heroicon-o-arrow-path')
                        ->tooltip(__('Queue a safe review import for this location. Nothing is posted publicly.'))
                        ->visible(fn (): bool => self::canManageSyncs())
                        ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchManualRefresh(
                            'sync_reviews_now',
                            $record,
                            fn () => $syncDispatchService->dispatchReviewSync(Filament::getTenant(), $record),
                        )),
                    Action::make('syncBusinessProfileNow')
                        ->label(__('Refresh Google profile data'))
                        ->icon('heroicon-o-building-storefront')
                        ->tooltip(__('Queue a Google profile data refresh so ratings, review counts, categories, and profile details can appear.'))
                        ->visible(fn (): bool => self::canManageSyncs())
                        ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchManualRefresh(
                            'refresh_google_profile_data',
                            $record,
                            fn () => $syncDispatchService->dispatchBusinessProfileSync(Filament::getTenant(), $record),
                        )),
                    Action::make('syncAllNow')
                        ->label(__('Refresh monitoring now'))
                        ->icon('heroicon-o-bolt')
                        ->tooltip(__('Queue review monitoring and Google profile data refreshes for this location.'))
                        ->visible(fn (): bool => self::canManageSyncs())
                        ->action(fn (Location $record, DataForSeoLocationSyncDispatchService $syncDispatchService): mixed => self::dispatchManualRefresh(
                            'refresh_monitoring_now',
                            $record,
                            fn () => $syncDispatchService->dispatchAllSyncs(Filament::getTenant(), $record),
                        )),
                    DeleteAction::make()
                        ->visible(fn (Location $record): bool => auth()->user()?->can('delete', $record) ?? false),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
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

    private static function latestProfileSnapshot(Location $record): ?BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('location_id', $record->id)
            ->latest('synced_at')
            ->first();
    }

    private static function googleBusinessConnectionState(Location $record): string
    {
        $connection = app(BundleGoogleBusinessConnectionService::class)->forLocation($record);

        if ($connection['connected']) {
            return 'connected';
        }

        if (($connection['conflict'] ?? false) === true) {
            return 'needs_attention';
        }

        $health = app(LocationConnectionHealthService::class)->forLocation($record);

        return match ($health['state']) {
            LocationConnectionState::NEEDS_LOCATION_MAPPING,
            LocationConnectionState::NEEDS_RECONNECT,
            LocationConnectionState::NEEDS_ATTENTION => 'needs_verification',
            default => 'setup_required',
        };
    }

    private static function googleBusinessConnectionLabel(string $state): string
    {
        return match ($state) {
            'connected' => __('Connected'),
            'needs_verification' => __('Not connected for publishing'),
            'needs_attention' => __('Connected elsewhere'),
            default => __('Not connected for publishing'),
        };
    }

    private static function googleBusinessConnectionColor(string $state): string
    {
        return match ($state) {
            'connected' => 'success',
            'needs_verification' => 'warning',
            'needs_attention' => 'warning',
            default => 'gray',
        };
    }

    private static function googleBusinessConnectionTooltip(Location $record): string
    {
        return match (self::googleBusinessConnectionState($record)) {
            'connected' => __('Connected. Greplio can post updates and publish approved review replies for this location.'),
            'needs_verification' => __('Greplio found a possible Bundle.social connection, but it could not verify this exact location. Refresh or reconnect Google Business.'),
            'needs_attention' => __('This Google Business Profile is also connected elsewhere and cannot be used for publishing until the connection is corrected.'),
            default => __('Connect this location’s Google Business Profile through Bundle.social before Greplio can post updates or publish review replies.'),
        };
    }

    private static function latestProfileRatingLabel(Location $record): string
    {
        $rating = self::latestProfileSnapshot($record)?->rating;

        return $rating === null ? __('Waiting for Google data') : number_format($rating, 1);
    }

    private static function dispatchManualRefresh(string $action, Location $record, callable $callback): null
    {
        $key = self::manualRefreshRateLimitKey($action, $record);

        if (RateLimiter::tooManyAttempts($key, self::MANUAL_REFRESH_DAILY_LIMIT)) {
            Notification::make()
                ->warning()
                ->title(__('Manual refresh limit reached for today. Greplio still updates this location automatically.'))
                ->send();

            return null;
        }

        RateLimiter::hit($key, now()->diffInSeconds(now()->endOfDay()) + 1);

        return self::dispatchSafely($callback);
    }

    private static function dispatchSafely(callable $callback): null
    {
        try {
            $callback();

            Notification::make()
                ->success()
                ->title(__('Refresh started. Updates may take a few minutes to appear.'))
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

    private static function manualRefreshRateLimitKey(string $action, Location $record): string
    {
        return implode(':', [
            'greplio',
            'manual-refresh',
            now()->toDateString(),
            'tenant',
            Filament::getTenant()?->id ?? $record->tenant_id,
            'location',
            $record->id,
            $action,
        ]);
    }

    private static function locationAddressTooltip(Location $record): string
    {
        $address = collect([
            $record->formatted_address,
            $record->address_line_1,
            $record->address_line_2,
            $record->city,
            $record->state,
            $record->postal_code,
            $record->country,
        ])
            ->filter(fn (?string $part): bool => filled($part))
            ->unique()
            ->implode(', ');

        return filled($address) ? $address : __('Address not available yet');
    }

    private static function statusColor(string $state): string
    {
        return match ($state) {
            LocationStatus::ACTIVE => 'success',
            LocationStatus::INACTIVE, LocationStatus::ARCHIVED => 'gray',
            default => str($state)->contains(['error', 'attention', 'failed']) ? 'danger' : 'warning',
        };
    }

    private static function ratingColor(?float $rating): string
    {
        if ($rating === null) {
            return 'gray';
        }

        return match (true) {
            $rating >= 4.5 => 'success',
            $rating >= 3.5 => 'warning',
            default => 'danger',
        };
    }

    private static function countColor(int $count): string
    {
        return match (true) {
            $count === 0 => 'gray',
            $count < 10 => 'warning',
            default => 'danger',
        };
    }

    private static function riskColor(string $state): string
    {
        return match ($state) {
            'Healthy' => 'success',
            'Watch' => 'warning',
            'At Risk' => 'danger',
            default => 'gray',
        };
    }

    private static function canManageSyncs(): bool
    {
        return self::canUseAction(TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS);
    }

    private static function canManageGoogleBusinessConnection(): bool
    {
        return self::canUseAction(TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES);
    }

    /**
     * Step 24H.4 — the review routine is review work, so it follows the
     * review-management permission.
     */
    private static function canManageTeamReviewRoutine(Location $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id
            && self::canUseAction(TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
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

    private static function relativeDate($date): string
    {
        if ($date === null) {
            return '-';
        }

        $carbon = $date instanceof Carbon ? $date : Carbon::parse($date);

        return $carbon->diffForHumans();
    }
}
