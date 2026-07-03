<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ViewReviewRiskAlert;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas\ReviewRiskAlertInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ReviewRiskAlertResource extends Resource
{
    protected static ?string $model = ReviewRiskAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 40;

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
            ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeTableQuery($query))
            ->columns([
                ReviewManagementLocationColumn::make(),
                TextColumn::make('review.rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->state(fn (ReviewRiskAlert $record): string => self::ratingLabel($record))
                    ->sortable(false),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->state(fn (ReviewRiskAlert $record): string => self::reviewText($record))
                    ->tooltip(fn (ReviewRiskAlert $record): string => self::reviewText($record))
                    ->formatStateUsing(fn (string $state): HtmlString => self::reviewPreview($state))
                    ->html()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'review',
                        fn (Builder $reviewQuery): Builder => $reviewQuery->where('review_text', 'like', "%{$search}%"),
                    )),
                TextColumn::make('issues')
                    ->label(__('Issues'))
                    ->state(fn (ReviewRiskAlert $record): HtmlString => self::issueBadges($record))
                    ->html(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->tooltip(__('Highest severity across the issues shown for this review.'))
                    ->state(fn (ReviewRiskAlert $record): string => self::overallSeverity($record))
                    ->badge()
                    ->color(fn (string $state): string => self::severityColor($state))
                    ->formatStateUsing(fn (string $state): string => self::severityLabel($state)),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Overall status for this risky review.'))
                    ->state(fn (ReviewRiskAlert $record): string => self::overallStatus($record))
                    ->badge()
                    ->color(fn (string $state): string => self::overallStatusColor($state))
                    ->formatStateUsing(fn (string $state): string => self::overallStatusLabel($state)),
                TextColumn::make('review_received_at')
                    ->label(__('Received'))
                    ->tooltip(__('Date the customer review was received.'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->recordAction('viewAlertDetails')
            ->recordActions([
                ActionGroup::make([
                    self::viewAlertDetailsAction(),
                    self::openOriginalReviewAction(),
                    self::markHandledAction(),
                    self::checkReportabilityAction(),
                    self::dismissAction(),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    self::markHandledBulkAction(),
                    self::dismissBulkAction(),
                ]),
            ])
            ->defaultSort('review_received_at', 'desc')
            ->emptyStateHeading(__('No risk alerts yet'))
            ->emptyStateDescription(__('Risk alerts appear after reviews are synced and analyzed for urgent language, low ratings, or sensitive issues. Add a location and sync reviews first; Greplio will then show alerts that need attention.'));
    }

    public static function detailViewData(ReviewRiskAlert $record): array
    {
        $record->loadMissing([
            'location',
            'review.riskAlerts',
            'review.latestReportabilityAnalysis',
            'review.replyDrafts',
        ]);

        $issues = self::issueEntries($record);
        $reportability = $record->review?->latestReportabilityAnalysis;
        $suggestedReply = self::latestSuggestedReply($record);

        return [
            'summaryRows' => [
                ['label' => __('Location'), 'value' => self::locationLabel($record)],
                ['label' => __('Rating'), 'value' => self::ratingLabel($record)],
                ['label' => __('Received'), 'value' => $record->review?->reviewed_at?->format(config('app.datetime_format')) ?? '-'],
                ['label' => __('Status'), 'value' => self::overallStatusLabel(self::overallStatus($record)), 'badge' => self::overallStatusColor(self::overallStatus($record))],
                ['label' => __('Severity'), 'value' => self::severityLabel(self::overallSeverity($record)), 'badge' => self::severityColor(self::overallSeverity($record))],
                ['label' => __('Reportability Status'), 'value' => self::reportabilityStatusLabel($reportability)],
            ],
            'reviewText' => self::reviewText($record),
            'reviewTextMuted' => ! self::hasReviewText($record),
            'issues' => $issues->all(),
            'suggestedNextAction' => self::suggestedNextAction($record),
            'suggestedReply' => $suggestedReply?->draft_text,
            'originalReviewUrl' => self::originalReviewUrl($record),
        ];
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
            ->distinct('review_id')
            ->count('review_id');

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

    private static function scopeTableQuery(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();
        $reviewTable = (new Review)->getTable();

        $representativeIds = ReviewRiskAlert::query()
            ->tap(fn (Builder $subquery): Builder => LocationScopedDashboardResource::scope($subquery))
            ->selectRaw('MIN(id)')
            ->groupBy('review_id');

        return $query
            ->whereIn("{$table}.id", $representativeIds)
            ->select("{$table}.*")
            ->selectSub(
                Review::query()
                    ->select('reviewed_at')
                    ->whereColumn("{$reviewTable}.id", "{$table}.review_id")
                    ->limit(1),
                'review_received_at',
            )
            ->with([
                'location',
                'review.riskAlerts',
                'review.latestReportabilityAnalysis',
                'review.replyDrafts' => fn ($relationshipQuery) => $relationshipQuery->latest('updated_at'),
            ]);
    }

    private static function viewAlertDetailsAction(): Action
    {
        return Action::make('viewAlertDetails')
            ->label(__('View details'))
            ->icon('heroicon-o-eye')
            ->slideOver()
            ->modalWidth('5xl')
            ->modalHeading(fn (ReviewRiskAlert $record): string => __('Risk review · :location', [
                'location' => self::locationLabel($record),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions([
                self::openOriginalReviewAction('openOriginalReviewFromDetails'),
                self::markHandledAction('markHandledFromDetails'),
                self::checkReportabilityAction('checkReportabilityFromDetails'),
                self::dismissAction('dismissAlertFromDetails'),
            ])
            ->schema([
                Section::make(__('Risk Details'))
                    ->schema([
                        Placeholder::make('risk_details')
                            ->label('')
                            ->content(fn (ReviewRiskAlert $record): HtmlString => new HtmlString(view(
                                'filament.dashboard.review-risk-alerts.details',
                                self::detailViewData($record),
                            )->render()))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function openOriginalReviewAction(string $name = 'openOriginalReview'): Action
    {
        return Action::make($name)
            ->label(__('Open Original Review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (ReviewRiskAlert $record): ?string => self::originalReviewUrl($record))
            ->openUrlInNewTab()
            ->extraAttributes(['rel' => 'noopener noreferrer'])
            ->visible(fn (ReviewRiskAlert $record): bool => self::originalReviewUrl($record) !== null);
    }

    private static function markHandledAction(string $name = 'markHandled'): Action
    {
        return Action::make($name)
            ->label(__('Mark handled'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (ReviewRiskAlert $record): bool => self::overallStatus($record) === ReviewRiskAlertStatus::OPEN)
            ->action(function (ReviewRiskAlert $record): void {
                $updated = self::alertsQueryForRecord($record)
                    ->where('status', ReviewRiskAlertStatus::OPEN)
                    ->update([
                        'status' => ReviewRiskAlertStatus::ACKNOWLEDGED,
                    ]);

                Notification::make()
                    ->success()
                    ->title(__('Handled :count related risk alerts.', ['count' => $updated]))
                    ->send();
            });
    }

    private static function checkReportabilityAction(string $name = 'checkReportability'): Action
    {
        return Action::make($name)
            ->label(__('Check reportability'))
            ->icon('heroicon-o-flag')
            ->visible(fn (ReviewRiskAlert $record): bool => $record->review !== null && (
                (int) ($record->review->rating ?? 0) <= 3
                || $record->review->latestReportabilityAnalysis !== null
            ))
            ->action(function (ReviewRiskAlert $record, ReviewReportabilityService $service): void {
                if ($record->review === null) {
                    return;
                }

                $service->analyzeReview($record->review, true);

                Notification::make()
                    ->success()
                    ->title(__('Reportability checked.'))
                    ->send();
            });
    }

    private static function dismissAction(string $name = 'dismissAlert'): Action
    {
        return Action::make($name)
            ->label(__('Dismiss'))
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (ReviewRiskAlert $record): bool => self::overallStatus($record) !== ReviewRiskAlertStatus::RESOLVED)
            ->action(function (ReviewRiskAlert $record): void {
                $updated = self::alertsQueryForRecord($record)->update([
                    'status' => ReviewRiskAlertStatus::RESOLVED,
                    'resolved_at' => now(),
                ]);

                Notification::make()
                    ->success()
                    ->title(__('Dismissed :count related risk alerts.', ['count' => $updated]))
                    ->send();
            });
    }

    private static function markHandledBulkAction(): BulkAction
    {
        return BulkAction::make('markHandledSelected')
            ->label(__('Mark handled'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->action(function (EloquentCollection $records): void {
                $updated = 0;

                foreach ($records as $record) {
                    $updated += self::alertsQueryForRecord($record)
                        ->where('status', ReviewRiskAlertStatus::OPEN)
                        ->update([
                            'status' => ReviewRiskAlertStatus::ACKNOWLEDGED,
                        ]);
                }

                Notification::make()
                    ->success()
                    ->title(__('Handled :count related risk alerts.', ['count' => $updated]))
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function dismissBulkAction(): BulkAction
    {
        return BulkAction::make('dismissSelected')
            ->label(__('Dismiss'))
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->action(function (EloquentCollection $records): void {
                $updated = 0;

                foreach ($records as $record) {
                    $updated += self::alertsQueryForRecord($record)->update([
                        'status' => ReviewRiskAlertStatus::RESOLVED,
                        'resolved_at' => now(),
                    ]);
                }

                Notification::make()
                    ->success()
                    ->title(__('Dismissed :count related risk alerts.', ['count' => $updated]))
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function alertsQueryForRecord(ReviewRiskAlert $record): Builder
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->where('review_id', $record->review_id);
    }

    /**
     * @return EloquentCollection<int, ReviewRiskAlert>
     */
    private static function alertsForReview(ReviewRiskAlert $record): EloquentCollection
    {
        if ($record->review === null) {
            return new EloquentCollection([$record]);
        }

        if ($record->review->relationLoaded('riskAlerts')) {
            return $record->review->riskAlerts;
        }

        return $record->review->riskAlerts()->get();
    }

    /**
     * @return Collection<int, array{category: string, severity: string, why: string}>
     */
    private static function issueEntries(ReviewRiskAlert $record): Collection
    {
        return self::displayableAlerts($record)
            ->groupBy('category')
            ->map(function (Collection $alerts, string $category): array {
                /** @var ReviewRiskAlert $alert */
                $alert = $alerts
                    ->sortByDesc(fn (ReviewRiskAlert $item): int => self::severityRank($item->severity))
                    ->first();

                $reasons = $alerts
                    ->map(fn (ReviewRiskAlert $item): string => self::flagReason($item))
                    ->filter()
                    ->unique()
                    ->values();

                return [
                    'category' => self::categoryLabel($category),
                    'severity' => self::severityLabel($alert->severity),
                    'why' => $reasons->isNotEmpty() ? $reasons->implode(' ') : '-',
                ];
            })
            ->values();
    }

    /**
     * @return Collection<int, ReviewRiskAlert>
     */
    private static function displayableAlerts(ReviewRiskAlert $record): Collection
    {
        return self::alertsForReview($record)
            ->filter(fn (ReviewRiskAlert $alert): bool => self::shouldDisplayAlert($alert, $record->review))
            ->sortByDesc(fn (ReviewRiskAlert $alert): int => self::severityRank($alert->severity))
            ->values();
    }

    private static function shouldDisplayAlert(ReviewRiskAlert $alert, ?Review $review): bool
    {
        if ($review === null || filled($review->review_text)) {
            return true;
        }

        return match ($alert->category) {
            ReviewRiskCategory::LOW_RATING => true,
            ReviewRiskCategory::RISKY_KEYWORD,
            ReviewRiskCategory::INDUSTRY_KEYWORD => filled($alert->matched_keyword),
            default => false,
        };
    }

    private static function overallSeverity(ReviewRiskAlert $record): string
    {
        $severity = self::displayableAlerts($record)
            ->sortByDesc(fn (ReviewRiskAlert $alert): int => self::severityRank($alert->severity))
            ->first()?->severity;

        return is_string($severity) ? $severity : 'low';
    }

    private static function overallStatus(ReviewRiskAlert $record): string
    {
        $statuses = self::alertsForReview($record)->pluck('status')->filter();

        if ($statuses->contains(ReviewRiskAlertStatus::OPEN)) {
            return ReviewRiskAlertStatus::OPEN;
        }

        if ($statuses->contains(ReviewRiskAlertStatus::ACKNOWLEDGED)) {
            return ReviewRiskAlertStatus::ACKNOWLEDGED;
        }

        return ReviewRiskAlertStatus::RESOLVED;
    }

    private static function overallStatusLabel(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => __('Open'),
            ReviewRiskAlertStatus::ACKNOWLEDGED => __('Handled'),
            ReviewRiskAlertStatus::RESOLVED => __('Dismissed'),
            default => __('Handled'),
        };
    }

    private static function overallStatusColor(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => 'danger',
            ReviewRiskAlertStatus::ACKNOWLEDGED => 'warning',
            ReviewRiskAlertStatus::RESOLVED => 'gray',
            default => 'gray',
        };
    }

    private static function categoryLabel(string $category): string
    {
        return match ($category) {
            ReviewRiskCategory::LOW_RATING => __('Low rating'),
            ReviewRiskCategory::RISKY_KEYWORD => __('Keyword match'),
            ReviewRiskCategory::UNANSWERED_NEGATIVE => __('Escalation needed'),
            ReviewRiskCategory::INDUSTRY_KEYWORD => __('Compliance concern'),
            ReviewRiskCategory::REVIEW_INTELLIGENCE => __('Brand risk'),
            default => __(str($category)->replace('_', ' ')->headline()->toString()),
        };
    }

    private static function severityLabel(string $severity): string
    {
        return __(str($severity)->headline()->toString());
    }

    private static function severityColor(string $severity): string
    {
        return match ($severity) {
            'low' => 'gray',
            ReviewRiskSeverity::MEDIUM => 'warning',
            ReviewRiskSeverity::HIGH => 'danger',
            ReviewRiskSeverity::CRITICAL => 'danger',
            default => 'gray',
        };
    }

    private static function severityRank(?string $severity): int
    {
        return match ($severity) {
            ReviewRiskSeverity::CRITICAL => 4,
            ReviewRiskSeverity::HIGH => 3,
            ReviewRiskSeverity::MEDIUM => 2,
            'low' => 1,
            default => 0,
        };
    }

    private static function reviewText(ReviewRiskAlert $record): string
    {
        return filled($record->review?->review_text)
            ? (string) $record->review?->review_text
            : __('Rating only');
    }

    private static function hasReviewText(ReviewRiskAlert $record): bool
    {
        return filled($record->review?->review_text);
    }

    private static function ratingLabel(ReviewRiskAlert $record): string
    {
        if ($record->review === null || $record->review->rating === null) {
            return '-';
        }

        $ratingMax = $record->review->rating_max ?? 5;

        return "{$record->review->rating}/{$ratingMax}";
    }

    private static function issueBadges(ReviewRiskAlert $record): HtmlString
    {
        $issues = self::issueEntries($record);

        if ($issues->isEmpty()) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">-</span>');
        }

        $badges = $issues
            ->map(fn (array $issue): string => '<span class="inline-flex items-center rounded-md bg-gray-50 px-2 py-1 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10">'.e($issue['category']).'</span>')
            ->implode(' <span class="text-gray-300 dark:text-gray-600">&middot;</span> ');

        return new HtmlString('<div class="flex max-w-[24rem] flex-wrap gap-1.5">'.$badges.'</div>');
    }

    private static function reviewPreview(string $text): HtmlString
    {
        $classes = $text === __('Rating only')
            ? 'line-clamp-2 max-w-[24rem] min-h-[3.5rem] whitespace-normal break-words text-sm leading-5 text-gray-500 dark:text-gray-400'
            : 'line-clamp-2 max-w-[24rem] min-h-[3.5rem] whitespace-normal break-words text-sm leading-5';

        return new HtmlString('<div class="'.$classes.'">'.e(Str::limit(Str::squish($text), 160)).'</div>');
    }

    private static function flagReason(ReviewRiskAlert $alert): string
    {
        if (filled($alert->summary)) {
            return (string) $alert->summary;
        }

        if (filled($alert->matched_keyword)) {
            return __('Matched keyword: :keyword.', ['keyword' => $alert->matched_keyword]);
        }

        if ($alert->category === ReviewRiskCategory::LOW_RATING && $alert->review?->rating !== null) {
            return __('Customer left a :rating-star review.', ['rating' => $alert->review->rating]);
        }

        if ($alert->category === ReviewRiskCategory::UNANSWERED_NEGATIVE) {
            return __('Low-rating review still needs a response.');
        }

        return '-';
    }

    private static function suggestedNextAction(ReviewRiskAlert $record): string
    {
        $actions = self::displayableAlerts($record)
            ->pluck('recommended_action')
            ->filter()
            ->unique()
            ->values();

        if ($actions->contains('escalate_to_manager')) {
            return __('Escalate this review to a manager and capture any follow-up notes.');
        }

        if ($actions->contains('reply_now')) {
            return __('Review the feedback, prepare a careful reply, and decide whether escalation is needed.');
        }

        if (self::displayableAlerts($record)->contains(fn (ReviewRiskAlert $alert): bool => $alert->category === ReviewRiskCategory::LOW_RATING)) {
            return __('Review the low rating, decide whether it needs a response, and check reportability if the content seems unsafe or off-topic.');
        }

        return '-';
    }

    private static function latestSuggestedReply(ReviewRiskAlert $record): ?ReviewReplyDraft
    {
        if ($record->review === null) {
            return null;
        }

        if ($record->review->relationLoaded('replyDrafts')) {
            return $record->review->replyDrafts->first();
        }

        return $record->review->replyDrafts()->latest('updated_at')->first();
    }

    private static function reportabilityStatusLabel(?ReviewReportabilityAnalysis $analysis): string
    {
        if ($analysis === null) {
            return '-';
        }

        return match (true) {
            filled($analysis->report_status) && in_array($analysis->report_status, ['removed', 'no_action'], true) => __('Removed / resolved'),
            $analysis->manually_reported_at !== null || $analysis->report_status === 'reported_manually' => __('Reported manually'),
            $analysis->status === 'likely_reportable' => __('Likely reportable'),
            $analysis->status === 'possibly_reportable' => __('Possibly reportable'),
            $analysis->status === 'needs_human_review' => __('Human review'),
            $analysis->status === 'not_reportable' => __('Not reportable'),
            default => __('Needs review'),
        };
    }

    private static function originalReviewUrl(ReviewRiskAlert $record): ?string
    {
        return $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review);
    }

    private static function locationLabel(ReviewRiskAlert $record): string
    {
        $name = (string) ($record->location?->name ?: __('Unknown location'));
        $locality = ReviewManagementLocationColumn::locality($record->location);

        return filled($locality) ? "{$name} {$locality}" : $name;
    }
}
