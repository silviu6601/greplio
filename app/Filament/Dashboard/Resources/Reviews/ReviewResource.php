<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\LocationDisplayTruthService;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewIntelligenceService;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Throwable;

class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'reviewer_name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReviewInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make()
                    ->tooltip(fn (Review $record): string => self::locationTooltip($record->location))
                    ->extraCellAttributes(['class' => 'min-w-[9rem] align-top']),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->state(fn (Review $record): string => self::ratingAccessibleLabel($record))
                    ->formatStateUsing(fn (string $state, Review $record): HtmlString => self::ratingCellHtml($record))
                    ->sortable()
                    /*
                     * Tablet widths (md–lg) keep the review, the suggested
                     * reply and the row action: the rating compresses away
                     * there and stays visible in the phone card stack and on
                     * desktop. Rating-only reviews still name their stars in
                     * the review cell. Utility classes are used because
                     * Filament's stacked-on-mobile rules otherwise win the
                     * display property from visibleFrom() above the sm
                     * breakpoint.
                     */
                    ->extraHeaderAttributes(['class' => 'md:hidden lg:table-cell'])
                    ->extraCellAttributes(['class' => 'md:hidden lg:table-cell whitespace-nowrap align-top']),
                TextColumn::make('review_text')
                    ->label(__('Review'))
                    ->tooltip(fn (Review $record): string => self::reviewCellTooltip($record))
                    ->state(fn (Review $record): string => self::reviewCellPlainText($record))
                    ->formatStateUsing(fn (string $state, Review $record): HtmlString => self::reviewCellHtml($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyReviewCellSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[12rem] lg:min-w-[20rem]']),
                TextColumn::make('suggested_reply')
                    ->label(__('AI Suggested Reply'))
                    ->tooltip(fn (Review $record): string => self::suggestedReplyCellTooltip($record))
                    ->state(fn (Review $record): string => self::suggestedReplyCellPlainText($record))
                    ->formatStateUsing(fn (string $state, Review $record): HtmlString => self::suggestedReplyCellHtml($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applySuggestedReplyCellSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[12rem] lg:min-w-[20rem]']),
                TextColumn::make('reviewed_at')
                    ->label(__('Received'))
                    ->tooltip(__('Date the customer review was received.'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->extraHeaderAttributes(['class' => 'md:hidden lg:table-cell'])
                    ->extraCellAttributes(['class' => 'md:hidden lg:table-cell whitespace-nowrap align-top']),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::sourceLabel($state))
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            /*
             * Phones get a card per review (label above value) instead of a
             * horizontally scrolling table, so the core workflow — review,
             * suggested reply, one action — is readable without side-scrolling.
             */
            ->stackedOnMobile()
            /*
             * Queue density: 10 / 25 / 50 rows per page, opening on 25 so a
             * manager can clear a shift's queue without paging constantly.
             */
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->filters([
                /*
                 * Advanced filters only. The reply workflow itself is expressed
                 * once, as persisted-state tabs on the list page, so this page
                 * never shows two controls that mean the same thing.
                 *
                 * Both filters operate on canonical tenant/location IDs and
                 * canonical review columns — never on labels or stale relation
                 * state (see ReviewsFlagshipUxStep25C1Test for the DB-backed
                 * verification of every filter, tab, search and pagination).
                 */
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('rating')
                    ->label(__('Rating'))
                    ->options([
                        5 => '5',
                        4 => '4',
                        3 => '3',
                        2 => '2',
                        1 => '1',
                    ]),
                Filter::make('low_rating_reportability_needed')
                    ->label(__('Low rating reportability needed'))
                    ->query(fn (Builder $query): Builder => $query
                        ->where('rating', '<=', 3)
                        ->whereDoesntHave('latestReportabilityAnalysis')),
            ])
            ->recordAction('readAndReply')
            ->recordActions([
                self::readAndReplyAction(),
                ActionGroup::make([
                    self::generateReplyAction(),
                    self::regenerateReplyAction(),
                    self::reviewIssueAction(),
                    self::openRiskAlertAction(),
                    self::openReportabilityAction(),
                    self::postReplyToGoogleAction(),
                    self::connectGoogleBusinessAction(),
                    self::editSuggestedReplyAction(),
                    self::copySuggestedReplyAction(),
                    self::openOriginalReviewAction(),
                    self::viewAction(),
                    DeleteAction::make()
                        ->tooltip(__('Delete this imported review record from Greplio.'))
                        ->visible(fn (Review $record): bool => static::canDelete($record)),
                ])
                    ->label(__('More actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment(Alignment::End->value)
            ->emptyStateHeading(__('No reviews synced yet'))
            ->emptyStateDescription(__('Reviews appear after you add a location and sync its review data. Start with Locations, connect the profile, then run Sync Reviews Now or wait for monitoring. Greplio will analyze reviews and prepare safe next steps after sync.'))
            ->emptyStateActions([
                Action::make('openLocations')
                    ->label(__('Open locations'))
                    ->icon('heroicon-o-map-pin')
                    ->url(fn (): string => LocationResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('analyzeSelectedReviews')
                        ->label(__('Analyze Selected Reviews'))
                        ->icon('heroicon-o-sparkles')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewIntelligenceService $reviewIntelligenceService): void {
                            $analyzed = 0;
                            $skipped = 0;

                            foreach ($records as $review) {
                                if ($review->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

                                try {
                                    $reviewIntelligenceService->analyze(self::analysisSourceForReview($review), ['force' => true]);
                                    $analyzed++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title(__('Analyzed: :analyzed. Skipped: :skipped.', [
                                    'analyzed' => $analyzed,
                                    'skipped' => $skipped,
                                ]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('generateReplyDrafts')
                        ->label(__('Generate Suggested Replies'))
                        ->tooltip(__('Create suggested replies for selected reviews. Suggested replies are not posted publicly and are prepared in the background.'))
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewReplyDraftService $reviewReplyDraftService): void {
                            $queued = 0;
                            $skipped = 0;

                            foreach ($records as $review) {
                                if ($review->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

                                try {
                                    $reviewReplyDraftService->queueDraftForReview($review, 'bulk_manual_generate', force: true)
                                        ? $queued++
                                        : $skipped++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title(__('Suggested replies queued: :queued. Skipped: :skipped.', [
                                    'queued' => $queued,
                                    'skipped' => $skipped,
                                ]))
                                ->body(__('They appear on the reviews as soon as the background generation finishes.'))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('reviewed_at', 'desc');
    }

    /**
     * ONE obvious primary action for reviews that still need a reply:
     * creates a safe AI draft, never publishes anything.
     */
    public static function generateReplyAction(): Action
    {
        return Action::make('generateReply')
            ->label(__('Generate reply'))
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->visible(fn (Review $record): bool => self::customerState($record) === 'needs_reply')
            ->tooltip(__('Create a safe AI draft for this review. Drafts are never published automatically.'))
            ->requiresConfirmation()
            ->modalHeading(__('Generate suggested reply?'))
            ->modalDescription(__('Greplio will create a draft reply for this review. You will review and edit it before publishing.'))
            ->action(function (Review $record, ReviewReplyDraftService $service): void {
                self::queueSuggestedReplyGeneration($record, $service);
            });
    }

    /**
     * Regenerate an existing suggested reply. Permission checks, the
     * published-draft guard and the human-edit preservation all stay in
     * ReviewReplyDraftService::queueRegeneration.
     */
    public static function regenerateReplyAction(string $name = 'regenerateReply'): Action
    {
        return Action::make($name)
            ->label(__('Regenerate reply'))
            ->icon('heroicon-o-arrow-path')
            ->tooltip(__('Prepare a fresh suggested reply for this review.'))
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && self::hasSuggestedReply($record)
                && self::customerState($record) !== 'published')
            ->requiresConfirmation()
            ->modalHeading(__('Regenerate suggested reply?'))
            ->modalDescription(__('Greplio prepares a new suggestion in the background. It replaces this draft once it is ready, and you always review it before posting.'))
            ->action(function (Review $record, ReviewReplyDraftService $service): void {
                $draft = self::latestReplyDraft($record);
                $user = auth()->user();
                $tenant = Filament::getTenant();

                if ($draft === null || $user === null || $tenant === null) {
                    Notification::make()
                        ->title(__('Could not regenerate reply.'))
                        ->body(__('Try again in a moment.'))
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $service->queueRegeneration($draft, $user, $tenant);
                } catch (Throwable) {
                    Notification::make()
                        ->title(__('Could not regenerate reply.'))
                        ->body(__('Try again in a moment.'))
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('Suggested reply is being regenerated.'))
                    ->body(__('It will appear on the review as soon as it is ready.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * ONE obvious primary action for blocked reviews: hand off to the
     * dedicated risk/reportability workflow instead of publishing.
     */
    public static function reviewIssueAction(string $name = 'reviewIssue'): Action
    {
        return Action::make($name)
            ->label(__('Review issue'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('warning')
            ->visible(fn (Review $record): bool => self::customerState($record) === 'blocked')
            ->tooltip(__('This review is blocked from publishing and needs human review.'))
            ->url(fn (Review $record): string => self::issueHandoffUrl($record));
    }

    public static function openRiskAlertAction(): Action
    {
        return Action::make('openRiskAlert')
            /*
             * Step 26B.1 — once Customer Issues owns the workflow, this action
             * never opens the legacy Risk Alerts page: it opens the review's
             * Customer Issue, and hides itself when the review has none. The
             * legacy hand-off only exists behind the rollback switch.
             */
            ->label(fn (Review $record): string => self::customerIssuesOwnTheWorkflow() || self::customerIssueUrl($record) !== null
                ? __('Review customer issue')
                : __('Review risk alert'))
            ->icon(fn (Review $record): string => self::customerIssuesOwnTheWorkflow() || self::customerIssueUrl($record) !== null
                ? 'heroicon-o-lifebuoy'
                : 'heroicon-o-shield-exclamation')
            ->color('warning')
            ->visible(fn (Review $record): bool => self::customerIssuesOwnTheWorkflow()
                ? self::customerIssueUrl($record) !== null
                : self::openRiskAlert($record) !== null)
            ->url(fn (Review $record): string => self::customerIssueUrl($record)
                ?? (self::customerIssuesOwnTheWorkflow()
                    ? self::reviewSlideOverUrl($record)
                    : ReviewRiskAlertResource::getUrl('view', ['record' => self::openRiskAlert($record)])));
    }

    public static function openReportabilityAction(): Action
    {
        return Action::make('openReportability')
            ->label(__('View reportability case'))
            ->icon('heroicon-o-flag')
            ->color('info')
            ->visible(fn (Review $record): bool => self::hasReportabilityCase($record))
            ->url(fn (Review $record): string => ReviewReportabilityAnalysisResource::getUrl('index', [
                'tableAction' => 'reviewCase',
                'tableActionRecord' => $record->latestReportabilityAnalysis?->id,
            ]));
    }

    /**
     * Step 27B — the Reviews hand-off into Reportable Reviews appears only when
     * the canonical engine actually produced a case (or the human already
     * tracked one).
     */
    public static function hasReportabilityCase(Review $record): bool
    {
        $analysis = $record->latestReportabilityAnalysis;

        if ($analysis === null) {
            return false;
        }

        $cases = app(ReportableReviewCaseService::class);

        if ($cases->enabled()) {
            return $analysis->decision_engine === 'vnext'
                && $analysis->vnext_state === ReportableReviewCaseService::STATE_READY
                && in_array((string) $analysis->vnext_verdict, ReportableReviewCaseService::VISIBLE_VERDICTS, true);
        }

        return in_array(
            $analysis->status,
            [
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ],
            true,
        );
    }

    private static function openRiskAlert(Review $record): ?ReviewRiskAlert
    {
        return $record->latestOpenRiskAlert;
    }

    private static function issueHandoffUrl(Review $record): string
    {
        /*
         * Step 26B — the customer-facing issue workflow is Customer Issues when
         * it is enabled and this review actually produced an issue; otherwise the
         * review's own slide-over (or the reportability queue) takes over. The
         * legacy alert detail page stays only behind the rollback switch.
         */
        $customerIssue = self::customerIssueUrl($record);

        if ($customerIssue !== null) {
            return $customerIssue;
        }

        if (self::customerIssuesOwnTheWorkflow()) {
            return self::reviewSlideOverUrl($record);
        }

        $alert = self::openRiskAlert($record);

        if ($alert !== null) {
            return ReviewRiskAlertResource::getUrl('view', ['record' => $alert]);
        }

        return ReviewReportabilityAnalysisResource::getUrl('index');
    }

    private static function customerIssuesOwnTheWorkflow(): bool
    {
        return (bool) config('services.greplio.customer_issues.enabled', true);
    }

    /**
     * The review's own right slide-over: the safe fallback whenever a hand-off
     * must not open the legacy Risk Alerts surface.
     */
    private static function reviewSlideOverUrl(Review $record): string
    {
        return static::getUrl('index', [
            'tableAction' => 'readAndReply',
            'tableActionRecord' => $record->id,
        ]);
    }

    /**
     * Deep link into the Customer Issues slide-over for this review, when
     * Customer Issues owns the workflow and the review produced an issue.
     */
    private static function customerIssueUrl(Review $record): ?string
    {
        if (! config('services.greplio.customer_issues.enabled', true)) {
            return null;
        }

        $issue = CustomerIssue::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('review_id', $record->id)
            ->first();

        if ($issue === null) {
            return null;
        }

        return CustomerIssueResource::getUrl('index', [
            'tableAction' => 'reviewIssue',
            'tableActionRecord' => $issue->id,
        ]);
    }

    public static function readAndReplyAction(): Action
    {
        return Action::make('readAndReply')
            ->label(fn (Review $record): string => match (self::customerState($record)) {
                'ready' => __('Review reply'),
                'published' => __('View reply'),
                'blocked' => __('Review issue'),
                default => __('Read review'),
            })
            ->icon('heroicon-o-chat-bubble-left-right')
            ->tooltip(__('Read the customer review and the suggested reply, edit it if needed, and post it when you are ready.'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (Review $record): string => __('Review from :reviewer · :location', [
                'reviewer' => self::reviewerLabel($record),
                'location' => self::locationLabel($record->location),
            ]))
            ->modalDescription(__('Greplio never posts for you: read the review, edit the suggested reply if needed, then post it to Google yourself.'))
            ->modalSubmitAction(fn (Action $action, Review $record): Action => $action
                ->label(__('Save reply'))
                ->icon('heroicon-o-check')
                ->visible(self::hasSuggestedReply($record)))
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (Action $action): array => [
                self::slideOverPostIntent($action),
                self::slideOverSensitivePostAction(),
                self::slideOverGenerateIntent($action),
                self::connectGoogleBusinessAction('connectGoogleBusinessFromDetails'),
                self::reviewIssueAction('reviewIssueFromDetails'),
                ActionGroup::make([
                    self::regenerateReplyAction('regenerateReplyFromDetails'),
                    self::copySuggestedReplyAction('copySuggestedReplyFromDetails'),
                    self::copyOriginalLanguageReplyAction('copyOriginalLanguageReplyFromDetails'),
                    self::openOriginalReviewAction('openOriginalReviewFromDetails'),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->schema([
                Section::make(__('Customer review'))
                    ->schema([
                        Placeholder::make('review_reviewer')
                            ->label(__('Reviewer'))
                            ->content(fn (Review $record): string => self::reviewerLabel($record)),
                        Placeholder::make('review_rating')
                            ->label(__('Rating'))
                            ->content(fn (Review $record): string => self::ratingAccessibleLabel($record)),
                        Placeholder::make('review_location')
                            ->label(__('Location'))
                            ->content(fn (Review $record): string => self::locationLabel($record->location)),
                        Placeholder::make('review_received')
                            ->label(__('Received'))
                            ->content(fn (Review $record): string => $record->reviewed_at?->format(config('app.datetime_format')) ?? '-'),
                        Placeholder::make('review_original_link')
                            ->label(__('Original Review'))
                            ->content(fn (Review $record): HtmlString => self::originalReviewLinkHtml($record)),
                        Placeholder::make('review_text_full')
                            ->label(__('Full review text'))
                            ->content(fn (Review $record): HtmlString => self::detailTextBlock(self::reviewCellPlainText($record), ! self::hasReviewText($record)))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make(__('Greplio suggested reply'))
                    ->schema([
                        Textarea::make('draft_text')
                            ->label(__('Suggested reply'))
                            ->helperText(fn (Review $record): string => self::suggestedReplySaveState($record))
                            ->rows(10)
                            ->maxLength(2000)
                            ->disabled(fn (Review $record): bool => ! self::hasSuggestedReply($record))
                            ->placeholder('-')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Review $record, ?string $state): void {
                                self::persistSuggestedReplyEdit($record, $state);
                            })
                            ->columnSpanFull(),
                        Placeholder::make('suggested_reply_state')
                            ->label(__('Reply Status'))
                            ->content(fn (Review $record): string => self::replyStatusLabel($record)),
                    ])
                    ->columns(2),
                Section::make(__('Why this reply'))
                    ->description(__('How the suggestion relates to what this customer actually wrote.'))
                    ->visible(fn (Review $record): bool => self::hasReplyRationale($record))
                    ->schema([
                        Placeholder::make('reply_responds_to')
                            ->label(__('Responds to'))
                            ->content(fn (Review $record): HtmlString => self::replyAspectsHtml($record)),
                        Placeholder::make('reply_approach')
                            ->label(__('Approach'))
                            ->content(fn (Review $record): string => self::replyApproachLabel($record)),
                    ])
                    ->columns(2),
                Section::make(__('Original Language Reply'))
                    ->schema([
                        Textarea::make('original_language_reply_text')
                            ->label(fn (Review $record): string => __('Suggested Reply — :language', ['language' => self::originalLanguageName($record)]))
                            ->afterStateHydrated(fn (Textarea $component, Review $record) => $component->state(self::originalLanguageReplyText($record)))
                            ->helperText(__('Reply in the original review language. English reply is the default.'))
                            ->rows(8)
                            ->maxLength(2000)
                            ->disabled()
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (Review $record): bool => self::hasOriginalLanguageReply($record)),
                Section::make(__('Status'))
                    ->schema([
                        Placeholder::make('status_answered')
                            ->label(__('Answered'))
                            ->content(fn (Review $record): string => self::answeredLabel($record)),
                        Placeholder::make('status_owner_reply')
                            ->label(__('Owner reply'))
                            ->content(fn (Review $record): HtmlString => self::detailTextBlock(self::ownerReplyText($record), self::ownerReplyText($record) === '-'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ])
            ->fillForm(fn (Review $record): array => [
                'draft_text' => self::hasSuggestedReply($record) ? self::suggestedReplyText($record) : '',
            ])
            ->action(function (Review $record, ReviewReplyDraftService $service, array $arguments, array $data): void {
                $draft = self::persistSuggestedReplyEdit($record, $data['draft_text'] ?? null) ?? self::latestReplyDraft($record);

                if (($arguments['generate_reply'] ?? false) === true) {
                    self::queueSuggestedReplyGeneration($record, $service);

                    return;
                }

                if (($arguments['post_to_google'] ?? false) === true) {
                    self::postSuggestedReplyToGoogle($record);

                    return;
                }

                if ($draft === null) {
                    Notification::make()
                        ->title(__('No suggested reply yet.'))
                        ->body(__('Use Generate reply to prepare one for this review.'))
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('Suggested reply saved. Review it before posting manually.'))
                    ->success()
                    ->send();
            });
    }

    public static function viewAction(): Action
    {
        return Action::make('view')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->tooltip(__('Open the full review record page.'))
            ->url(fn (Review $record): string => static::getUrl('view', ['record' => $record]));
    }

    /**
     * Primary intent inside the slide-over: post the (just saved) reply.
     */
    private static function slideOverPostIntent(Action $action): Action
    {
        return $action
            ->makeModalSubmitAction('postReplyToGoogleFromDetails', arguments: ['post_to_google' => true])
            ->label(__('Post to Google'))
            ->icon('heroicon-o-paper-airplane')
            ->color('primary')
            ->visible(fn (Review $record): bool => self::canPostReplyDirectly($record));
    }

    /**
     * Sensitive or low-rating reviews keep the explicit confirmation step
     * (same action, same publisher, same guard messages) instead of a single
     * click, so a human always confirms before an external write.
     */
    private static function slideOverSensitivePostAction(): Action
    {
        return self::postReplyToGoogleAction('postSensitiveReplyToGoogleFromDetails')
            ->overlayParentActions()
            ->visible(fn (Review $record): bool => self::requiresSensitivePostConfirmation($record)
                && self::canPostReplyDirectly($record, ignoreSensitiveCheck: true));
    }

    /**
     * Primary intent inside the slide-over when no reply exists yet.
     */
    private static function slideOverGenerateIntent(Action $action): Action
    {
        return $action
            ->makeModalSubmitAction('generateReplyFromDetails', arguments: ['generate_reply' => true])
            ->label(__('Generate reply'))
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && ! self::hasSuggestedReply($record)
                && self::customerState($record) !== 'published');
    }

    /**
     * A reply can be posted in one step only when it exists, is not already
     * published, is not blocked, and Google Business is connected for the
     * review's location. Sensitive reviews are excluded here because they use
     * the confirmation flow instead.
     */
    private static function canPostReplyDirectly(Review $record, bool $ignoreSensitiveCheck = false): bool
    {
        if (! self::canManageReviews()) {
            return false;
        }

        if (! app(BundleGoogleBusinessConnectionService::class)->forLocation($record->location)['connected']) {
            return false;
        }

        if (self::bundlePublishBlockReason($record) !== null) {
            return false;
        }

        return $ignoreSensitiveCheck || ! self::requiresSensitivePostConfirmation($record);
    }

    /**
     * Persist a human edit through the existing draft service. Returns the
     * saved draft, or null when there is nothing to save.
     */
    private static function persistSuggestedReplyEdit(Review $record, mixed $text): ?ReviewReplyDraft
    {
        $draft = self::latestReplyDraft($record);
        $user = auth()->user();
        $tenant = Filament::getTenant();

        if ($draft === null || $user === null || $tenant === null) {
            return null;
        }

        $text = trim((string) $text);

        if ($text === '' || $text === (string) $draft->draft_text) {
            return $draft;
        }

        app(ReviewReplyDraftService::class)->updateDraftText($draft, $user, $tenant, $text);

        return $draft->fresh() ?? $draft;
    }

    /**
     * Queue draft generation through the existing service (never a provider
     * call from the request that renders the page).
     */
    public static function queueSuggestedReplyGeneration(Review $record, ReviewReplyDraftService $service): bool
    {
        try {
            $queued = $service->queueDraftForReview($record, 'manual_generate', force: true);
        } catch (Throwable) {
            Notification::make()
                ->title(__('Could not generate reply.'))
                ->body(__('Try again in a moment.'))
                ->danger()
                ->send();

            return false;
        }

        if (! $queued) {
            Notification::make()
                ->title(__('Could not generate reply.'))
                ->body(__('Try again in a moment.'))
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title(__('Suggested reply is being prepared.'))
            ->body(__('Greplio prepares it in the background. It will appear on the review as soon as it is ready, and you always review it before posting.'))
            ->success()
            ->send();

        return true;
    }

    /**
     * Publish one owner reply through the canonical Bundle.social publisher.
     * All eligibility rules live in bundlePublishBlockReason() and the
     * publisher itself; the UI only reports the outcome.
     */
    private static function postSuggestedReplyToGoogle(Review $record, ?BundleReviewReplyPublisher $publisher = null): void
    {
        $user = auth()->user();
        $tenant = Filament::getTenant();

        if ($user === null || $tenant === null) {
            Notification::make()
                ->title(__('You must be signed in to post replies.'))
                ->warning()
                ->send();

            return;
        }

        if ($blockReason = self::bundlePublishBlockReason($record)) {
            Notification::make()
                ->title(__('Reply not posted'))
                ->body($blockReason)
                ->warning()
                ->send();

            return;
        }

        try {
            ($publisher ?? app(BundleReviewReplyPublisher::class))->publish($record, $user, $tenant);
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('Could not post reply.'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Reply posted to Google.'))
            ->success()
            ->send();
    }

    public static function postReplyToGoogleAction(string $name = 'postReplyToGoogle'): Action
    {
        return Action::make($name)
            ->label(__('Post reply to Google'))
            ->icon('heroicon-o-paper-airplane')
            ->color('primary')
            ->tooltip(fn (Review $record): string => self::bundlePublishBlockReason($record) ?? __('Post the suggested reply as the Google owner reply through Bundle.social.'))
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && app(BundleGoogleBusinessConnectionService::class)->forLocation($record->location)['connected'])
            ->disabled(fn (Review $record): bool => self::bundlePublishBlockReason($record) !== null)
            ->modalHeading(__('Post reply to Google?'))
            ->modalDescription(__('This will publish the suggested reply as the owner reply on the connected Google Business Profile through Bundle.social.'))
            ->modalSubmitActionLabel(__('Post reply to Google'))
            ->modalCancelActionLabel(__('Cancel'))
            ->modalWidth('2xl')
            ->schema([
                Placeholder::make('post_location')
                    ->label(__('Location'))
                    ->content(fn (Review $record): string => self::locationLabel($record->location)),
                Placeholder::make('post_rating')
                    ->label(__('Rating'))
                    ->content(fn (Review $record): string => self::ratingLabel($record)),
                Placeholder::make('post_connection')
                    ->label(__('Google Business'))
                    ->content(fn (Review $record): string => app(BundleGoogleBusinessConnectionService::class)->forLocation($record->location)['connected']
                        ? __('Connected through Bundle.social')
                        : __('Not connected')),
                Placeholder::make('post_review_excerpt')
                    ->label(__('Review'))
                    ->content(fn (Review $record): string => self::reviewText($record))
                    ->columnSpanFull(),
                Placeholder::make('post_suggested_reply')
                    ->label(__('Suggested reply'))
                    ->content(fn (Review $record): string => self::suggestedReplyText($record))
                    ->columnSpanFull(),
                Placeholder::make('post_sensitive_warning')
                    ->label(__('Sensitive review'))
                    ->content(__('This review may be sensitive. Confirm you want to post this reply manually.'))
                    ->visible(fn (Review $record): bool => self::requiresSensitivePostConfirmation($record))
                    ->columnSpanFull(),
            ])
            ->action(function (Review $record, BundleReviewReplyPublisher $publisher): void {
                self::postSuggestedReplyToGoogle($record, $publisher);
            });
    }

    public static function connectGoogleBusinessAction(string $name = 'connectGoogleBusiness'): Action
    {
        return Action::make($name)
            ->label(__('Connect Google Business to post replies'))
            ->icon('heroicon-o-link')
            ->tooltip(__('Google Business must be connected before replies can be posted.'))
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && ! app(BundleGoogleBusinessConnectionService::class)->forLocation($record->location)['connected'])
            ->url(fn (Review $record): string => LocationResource::getUrl(
                'connect-google',
                ['record' => $record->location],
                true,
                'dashboard',
                tenant: Filament::getTenant(),
            ));
    }

    public static function editSuggestedReplyAction(string $name = 'editSuggestedReply'): Action
    {
        return Action::make($name)
            ->label(__('Edit suggested reply'))
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('Review, edit, and save the suggested reply before posting it manually.'))
            ->modalHeading(__('Edit Suggested Reply'))
            ->modalSubmitActionLabel(__('Save'))
            ->visible(fn (Review $record): bool => self::hasSuggestedReply($record))
            ->schema([
                Placeholder::make('review')
                    ->label(__('Review'))
                    ->content(fn (Review $record): string => self::reviewText($record))
                    ->columnSpanFull(),
                Textarea::make('draft_text')
                    ->label(__('Suggested Reply'))
                    ->helperText(__('Edit the suggested reply, then copy and post it manually. Greplio never auto-posts.'))
                    ->required()
                    ->maxLength(2000)
                    ->rows(10)
                    ->columnSpanFull(),
            ])
            ->fillForm(fn (Review $record): array => [
                'draft_text' => self::suggestedReplyText($record),
            ])
            ->extraModalFooterActions([
                Action::make('copySuggestedReplyFromEdit')
                    ->label(__('Copy suggested reply'))
                    ->icon('heroicon-o-clipboard-document')
                    ->extraAttributes(fn (Review $record): array => [
                        'x-on:click' => self::copySuggestedReplyBrowserHandler($record),
                    ])
                    ->action(function (): void {
                        Notification::make()
                            ->title(__('Suggested reply copied. Review it before posting manually.'))
                            ->success()
                            ->send();
                    }),
            ])
            ->action(function (Review $record, ReviewReplyDraftService $service, array $data): void {
                $draft = self::latestReplyDraft($record);

                if ($draft === null) {
                    Notification::make()
                        ->title(__('No suggested reply is available to edit.'))
                        ->warning()
                        ->send();

                    return;
                }

                $service->updateDraftText($draft, auth()->user(), Filament::getTenant(), (string) $data['draft_text']);

                Notification::make()
                    ->title(__('Suggested reply saved. Review it before posting manually.'))
                    ->success()
                    ->send();
            });
    }

    public static function copySuggestedReplyAction(string $name = 'copySuggestedReply'): Action
    {
        return Action::make($name)
            ->label(__('Copy suggested reply'))
            ->icon('heroicon-o-clipboard-document')
            ->tooltip(__('Copy the suggested reply so it can be reviewed and posted manually.'))
            ->visible(fn (Review $record): bool => self::hasSuggestedReply($record))
            ->extraAttributes(fn (Review $record): array => [
                'x-on:click' => self::copySuggestedReplyBrowserHandler($record),
            ])
            ->action(function (): void {
                Notification::make()
                    ->title(__('Suggested reply copied. Review it before posting manually.'))
                    ->success()
                    ->send();
            });
    }

    public static function copyOriginalLanguageReplyAction(string $name = 'copyOriginalLanguageReply'): Action
    {
        return Action::make($name)
            ->label(fn (Review $record): string => __('Copy :language reply', ['language' => self::originalLanguageName($record)]))
            ->icon('heroicon-o-clipboard-document')
            ->tooltip(__('Copy the original-language suggested reply.'))
            ->visible(fn (Review $record): bool => self::hasOriginalLanguageReply($record))
            ->extraAttributes(fn (Review $record): array => [
                'x-on:click' => self::copyOriginalLanguageReplyBrowserHandler($record),
            ])
            ->action(function (): void {
                Notification::make()
                    ->title(__('Original-language reply copied.'))
                    ->success()
                    ->send();
            });
    }

    public static function openOriginalReviewAction(string $name = 'openOriginalReview'): Action
    {
        return Action::make($name)
            ->label(__('Open Original Review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->tooltip(__('Open the original Google review in a new tab.'))
            ->url(fn (Review $record): ?string => app(ReviewOriginalUrlService::class)->safeUrlForReview($record))
            ->openUrlInNewTab()
            ->extraAttributes(['rel' => 'noopener noreferrer'])
            ->visible(fn (Review $record): bool => app(ReviewOriginalUrlService::class)->hasSafeUrl($record));
    }

    public static function reviewText(Review $review): string
    {
        return self::hasReviewText($review) ? (string) $review->review_text : __('Rating only');
    }

    public static function hasReviewText(Review $review): bool
    {
        return filled($review->review_text);
    }

    public static function suggestedReplyText(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        if ($draft === null || blank($draft->draft_text)) {
            return '-';
        }

        return (string) $draft->draft_text;
    }

    public static function hasSuggestedReply(Review $review): bool
    {
        return self::suggestedReplyText($review) !== '-';
    }

    public static function hasOriginalLanguageReply(Review $review): bool
    {
        $draft = self::latestReplyDraft($review);

        return $draft !== null && filled($draft->original_language_reply_text);
    }

    public static function originalLanguageReplyText(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        if ($draft === null || blank($draft->original_language_reply_text)) {
            return '-';
        }

        return (string) $draft->original_language_reply_text;
    }

    public static function originalLanguageName(Review $review): string
    {
        $draft = self::latestReplyDraft($review);
        $code = $draft?->review_language_code;

        if ($code === null || $code === 'en') {
            return __('Original language');
        }

        $names = [
            'ro' => 'Română',
            'es' => 'Español',
            'fr' => 'Français',
            'de' => 'Deutsch',
            'it' => 'Italiano',
            'pt' => 'Português',
            'nl' => 'Nederlands',
            'pl' => 'Polski',
            'tr' => 'Türkçe',
            'el' => 'Ελληνικά',
            'ja' => '日本語',
            'ko' => '한국어',
            'zh' => '中文',
            'ar' => 'العربية',
        ];

        return $names[$code] ?? strtoupper($code);
    }

    public static function suggestedReplySourceLabel(Review $review): ?string
    {
        $draft = self::latestReplyDraft($review);

        return $draft === null || blank($draft->draft_text)
            ? null
            : $draft->generation_source_label;
    }

    /**
     * Customer-facing rating: ★★★★☆ 4.0 with an accessible label.
     */
    public static function ratingAccessibleLabel(Review $review): string
    {
        return __(':rating out of :max stars', [
            'rating' => number_format((float) $review->rating, 1),
            'max' => (int) ($review->rating_max ?: 5),
        ]);
    }

    public static function ratingCellHtml(Review $review): HtmlString
    {
        $max = max(1, (int) ($review->rating_max ?: 5));
        $rating = max(0, min((int) $review->rating, $max));
        $label = self::ratingAccessibleLabel($review);

        $html = '<span class="inline-flex items-center gap-1 whitespace-nowrap align-middle" role="img" aria-label="'.e($label).'" title="'.e($label).'">';
        $html .= '<span aria-hidden="true" class="text-base leading-none tracking-tight text-amber-500">'.e(str_repeat('★', $rating)).'</span>';
        $html .= '<span aria-hidden="true" class="text-base leading-none tracking-tight text-gray-300 dark:text-gray-600">'.e(str_repeat('☆', $max - $rating)).'</span>';
        $html .= '<span class="text-sm font-semibold text-gray-950 dark:text-white">'.e(number_format((float) $review->rating, 1)).'</span>';
        $html .= '</span>';

        return new HtmlString($html);
    }

    /**
     * The customer review: who wrote it, then what they wrote (or a natural
     * sentence for rating-only reviews).
     */
    public static function reviewCellPlainText(Review $review): string
    {
        if (self::hasReviewText($review)) {
            return Str::squish((string) $review->review_text);
        }

        return self::ratingOnlyReviewText($review);
    }

    public static function reviewCellTooltip(Review $review): string
    {
        return self::reviewerLabel($review).' · '.self::reviewCellPlainText($review);
    }

    public static function reviewCellHtml(Review $review): HtmlString
    {
        $html = '<div class="min-w-0">';
        $html .= '<div class="line-clamp-1 min-w-0 whitespace-normal break-words text-sm font-semibold text-gray-950 dark:text-white">'.e(self::reviewerLabel($review)).'</div>';
        $html .= '<div class="line-clamp-2 min-w-0 whitespace-normal break-words text-sm leading-5 text-gray-600 dark:text-gray-300">'.e(self::reviewCellPlainText($review)).'</div>';
        $html .= '</div>';

        return new HtmlString($html);
    }

    /**
     * Natural copy for a review that carries a rating but no written text.
     */
    public static function ratingOnlyReviewText(Review $review): string
    {
        return __(':rating-star rating · No written comment', [
            'rating' => (int) $review->rating,
        ]);
    }

    /**
     * State of the suggested reply for this review, derived from persisted
     * rows only — never from a provider call at render time:
     * ready | preparing | failed | none.
     */
    public static function suggestedReplyState(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        if ($draft === null) {
            return 'none';
        }

        if (filled($draft->draft_text)) {
            return 'ready';
        }

        $metadata = is_array($draft->metadata) ? $draft->metadata : [];

        $failed = ($metadata['ai_failed'] ?? false) === true
            || filled($metadata['failure_reason'] ?? null)
            || ($metadata['provider_succeeded'] ?? true) === false
            || in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true);

        return $failed ? 'failed' : 'preparing';
    }

    public static function suggestedReplyStateLabel(Review $review): string
    {
        return match (self::suggestedReplyState($review)) {
            'ready' => '',
            'preparing' => __('Preparing reply…'),
            'failed' => __('Reply failed · Try again'),
            default => self::customerState($review) === 'published'
                ? __('Already replied on Google')
                : __('No reply yet'),
        };
    }

    public static function suggestedReplyCellPlainText(Review $review): string
    {
        return self::suggestedReplyState($review) === 'ready'
            ? Str::squish(self::suggestedReplyText($review))
            : self::suggestedReplyStateLabel($review);
    }

    public static function suggestedReplyCellTooltip(Review $review): string
    {
        if (self::suggestedReplyState($review) === 'ready') {
            return Str::limit(Str::squish(self::suggestedReplyText($review)), 300);
        }

        return match (self::suggestedReplyState($review)) {
            'preparing' => __('Greplio is preparing a suggested reply for this review.'),
            'failed' => __('The suggested reply could not be prepared. Open the review and try again.'),
            default => __('No suggested reply has been prepared for this review yet.'),
        };
    }

    public static function suggestedReplyCellHtml(Review $review): HtmlString
    {
        $state = self::suggestedReplyState($review);

        if ($state === 'ready') {
            return new HtmlString('<div class="line-clamp-3 min-w-0 whitespace-normal break-words text-sm leading-5 text-gray-950 dark:text-gray-100">'.e(self::previewText(self::suggestedReplyText($review), 240)).'</div>');
        }

        $classes = $state === 'failed'
            ? 'text-sm leading-5 text-amber-700 dark:text-amber-400'
            : 'text-sm leading-5 text-gray-500 dark:text-gray-400';

        return new HtmlString('<div class="'.$classes.'">'.e(self::suggestedReplyStateLabel($review)).'</div>');
    }

    /**
     * Customer-visible search: reviewer name, review text, suggested reply
     * and location name. Internal/provider metadata is never searched.
     */
    public static function applyReviewCellSearch(Builder $query, string $search): Builder
    {
        $like = '%'.$search.'%';

        return $query->where(function (Builder $query) use ($like): void {
            $query
                ->where('review_text', 'like', $like)
                ->orWhere('original_review_text', 'like', $like)
                ->orWhere('reviewer_name', 'like', $like)
                ->orWhereHas('location', fn (Builder $query): Builder => $query->where('name', 'like', $like));
        });
    }

    public static function applySuggestedReplyCellSearch(Builder $query, string $search): Builder
    {
        $like = '%'.$search.'%';

        return $query->whereHas('replyDrafts', fn (Builder $query): Builder => $query
            ->where('draft_text', 'like', $like)
            ->orWhere('original_language_reply_text', 'like', $like));
    }

    /**
     * Save state shown next to the editable suggested reply.
     */
    public static function suggestedReplySaveState(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        if ($draft === null || blank($draft->draft_text)) {
            return __('Suggested replies are drafts only. Greplio never posts for you.');
        }

        return __('Suggested replies are drafts only — edit freely, then post to Google yourself. Last saved :saved.', [
            'saved' => $draft->updated_at?->format(config('app.datetime_format')) ?? '-',
        ]);
    }

    /**
     * "Why this reply" uses persisted intelligence metadata only.
     */
    public static function hasReplyRationale(Review $review): bool
    {
        return self::replyAspects($review) !== [] || self::hasReplyStrategy($review);
    }

    /**
     * @return array<int, string>
     */
    public static function replyAspects(Review $review): array
    {
        $metadata = self::draftMetadata($review);
        $aspects = $metadata['review_aspects_used_labels'] ?? $metadata['review_aspects_available_labels'] ?? [];

        if (! is_array($aspects)) {
            return [];
        }

        return collect($aspects)
            ->filter(fn (mixed $aspect): bool => is_string($aspect) && filled($aspect))
            ->map(fn (string $aspect): string => __($aspect))
            ->unique()
            ->take(4)
            ->values()
            ->all();
    }

    public static function replyAspectsHtml(Review $review): HtmlString
    {
        $aspects = self::replyAspects($review);

        if ($aspects === []) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">'.e(__('The review as a whole')).'</span>');
        }

        $items = collect($aspects)
            ->map(fn (string $aspect): string => '<li>'.e($aspect).'</li>')
            ->implode('');

        return new HtmlString('<ul class="list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-200">'.$items.'</ul>');
    }

    /**
     * Natural-language "Approach" for persisted reply strategies. Internal
     * enum names, quality dimensions and provider details are never shown.
     */
    public static function replyApproachLabel(Review $review): string
    {
        $strategy = self::latestReplyDraft($review)?->reply_strategy;

        return match ($strategy) {
            'thank_positive' => __('Thank the customer and reinforce what they valued'),
            'acknowledge_owner_replied' => __('Acknowledge the conversation and keep it brief'),
            'deescalate_risk' => __('Acknowledge the issue calmly and move the conversation to a private channel'),
            'address_complaint' => __('Acknowledge the issue and offer a resolution path'),
            'invite_follow_up' => __('Invite the customer back'),
            'strengthen_loyalty' => __('Reinforce the relationship and invite them back'),
            'retain' => __('Reassure the customer and invite them back'),
            'win_back' => __('Apologise and offer a second chance'),
            'rebuild_trust' => __('Acknowledge the experience and commit to the fix'),
            'resolve_privately' => __('Acknowledge the issue and move the conversation to a private channel'),
            'direct_contact' => __('Invite a direct conversation'),
            null, '' => __('Respond in your brand voice'),
            default => __('Respond in your brand voice'),
        };
    }

    private static function hasReplyStrategy(Review $review): bool
    {
        return filled(self::latestReplyDraft($review)?->reply_strategy)
            || filled(self::latestReplyDraft($review)?->draft_text);
    }

    /**
     * @return array<string, mixed>
     */
    private static function draftMetadata(Review $review): array
    {
        $metadata = self::latestReplyDraft($review)?->metadata;

        return is_array($metadata) ? $metadata : [];
    }

    public static function replyStatusLabel(Review $review): string
    {
        return match (self::customerState($review)) {
            // Step 25C.1.1 — "Answered" is the customer truth: an owner reply
            // exists on Google. Greplio may not be the one that posted it.
            'published' => __('Answered'),
            'blocked' => __('Blocked'),
            'ready' => __('Ready to publish'),
            'not_needed' => __('Not needed'),
            default => __('Needs reply'),
        };
    }

    public static function replyStatusColor(Review $review): string
    {
        return match (self::customerState($review)) {
            'ready' => 'primary',
            'published', 'not_needed' => 'gray',
            'blocked' => 'danger',
            default => 'warning',
        };
    }

    /**
     * Simple customer state for a review, derived from provider/owner reply
     * fields and the latest reply draft. Internal statuses are never shown.
     */
    public static function customerState(Review $review): string
    {
        if ($review->is_answered
            || $review->has_owner_answer
            || filled($review->owner_answer)
            || filled($review->owner_reply_text)) {
            return 'published';
        }

        $draft = self::latestReplyDraft($review);

        if ($draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            return 'published';
        }

        if ($draft?->publish_status === ReviewReplyPublishStatus::PUBLISH_BLOCKED
            || in_array($draft?->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            return 'blocked';
        }

        if ($draft === null && self::hasOpenRiskOrReportableFlag($review)) {
            return 'blocked';
        }

        if ($draft !== null) {
            return 'ready';
        }

        if ($review->latestAnalysisResult !== null && ! $review->latestAnalysisResult->reply_needed) {
            return 'not_needed';
        }

        return 'needs_reply';
    }

    private static function hasOpenRiskOrReportableFlag(Review $review): bool
    {
        if ($review->latestOpenRiskAlert !== null) {
            return true;
        }

        return in_array(
            $review->latestReportabilityAnalysis?->status,
            [
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ],
            true,
        );
    }

    public static function primaryActionLabel(Review $review): ?string
    {
        return match (self::customerState($review)) {
            'needs_reply' => __('Generate reply'),
            'ready' => __('Review reply'),
            'blocked' => __('Review issue'),
            'published' => __('View reply'),
            default => __('View'),
        };
    }

    public static function readySuggestedRepliesCount(): int
    {
        return self::tabCount('reply_ready');
    }

    /**
     * Canonical base query for the customer status tabs and their counts:
     * tenant scoped, limited to the locations the signed-in user may access.
     */
    public static function statusTabQuery(): Builder
    {
        return Review::query()->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    /**
     * Apply one customer status tab to a query.
     *
     * Documented semantics (exactly one tab owns each row):
     * - `reply_ready`: not published on Google AND the review has a usable
     *   suggested reply (a draft with text that is neither rejected/archived
     *   nor publish-blocked/failed).
     * - `published`: an owner reply exists on the review (is_answered,
     *   has_owner_answer, owner_answer, owner_reply_text) or a draft was
     *   published through Greplio.
     * - `needs_attention`: anything that is neither published nor reply ready:
     *   reviews with no reply yet, replies still being prepared, failed or
     *   blocked replies, and reviews flagged for human review.
     * - `all`: every review in scope.
     */
    public static function scopeStatusTab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'reply_ready' => self::scopeReplyReady($query),
            // "answered" is the customer-facing tab name; the scope key stays
            // "published" because that is the persisted fact it queries.
            'published', 'answered' => self::scopePublished($query),
            'needs_attention' => self::scopeNeedsAttention($query),
            default => $query,
        };
    }

    public static function tabCount(string $tab): int
    {
        return self::scopeStatusTab(self::statusTabQuery(), $tab)->count();
    }

    /**
     * @return array<string, int>
     */
    public static function tabCounts(): array
    {
        return [
            'needs_attention' => self::tabCount('needs_attention'),
            'reply_ready' => self::tabCount('reply_ready'),
            'published' => self::tabCount('published'),
            'all' => self::tabCount('all'),
        ];
    }

    private static function scopeOwnerReplyExists(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query
                ->where('is_answered', true)
                ->orWhere('has_owner_answer', true)
                ->orWhereNotNull('owner_answer')
                ->orWhereNotNull('owner_reply_text')
                ->orWhereHas('replyDrafts', fn (Builder $query): Builder => $query->where('publish_status', ReviewReplyPublishStatus::PUBLISHED));
        });
    }

    /**
     * No owner reply has been published yet for this review.
     */
    private static function scopeNoOwnerReply(Builder $query): Builder
    {
        return $query
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text')
            ->whereDoesntHave('replyDrafts', fn (Builder $query): Builder => $query->where('publish_status', ReviewReplyPublishStatus::PUBLISHED));
    }

    /**
     * A draft the customer can actually read, edit and post right now.
     */
    private static function usableSuggestedReplyConstraint(Builder $query): Builder
    {
        return $query
            ->whereNotIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED])
            ->whereNotNull('draft_text')
            ->where('draft_text', '!=', '')
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('publish_status')
                    ->orWhereNotIn('publish_status', [
                        ReviewReplyPublishStatus::PUBLISHED,
                        ReviewReplyPublishStatus::PUBLISH_BLOCKED,
                        ReviewReplyPublishStatus::FAILED,
                    ]);
            });
    }

    private static function scopePublished(Builder $query): Builder
    {
        return self::scopeOwnerReplyExists($query);
    }

    private static function scopeReplyReady(Builder $query): Builder
    {
        return self::scopeNoOwnerReply($query)
            ->whereHas('replyDrafts', fn (Builder $query): Builder => self::usableSuggestedReplyConstraint($query));
    }

    private static function scopeNeedsAttention(Builder $query): Builder
    {
        return self::scopeNoOwnerReply($query)
            ->whereDoesntHave('replyDrafts', fn (Builder $query): Builder => self::usableSuggestedReplyConstraint($query));
    }

    public static function latestReplyDraft(Review $review): ?ReviewReplyDraft
    {
        if ($review->relationLoaded('replyDrafts')) {
            return $review->replyDrafts->sortByDesc('id')->first();
        }

        return $review->replyDrafts()->latest('id')->first();
    }

    public static function sourceLabel(?string $provider): string
    {
        return match ($provider) {
            'dataforseo', 'google-business-profile' => __('Google'),
            'fake' => __('Demo'),
            null, '' => __('Unknown'),
            default => __(str($provider)->replace(['-', '_'], ' ')->headline()->toString()),
        };
    }

    public static function analysisRiskLabel(?string $riskLevel): string
    {
        return match ($riskLevel) {
            'low' => __('Low'),
            'medium' => __('Medium'),
            'critical', 'high' => __('Critical'),
            default => __('None'),
        };
    }

    public static function analysisRiskColor(?string $riskLevel): string
    {
        return match ($riskLevel) {
            'low' => 'success',
            'medium' => 'warning',
            'critical', 'high' => 'danger',
            default => 'gray',
        };
    }

    public static function reportabilityLabel(?string $status): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => __('Possible issue'),
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE => __('Checked'),
            ReviewReportabilityStatus::NOT_REPORTABLE => __('Not reportable'),
            default => __('Not checked'),
        };
    }

    public static function reportabilityColor(?string $status): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'warning',
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 'info',
            ReviewReportabilityStatus::NOT_REPORTABLE => 'success',
            default => 'gray',
        };
    }

    private static function reviewerLabel(Review $review): string
    {
        return filled($review->reviewer_name) ? (string) $review->reviewer_name : __('Customer');
    }

    private static function locationLabel(?Location $location): string
    {
        $name = (string) ($location?->name ?: __('Unknown location'));
        $locality = ReviewManagementLocationColumn::locality($location);

        return filled($locality) ? "{$name} {$locality}" : $name;
    }

    private static function ratingLabel(Review $review): string
    {
        return "{$review->rating}/{$review->rating_max}";
    }

    private static function previewText(string $text, int $limit = 220): string
    {
        return Str::limit(Str::squish($text), $limit);
    }

    private static function originalReviewLinkHtml(Review $review): HtmlString
    {
        $url = app(ReviewOriginalUrlService::class)->safeUrlForReview($review);

        if (blank($url)) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">-</span>');
        }

        return new HtmlString('<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">'.e(__('Open original review')).'</a>');
    }

    private static function detailTextBlock(string $text, bool $isMuted = false): HtmlString
    {
        $classes = $isMuted
            ? 'rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-500 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10'
            : 'rounded-lg bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10';

        return new HtmlString('<div class="'.$classes.'">'.nl2br(e($text)).'</div>');
    }

    private static function ownerReplyText(Review $review): string
    {
        if (filled($review->owner_reply_text)) {
            return (string) $review->owner_reply_text;
        }

        if (filled($review->owner_answer)) {
            return (string) $review->owner_answer;
        }

        return '-';
    }

    private static function answeredLabel(Review $review): string
    {
        return ($review->is_answered || $review->has_owner_answer || self::ownerReplyText($review) !== '-') ? __('Yes') : __('No');
    }

    public static function replyPublishState(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        return match ($draft?->publish_status) {
            ReviewReplyPublishStatus::READY_TO_PUBLISH => __('Ready'),
            ReviewReplyPublishStatus::PUBLISH_BLOCKED => __('Blocked'),
            ReviewReplyPublishStatus::PUBLISHED => __('Published'),
            ReviewReplyPublishStatus::FAILED => __('Blocked'),
            default => '-',
        };
    }

    private static function bundlePublishBlockReason(Review $review): ?string
    {
        if (! self::hasSuggestedReply($review)) {
            return __('No suggested reply ready');
        }

        $draft = self::latestReplyDraft($review);

        if ($review->is_answered
            || $review->has_owner_answer
            || filled($review->owner_answer)
            || filled($review->owner_reply_text)
            || $draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            return __('Already published');
        }

        if ($draft !== null && in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            return __('Suggested reply is not available');
        }

        $riskAlert = ReviewRiskAlert::query()
            ->where('review_id', $review->id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->exists();

        if ($riskAlert) {
            return __('This review has an open risk alert');
        }

        $reportableStatus = $review->latestReportabilityAnalysis?->status;

        if (in_array($reportableStatus, [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ], true)) {
            return __('This review has a reportability flag');
        }

        return null;
    }

    private static function requiresSensitivePostConfirmation(Review $review): bool
    {
        return $review->rating <= 3
            || in_array($review->latestAnalysisResult?->risk_level, ['high', 'critical'], true);
    }

    public static function locationTooltip(?Location $location): string
    {
        $address = self::fullAddress($location);

        return filled($address) ? $address : __('The monitored location this review belongs to.');
    }

    private static function fullAddress(?Location $location): string
    {
        // Step 25C.1.1 — the address shown to customers is the verified
        // profile address when one exists, so stored geography that conflicts
        // with the verified profile is never presented as truth.
        return (string) (app(LocationDisplayTruthService::class)->display($location)['address'] ?? '');
    }

    private static function copySuggestedReplyBrowserHandler(Review $review): string
    {
        return '(async () => {
            const text = '.Js::from(self::suggestedReplyText($review)).';
            const fallbackCopy = () => {
                const textarea = document.createElement("textarea");
                textarea.value = text || "";
                textarea.setAttribute("readonly", "readonly");
                textarea.style.position = "fixed";
                textarea.style.opacity = "0";
                textarea.style.pointerEvents = "none";
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                document.execCommand("copy");
                textarea.remove();
            };

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text || "");
                    return;
                }

                fallbackCopy();
            } catch (error) {
                fallbackCopy();
            }
        })()';
    }

    private static function copyOriginalLanguageReplyBrowserHandler(Review $review): string
    {
        return '(async () => {
            const text = '.Js::from(self::originalLanguageReplyText($review)).';
            const fallbackCopy = () => {
                const textarea = document.createElement("textarea");
                textarea.value = text || "";
                textarea.setAttribute("readonly", "readonly");
                textarea.style.position = "fixed";
                textarea.style.opacity = "0";
                textarea.style.pointerEvents = "none";
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                document.execCommand("copy");
                textarea.remove();
            };

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text || "");
                    return;
                }

                fallbackCopy();
            } catch (error) {
                fallbackCopy();
            }
        })()';
    }

    private static function analysisSourceForReview(Review $review): ReviewAnalysisSource
    {
        return ReviewAnalysisSource::query()->updateOrCreate([
            'review_id' => $review->id,
            'source_provider_slug' => 'manual_review_bulk_action',
        ], [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'source_payload_hash' => $review->source_payload_hash,
            'input_json' => [
                'review_text' => $review->review_text,
                'original_review_text' => $review->original_review_text,
                'original_language' => $review->original_language,
                'rating_value' => $review->rating,
                'rating_max' => $review->rating_max,
                'reviewed_at' => $review->reviewed_at?->toISOString(),
                'owner_answer' => $review->owner_answer ?? $review->owner_reply_text,
                'has_owner_answer' => $review->has_owner_answer || $review->is_answered,
            ],
            'input_schema_version' => 1,
            'generated_at' => now(),
            'expires_at' => null,
        ]);
    }

    private static function canManageReviews(): bool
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

    public static function getPages(): array
    {
        return [
            'index' => ListReviews::route('/'),
            'view' => ViewReview::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['latestAnalysisResult', 'latestReportabilityAnalysis', 'latestOpenRiskAlert', 'location', 'replyDrafts'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageReviews();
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
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Reputation');
    }

    public static function getNavigationBadge(): ?string
    {
        // Step 24A.1 — the Dashboard status hero is the single "what needs me?"
        // surface. A lifetime unanswered-review count in the sidebar competed
        // with it (107 here vs 17 decisions on the Dashboard), so navigation
        // no longer shows attention badges.
        return null;
    }

    /**
     * Canonical unanswered-review count. Kept as a product fact (and covered
     * by tests) even though it is no longer rendered in navigation.
     */
    public static function unansweredReviewCount(): int
    {
        return Review::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('is_answered', false)
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationLabel(): string
    {
        return __('Reviews');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reviews');
    }

    public static function getModelLabel(): string
    {
        return __('Review');
    }
}
