<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Jobs\Greplio\AnalyzeReviewReportabilityJob;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\TenantPermissionService;
use App\Support\Greplio\Reportability\ReportabilityReportingGuide;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Step 27B — Reportable Reviews, the specialist workflow.
 *
 * One canonical classification, plain language, three questions answered in
 * seconds: which review, why Greplio flagged it, what to do. The table shows
 * only canonical cases (plus anything a human already reported), and the
 * slide-over carries the review, the policy reason, the evidence and the human
 * reporting step.
 *
 * No provider, model, confidence score or internal taxonomy code is ever
 * rendered here.
 */
class ReviewReportabilityAnalysisResource extends Resource
{
    protected static ?string $model = ReviewReportabilityAnalysis::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make()
                    ->extraCellAttributes(['class' => 'min-w-[7rem] align-top']),
                TextColumn::make('review')
                    ->label(__('Review'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => self::reviewPlainText($record))
                    ->formatStateUsing(fn (string $state, ReviewReportabilityAnalysis $record): HtmlString => self::reviewCellHtml($record))
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => self::reviewPlainText($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyReviewSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[12rem] lg:min-w-[16rem]']),
                TextColumn::make('greplio_found')
                    ->label(__('Greplio found'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['reason'])
                    ->formatStateUsing(fn (string $state, ReviewReportabilityAnalysis $record): HtmlString => self::foundCellHtml($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyFoundSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[11rem] lg:min-w-[15rem]']),
                TextColumn::make('policy')
                    ->label(__('Policy'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => (string) (self::caseView($record)['policy_label'] ?? '—'))
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->extraCellAttributes(['class' => 'min-w-0 align-top lg:min-w-[9rem]']),
                TextColumn::make('recommendation')
                    ->label(__('Recommendation'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['recommendation'])
                    ->badge()
                    ->color(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['recommendation_tone'])
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
            ])
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
            ])
            ->recordAction('reviewCase')
            ->recordActions([
                self::reviewCaseAction(),
                ActionGroup::make([
                    self::openInGoogleAction(),
                    self::markReportedAction(),
                    self::replyHandoffAction(),
                    self::markNoActionResult(),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment('end')
            ->recordUrl(null)
            ->emptyStateHeading(__('No reviews need a reportability decision'))
            ->emptyStateDescription(__('Greplio only surfaces a review here when its text shows a credible Google policy problem. A negative review is not reportable just because it is unfair or damaging.'))
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReportabilityAnalyses::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['location', 'review', 'manuallyReportedBy'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $cases = app(ReportableReviewCaseService::class);

        /*
         * Rollback: with the canonical switch off the page falls back to the
         * legacy decision set, exactly as it was before Step 27B.
         */
        if (! $cases->enabled()) {
            return $query->whereNotIn('status', ['not_checked']);
        }

        return $cases->scopeVisibleCases($query);
    }

    public static function resolveThreshold(): int
    {
        return 5;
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
        return __('Reputation');
    }

    public static function getNavigationLabel(): string
    {
        return __('Reportable Reviews');
    }

    public static function getNavigationBadge(): ?string
    {
        return null;
    }

    public static function actionableCount(): int
    {
        $query = ReviewReportabilityAnalysis::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $cases = app(ReportableReviewCaseService::class);

        return $cases->scopeCaseTab($query, 'needs_review')->count();
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reportable Reviews');
    }

    public static function getModelLabel(): string
    {
        return __('Reportability case');
    }

    public static function canManageReviews(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    /**
     * One simple workflow, defined from the persisted human tracking state.
     * Every tab is a plain-language slice of the same dataset.
     *
     * @return array<string, Tab>
     */
    public static function tabs(): array
    {
        $counts = self::tabCounts();

        return [
            'needs_review' => Tab::make(__('Needs review'))
                ->badge($counts['needs_review'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'needs_review')),
            'reported' => Tab::make(__('Reported'))
                ->badge($counts['reported'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'reported')),
            'closed' => Tab::make(__('Closed'))
                ->badge($counts['closed'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'closed')),
            'all' => Tab::make(__('All cases'))
                ->badge($counts['all'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'all')),
        ];
    }

    public static function scopeStatusTab(Builder $query, string $tab): Builder
    {
        $cases = app(ReportableReviewCaseService::class);

        if ($cases->enabled()) {
            return $cases->scopeCaseTab($query, $tab);
        }

        return match ($tab) {
            'reported' => $query->where('report_status', ReviewReportStatus::REPORTED_MANUALLY),
            'closed' => $query->whereIn('report_status', ReportableReviewCaseService::CLOSED_REPORT_STATUSES),
            'needs_review' => $query->where('report_status', ReviewReportStatus::NOT_REPORTED),
            default => $query,
        };
    }

    /**
     * @return array{needs_review: int, reported: int, closed: int, all: int}
     */
    public static function tabCounts(): array
    {
        $base = fn (): Builder => static::getEloquentQuery();

        return [
            'needs_review' => self::scopeStatusTab($base(), 'needs_review')->count(),
            'reported' => self::scopeStatusTab($base(), 'reported')->count(),
            'closed' => self::scopeStatusTab($base(), 'closed')->count(),
            'all' => self::scopeStatusTab($base(), 'all')->count(),
        ];
    }

    // ── the slide-over ───────────────────────────────────────

    public static function reviewCaseAction(string $name = 'reviewCase'): Action
    {
        return Action::make($name)
            ->label(__('Review case'))
            ->icon('heroicon-o-flag')
            ->tooltip(__('See why Greplio flagged this review, the Google policy it may conflict with, and what to do.'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (ReviewReportabilityAnalysis $record): string => __('Reportability case · :location', [
                'location' => (string) ($record->location?->name ?: __('Unknown location')),
            ]))
            ->modalDescription(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['verdict_label'])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (): array => [
                self::openInGoogleAction('openInGoogleFromCase'),
                self::markReportedAction('markReportedFromCase'),
                self::replyHandoffAction('replyFromCase'),
                ActionGroup::make([
                    self::openOriginalReviewAction('openOriginalFromCase'),
                    self::viewCustomerIssueAction('viewCustomerIssueFromCase'),
                    self::markGoogleDeclinedAction('markDeclinedFromCase'),
                    self::markRemovedAction('markRemovedFromCase'),
                    self::markNoActionResult('dismissFromCase'),
                    self::reopenCaseAction('reopenFromCase'),
                    self::recheckAction('recheckFromCase'),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->schema(self::caseSchema());
    }

    /**
     * Empty sections are hidden: a manager never reads a blank block.
     *
     * @return array<int, Section>
     */
    private static function caseSchema(): array
    {
        return [
            Section::make(__('Customer review'))
                ->schema([
                    Placeholder::make('case_reviewer')
                        ->label(__('Reviewer'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::reviewerLabel($record)),
                    Placeholder::make('case_rating')
                        ->label(__('Rating'))
                        ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => self::ratingHtml($record)),
                    Placeholder::make('case_location')
                        ->label(__('Location'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => (string) ($record->location?->name ?: __('Unknown location'))),
                    Placeholder::make('case_received')
                        ->label(__('Received'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::receivedLabel($record)),
                    Placeholder::make('case_text')
                        ->label(__('Full review'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::reviewPlainText($record))
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Why Greplio flagged it'))
                ->schema([
                    Placeholder::make('case_verdict')
                        ->label(__('Case'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['verdict_label']),
                    Placeholder::make('case_sensitive')
                        ->label(__('Handling'))
                        ->visible(fn (ReviewReportabilityAnalysis $record): bool => (bool) $record->vnext_sensitive)
                        ->content(__('This review involves a serious allegation. Read it carefully before deciding.')),
                    Placeholder::make('case_reason')
                        ->label(__('What Greplio found'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['reason'])
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Google policy'))
                ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::caseView($record)['policy_label'] !== null)
                ->schema([
                    Placeholder::make('case_policy')
                        ->label(__('Policy may apply'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => (string) self::caseView($record)['policy_label']),
                    Placeholder::make('case_policy_description')
                        ->label(__('What Google says'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => (string) (self::caseView($record)['policy_description'] ?? ''))
                        ->columnSpanFull(),
                    Placeholder::make('case_policy_caveat')
                        ->label('')
                        ->content(__('Google decides whether a reported review stays or is removed.'))
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Evidence'))
                ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::caseView($record)['evidence'] !== []
                    || self::caseView($record)['missing_evidence'] !== [])
                ->schema([
                    Placeholder::make('case_evidence')
                        ->label(__('What Greplio found in the review'))
                        ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::caseView($record)['evidence'] !== [])
                        ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => self::evidenceHtml(self::caseView($record)['evidence']))
                        ->columnSpanFull(),
                    Placeholder::make('case_missing_evidence')
                        ->label(__('What is still unclear'))
                        ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::caseView($record)['missing_evidence'] !== [])
                        ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => self::evidenceHtml(self::caseView($record)['missing_evidence']))
                        ->columnSpanFull(),
                ])
                ->columns(1),
            Section::make(__('Greplio recommends'))
                ->schema([
                    Placeholder::make('case_recommendation')
                        ->label(__('Recommendation'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['recommendation']),
                    Placeholder::make('case_guidance')
                        ->label(__('Next step'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['guidance'] !== ''
                            ? self::caseView($record)['guidance']
                            : __('Use your judgement: Greplio cannot decide this for you.'))
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('How to report this review'))
                ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::reportingStepsAreRelevant($record))
                ->schema([
                    Placeholder::make('case_report_policy')
                        ->label(__('Policy'))
                        ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::caseView($record)['policy_label'] !== null)
                        ->content(fn (ReviewReportabilityAnalysis $record): string => (string) self::caseView($record)['policy_label']),
                    Placeholder::make('case_report_hint')
                        ->label(__('Guidance'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => ReportabilityReportingGuide::policyHint($record->vnext_policy_category))
                        ->columnSpanFull(),
                    Placeholder::make('case_report_steps')
                        ->label(__('Steps'))
                        ->content(fn (): HtmlString => self::orderedListHtml(ReportabilityReportingGuide::steps()))
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('What happens next'))
                ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::reportingOutcomeIsRelevant($record))
                ->schema([
                    Placeholder::make('case_report_outcome')
                        ->label('')
                        ->content(fn (): string => ReportabilityReportingGuide::whatHappensNext())
                        ->columnSpanFull(),
                    Placeholder::make('case_report_follow_up')
                        ->label('')
                        ->content(fn (): HtmlString => self::reportFollowUpHtml())
                        ->columnSpanFull(),
                ])
                ->columns(1),
            Section::make(__('Report status'))
                ->schema([
                    Placeholder::make('case_report_status')
                        ->label(__('Tracking'))
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::caseView($record)['report_status_label']),
                    Placeholder::make('case_reported_at')
                        ->label(__('Reported on'))
                        ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->manually_reported_at !== null)
                        ->content(fn (ReviewReportabilityAnalysis $record): string => self::timestampLabel($record->manually_reported_at)),
                    Placeholder::make('case_capability')
                        ->label('')
                        ->content(__('Greplio cannot submit a report to Google for you. Open the review in Google to report it, then mark it as reported here so your team keeps one shared record.'))
                        ->columnSpanFull(),
                ])
                ->columns(2),
        ];
    }

    // ── actions ──────────────────────────────────────────────

    /**
     * Greplio has no Google report API: the primary action opens the real review
     * in Google and the human reports it there.
     */
    public static function openInGoogleAction(string $name = 'openInGoogle'): Action
    {
        return Action::make($name)
            ->label(__('Open in Google to report'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->color('primary')
            ->button()
            ->url(fn (ReviewReportabilityAnalysis $record): ?string => self::reportUrl($record))
            ->openUrlInNewTab()
            ->extraAttributes(['rel' => 'noopener noreferrer'])
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::reportUrl($record) !== null);
    }

    public static function markReportedAction(string $name = 'markReported'): Action
    {
        return Action::make($name)
            ->label(__('Mark as reported'))
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->button()
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->report_status !== ReviewReportStatus::REPORTED_MANUALLY)
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $reportability): void {
                $reportability->markManuallyReported($record, auth()->user());

                Notification::make()
                    ->title(__('Marked as reported.'))
                    ->body(__('Greplio recorded that your team reported this review. Google still decides the outcome.'))
                    ->success()
                    ->send();
            });
    }

    public static function replyHandoffAction(string $name = 'replyHandoff'): Action
    {
        return Action::make($name)
            ->label(fn (ReviewReportabilityAnalysis $record): string => self::hasSuggestedReply($record)
                ? __('Review reply')
                : __('Generate reply'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('gray')
            ->button()
            ->url(fn (ReviewReportabilityAnalysis $record): string => self::reviewReplyHandoffUrl($record));
    }

    public static function openOriginalReviewAction(string $name = 'openOriginalReview'): Action
    {
        return Action::make($name)
            ->label(__('Open original review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (ReviewReportabilityAnalysis $record): ?string => self::reportUrl($record))
            ->openUrlInNewTab()
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::reportUrl($record) !== null);
    }

    /**
     * Step 26B/27B integration: a review can need a customer reply or recovery
     * and have a reportability case. The link appears only when the review
     * really produced a Customer Issue.
     */
    public static function viewCustomerIssueAction(string $name = 'viewCustomerIssue'): Action
    {
        return Action::make($name)
            ->label(__('View customer issue'))
            ->icon('heroicon-o-lifebuoy')
            ->url(fn (ReviewReportabilityAnalysis $record): ?string => $record->review !== null
                ? self::customerIssueUrl($record->review)
                : null)
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->review !== null
                && self::customerIssueUrl($record->review) !== null);
    }

    public static function markGoogleDeclinedAction(string $name = 'markGoogleDeclined'): Action
    {
        return Action::make($name)
            ->label(__('Google did not remove it'))
            ->icon('heroicon-o-x-circle')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->report_status !== ReviewReportStatus::REJECTED_BY_GOOGLE)
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $reportability): void {
                $reportability->updateReportStatus($record, ReviewReportStatus::REJECTED_BY_GOOGLE, auth()->user());

                Notification::make()
                    ->title(__('Case closed.'))
                    ->body(__('Google kept the review. The case stays in your history.'))
                    ->success()
                    ->send();
            });
    }

    public static function markRemovedAction(string $name = 'markRemoved'): Action
    {
        return Action::make($name)
            ->label(__('Google removed it'))
            ->icon('heroicon-o-check-badge')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->report_status !== ReviewReportStatus::REMOVED)
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $reportability): void {
                $reportability->updateReportStatus($record, ReviewReportStatus::REMOVED, auth()->user());

                Notification::make()
                    ->title(__('Marked as removed.'))
                    ->success()
                    ->send();
            });
    }

    public static function markNoActionResult(string $name = 'markNoAction'): Action
    {
        return Action::make($name)
            ->label(__('Dismiss'))
            ->icon('heroicon-o-archive-box')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->report_status !== ReviewReportStatus::NO_ACTION)
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $reportability): void {
                $reportability->updateReportStatus($record, ReviewReportStatus::NO_ACTION, auth()->user());

                Notification::make()
                    ->title(__('Dismissed.'))
                    ->body(__('Greplio keeps the case in your history and stops counting it as open.'))
                    ->success()
                    ->send();
            });
    }

    public static function reopenCaseAction(string $name = 'reopenCase'): Action
    {
        return Action::make($name)
            ->label(__('Reopen case'))
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->report_status !== ReviewReportStatus::NOT_REPORTED)
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $reportability): void {
                $reportability->updateReportStatus($record, ReviewReportStatus::NOT_REPORTED, auth()->user());

                Notification::make()
                    ->title(__('Case reopened.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Re-run the canonical analysis in the queue (never inside the request).
     */
    public static function recheckAction(string $name = 'recheck'): Action
    {
        return Action::make($name)
            ->label(__('Re-check this review'))
            ->icon('heroicon-o-arrow-path-rounded-square')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => self::canManageReviews()
                && $record->review_id !== null)
            ->action(function (ReviewReportabilityAnalysis $record): void {
                AnalyzeReviewReportabilityJob::dispatch((int) $record->review_id);

                Notification::make()
                    ->title(__('Re-check queued.'))
                    ->body(__('Greplio will update this case shortly.'))
                    ->success()
                    ->send();
            });
    }

    // ── presentation helpers ─────────────────────────────────

    /**
     * One plain-language view of a case, canonical when the switch is on and
     * legacy otherwise.
     *
     * @return array{
     *     verdict_label: string,
     *     verdict_key: string,
     *     policy_label: string|null,
     *     policy_description: string|null,
     *     reason: string,
     *     guidance: string,
     *     evidence: array<int, string>,
     *     missing_evidence: array<int, string>,
     *     recommendation: string,
     *     recommendation_tone: string,
     *     report_status_label: string,
     *     has_case: bool
     * }
     */
    public static function caseView(ReviewReportabilityAnalysis $record): array
    {
        if ($record->decision_engine === 'vnext') {
            return app(ReportableReviewCaseService::class)->decision($record);
        }

        return [
            'verdict_label' => (string) $record->reportRecommendationLabel(),
            'verdict_key' => 'legacy',
            'policy_label' => $record->recommended_policy_category !== null
                ? GoogleReviewReportCategory::label($record->recommended_policy_category)
                : null,
            'policy_description' => $record->recommended_policy_category !== null
                ? GoogleReviewReportCategory::description($record->recommended_policy_category)
                : null,
            'reason' => $record->ownerExplanation(),
            'guidance' => (string) ($record->suggested_report_note ?? ''),
            'evidence' => array_values(array_filter((array) ($record->evidence_snippets ?? []), fn ($item): bool => is_string($item) && $item !== '')),
            'missing_evidence' => array_values(array_filter((array) ($record->missing_evidence ?? []), fn ($item): bool => is_string($item) && $item !== '')),
            'recommendation' => (string) $record->reportRecommendationLabel(),
            'recommendation_tone' => self::recommendationTone($record),
            'report_status_label' => ReviewReportStatus::options()[$record->report_status] ?? __('Not reported'),
            'has_case' => true,
        ];
    }

    private static function recommendationTone(ReviewReportabilityAnalysis $record): string
    {
        if (in_array($record->status, ['likely_reportable', 'needs_human_review'], true)) {
            return 'danger';
        }

        if ($record->status === 'possibly_reportable') {
            return 'warning';
        }

        return 'gray';
    }

    private static function reviewPlainText(ReviewReportabilityAnalysis $record): string
    {
        $review = $record->review;

        if ($review === null) {
            return __('Review unavailable');
        }

        return ReviewResource::hasReviewText($review)
            ? (string) $review->review_text
            : __('Rating only');
    }

    private static function reviewCellHtml(ReviewReportabilityAnalysis $record): HtmlString
    {
        $review = $record->review;
        $stars = $review !== null
            ? ReviewResource::ratingCellHtml($review)
            : new HtmlString('');
        $text = e(self::reviewPlainText($record));

        return new HtmlString(
            '<div class="min-w-0 space-y-1">'.$stars
            .'<div class="line-clamp-3 whitespace-normal break-words text-sm text-gray-950 dark:text-white" tabindex="0">'.$text.'</div>'
            .'</div>',
        );
    }

    private static function foundCellHtml(ReviewReportabilityAnalysis $record): HtmlString
    {
        $view = self::caseView($record);

        return new HtmlString(
            '<div class="min-w-0 space-y-1">'
            .'<div class="text-xs font-medium text-gray-500 dark:text-gray-400">'.e($view['verdict_label']).'</div>'
            .'<div class="line-clamp-3 whitespace-normal break-words text-sm text-gray-950 dark:text-white">'.e($view['reason'] !== '' ? $view['reason'] : __('No policy reason in this review.')).'</div>'
            .'</div>',
        );
    }

    /**
     * @param  array<int, string>  $items
     */
    private static function evidenceHtml(array $items): HtmlString
    {
        $html = '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">';

        foreach ($items as $item) {
            $html .= '<li>'.e((string) $item).'</li>';
        }

        return new HtmlString($html.'</ul>');
    }

    /**
     * The manual reporting steps only help while the case is still unreported
     * and the canonical verdict supports reporting.
     */
    private static function reportingStepsAreRelevant(ReviewReportabilityAnalysis $record): bool
    {
        return self::reportingOutcomeIsRelevant($record)
            && $record->report_status !== ReviewReportStatus::REPORTED_MANUALLY;
    }

    /**
     * What happens after a report stays useful even once the case is reported.
     */
    private static function reportingOutcomeIsRelevant(ReviewReportabilityAnalysis $record): bool
    {
        return ReportabilityReportingGuide::reportingIsRelevant(self::caseView($record)['verdict_key']);
    }

    /**
     * @param  array<int, string>  $items
     */
    private static function orderedListHtml(array $items): HtmlString
    {
        $html = '<ol class="list-decimal space-y-1 pl-5 text-sm text-gray-950 dark:text-white">';

        foreach ($items as $item) {
            $html .= '<li>'.e($item).'</li>';
        }

        return new HtmlString($html.'</ol>');
    }

    private static function reportFollowUpHtml(): HtmlString
    {
        return new HtmlString(
            '<div class="space-y-1.5 text-sm text-gray-950 dark:text-white">'
            .'<p>'.e(ReportabilityReportingGuide::whatHappensNext()).'</p>'
            .'<p>'.e(ReportabilityReportingGuide::appealNote()).'</p>'
            .'<p class="flex flex-wrap items-center gap-x-2 gap-y-1">'
            .self::externalLinkHtml(ReportabilityReportingGuide::managementToolUrl(), ReportabilityReportingGuide::managementToolLabel())
            .'<span class="text-gray-300 dark:text-gray-600">·</span>'
            .self::externalLinkHtml(ReportabilityReportingGuide::appealUrl(), ReportabilityReportingGuide::appealLabel())
            .'</p>'
            .'</div>',
        );
    }

    private static function externalLinkHtml(string $url, string $label): string
    {
        return '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-600 underline hover:text-primary-500 dark:text-primary-400">'.e($label).'</a>';
    }

    private static function reviewerLabel(ReviewReportabilityAnalysis $record): string
    {
        $reviewer = trim((string) ($record->review?->reviewer_name ?? ''));

        return $reviewer !== '' ? $reviewer : __('Anonymous reviewer');
    }

    private static function ratingHtml(ReviewReportabilityAnalysis $record): HtmlString
    {
        $review = $record->review;

        if ($review === null) {
            return new HtmlString(e((string) $record->rating));
        }

        return ReviewResource::ratingCellHtml($review);
    }

    private static function receivedLabel(ReviewReportabilityAnalysis $record): string
    {
        $reviewedAt = data_get($record->review, 'reviewed_at');
        $formatted = self::timestampLabel($reviewedAt);

        return $formatted !== '' ? $formatted : __('Unknown date');
    }

    /**
     * Timestamps are date-cast at runtime but typed as strings by static
     * analysis, so both shapes are normalized here.
     */
    private static function timestampLabel(mixed $value): string
    {
        $format = (string) config('app.datetime_format');

        if ($value instanceof CarbonInterface) {
            return $value->format($format);
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value)->format($format);
        }

        return '';
    }

    private static function reportUrl(ReviewReportabilityAnalysis $record): ?string
    {
        $url = (string) ($record->report_url ?? '');

        return $url !== '' ? $url : null;
    }

    private static function hasSuggestedReply(ReviewReportabilityAnalysis $record): bool
    {
        $review = $record->review;

        return $review !== null && ReviewResource::hasSuggestedReply($review);
    }

    /**
     * Step 27B — the hand-off keeps the review one click away in the normal
     * Reviews workflow. The review id is passed so the reply slide-over opens
     * when the record is already on the current page; the search term narrows
     * the table to that exact review when it is not, so the manager never has to
     * hunt for it.
     */
    private static function reviewReplyHandoffUrl(ReviewReportabilityAnalysis $record): string
    {
        $review = $record->review;
        $params = [
            'tableAction' => 'readAndReply',
            'tableActionRecord' => $record->review_id,
        ];

        if ($review !== null && ReviewResource::hasReviewText($review)) {
            $params['tableSearch'] = Str::limit(trim((string) $review->review_text), 40, '');
        }

        return ReviewResource::getUrl('index', $params);
    }

    private static function applyReviewSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas('review', fn (Builder $review): Builder => $review
            ->where('review_text', 'like', '%'.$search.'%'));
    }

    private static function applyFoundSearch(Builder $query, string $search): Builder
    {
        return $query->where(function (Builder $query) use ($search): Builder {
            return $query->where('vnext_plain_reason', 'like', '%'.$search.'%')
                ->orWhere('recommended_google_reason', 'like', '%'.$search.'%')
                ->orWhere('vnext_policy_category', 'like', '%'.$search.'%');
        });
    }

    /**
     * Step 26B/27B integration: a review can need a reply and have a
     * reportability case. This link only appears when a Customer Issue exists.
     */
    public static function customerIssueUrl(Review $review): ?string
    {
        if (! config('services.greplio.customer_issues.enabled', true)) {
            return null;
        }

        $issue = $review->customerIssue;

        if ($issue === null) {
            return null;
        }

        return CustomerIssueResource::getUrl('index', [
            'tableAction' => 'reviewIssue',
            'tableActionRecord' => $issue->id,
        ]);
    }
}
