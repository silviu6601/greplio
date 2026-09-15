<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewSentiment;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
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
use Filament\Tables\Columns\IconColumn;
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
                    ->width('13rem')
                    ->tooltip(fn (Review $record): string => self::locationTooltip($record->location)),
                TextColumn::make('provider_slug')
                    ->label(__('Review Origin'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::sourceLabel($state))
                    ->color('gray')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::sourceLabel($state === 'yelp' ? 'yelp' : ($state === 'fake' ? 'fake' : ($state ?? 'unknown'))))
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->width('4.5rem')
                    ->sortable()
                    ->formatStateUsing(fn (int $state, Review $record): string => "{$state}/{$record->rating_max}"),
                TextColumn::make('reviewer_name')
                    ->label(__('Reviewer'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('review_text')
                    ->label(__('Review'))
                    ->tooltip(fn (Review $record): string => self::reviewText($record))
                    ->state(fn (Review $record): string => self::reviewText($record))
                    ->formatStateUsing(fn (string $state, Review $record): HtmlString => self::tableTextPreview($state, ! self::hasReviewText($record)))
                    ->wrap()
                    ->lineClamp(2)
                    ->width('30rem')
                    ->searchable(),
                TextColumn::make('suggested_reply')
                    ->label(__('Suggested Reply'))
                    ->tooltip(fn (Review $record): string => self::hasSuggestedReply($record)
                        ? self::suggestedReplyText($record)
                        : __('-'))
                    ->state(fn (Review $record): string => self::suggestedReplyText($record))
                    ->formatStateUsing(fn (Review $record, string $state): HtmlString => self::tableTextPreview($state, $state === '-'))
                    ->wrap()
                    ->lineClamp(2)
                    ->width('30rem'),
                TextColumn::make('suggested_reply_source')
                    ->label(__('Reply Source'))
                    ->tooltip(__('A = AI generated, F = fallback generated, M = manually edited, U = unknown/legacy'))
                    ->state(fn (Review $record): ?string => self::suggestedReplySourceLabel($record))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'A' => 'success',
                        'F' => 'warning',
                        'M' => 'info',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reply_status')
                    ->label(__('Reply Status'))
                    ->tooltip(__('Current manual reply workflow status for this review.'))
                    ->state(fn (Review $record): string => self::replyStatusLabel($record))
                    ->badge()
                    ->width('8rem')
                    ->color(fn (Review $record): string => self::replyStatusColor($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_answered')
                    ->label(__('Answered'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_risky')
                    ->label(__('Risky'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('risk_score')
                    ->label(__('Risk Score'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sentiment')
                    ->label(__('Sentiment'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString()))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latestAnalysisResult.risk_level')
                    ->label(__('Analysis Risk'))
                    ->tooltip(__('AI risk level based on review content and business impact.'))
                    ->state(fn (Review $record): string => self::analysisRiskLabel($record->latestAnalysisResult?->risk_level))
                    ->badge()
                    ->color(fn (Review $record): string => self::analysisRiskColor($record->latestAnalysisResult?->risk_level))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latestReportabilityAnalysis.status')
                    ->label(__('Report'))
                    ->tooltip(__('Shows whether this review may need Google policy review.'))
                    ->state(fn (Review $record): string => self::reportabilityLabel($record->latestReportabilityAnalysis?->status))
                    ->badge()
                    ->color(fn (Review $record): string => self::reportabilityColor($record->latestReportabilityAnalysis?->status))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reply_needed_display')
                    ->label(__('Reply Needed'))
                    ->tooltip(__('Shows whether this review may need a public reply.'))
                    ->state(fn (Review $record): string => self::replyNeededLabel($record))
                    ->badge()
                    ->color(fn (Review $record): string => self::replyNeededColor($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reviewed_at')
                    ->label(__('Received'))
                    ->tooltip(__('Date the customer review was received.'))
                    ->dateTime(config('app.datetime_format'))
                    ->width('11rem')
                    ->sortable(),
                TextColumn::make('latestAnalysisResult.analyzed_at')
                    ->label(__('Analyzed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label(__('Source'))
                    ->options([
                        'google' => __('Google'),
                        'yelp' => __('Yelp'),
                        'fake' => __('Demo'),
                    ]),
                SelectFilter::make('view')
                    ->label(__('View'))
                    ->options([
                        'actionable' => __('Needs action'),
                        'all' => __('All reviews'),
                    ])
                    ->default('actionable')
                    ->query(fn (Builder $query, array $data): Builder => ($data['value'] ?? 'actionable') === 'actionable'
                        ? self::scopeActionableView($query)
                        : $query),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('rating')
                    ->label(__('Rating'))
                    ->options([
                        5 => '5',
                        4 => '4',
                        3 => '3',
                        2 => '2',
                        1 => '1',
                    ]),
                SelectFilter::make('is_answered')
                    ->label(__('Answered'))
                    ->options([
                        1 => __('Answered'),
                        0 => __('Unanswered'),
                    ]),
                SelectFilter::make('is_risky')
                    ->label(__('Risky'))
                    ->options([
                        1 => __('Risky'),
                        0 => __('Not Risky'),
                    ]),
                SelectFilter::make('sentiment')
                    ->label(__('Sentiment'))
                    ->options([
                        ReviewSentiment::POSITIVE => __('Positive'),
                        ReviewSentiment::NEUTRAL => __('Neutral'),
                        ReviewSentiment::NEGATIVE => __('Negative'),
                    ]),
                SelectFilter::make('reply_status')
                    ->label(__('Reply Status'))
                    ->options([
                        'ready' => __('Ready to publish'),
                        'needs_reply' => __('Needs reply'),
                        'blocked' => __('Blocked'),
                        'published' => __('Published'),
                        'not_needed' => __('Not needed'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::scopeReplyStatusFilter($query, $data['value'] ?? null)),
                Filter::make('low_rating_reportability_needed')
                    ->label(__('Low rating reportability needed'))
                    ->query(fn (Builder $query): Builder => $query
                        ->where('rating', '<=', 3)
                        ->whereDoesntHave('latestReportabilityAnalysis')),
            ])
            ->recordAction('readAndReply')
            ->recordActions([
                self::generateReplyAction(),
                self::reviewIssueAction(),
                self::readAndReplyAction(),
                ActionGroup::make([
                    self::openRiskAlertAction(),
                    self::openReportabilityAction(),
                    self::postReplyToGoogleAction(),
                    self::connectGoogleBusinessAction(),
                    self::viewAction(),
                    self::editSuggestedReplyAction(),
                    self::copySuggestedReplyAction(),
                    self::openOriginalReviewAction(),
                    DeleteAction::make()
                        ->tooltip(__('Delete this imported review record from Greplio.'))
                        ->visible(fn (Review $record): bool => static::canDelete($record)),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment(Alignment::End->value)
            ->emptyStateHeading(__('No reviews synced yet'))
            ->emptyStateDescription(__('Reviews appear after you add a location and sync its review data. Start with Locations, connect the profile, then run Sync Reviews Now or wait for monitoring. Greplio will analyze reviews and prepare safe next steps after sync.'))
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
                try {
                    $service->queueDraftForReview($record, 'manual_generate', force: true);
                } catch (Throwable) {
                    Notification::make()
                        ->title(__('Could not generate reply.'))
                        ->body(__('Try again in a moment.'))
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('Suggested reply is being prepared.'))
                    ->body(__('Greplio prepares it in the background. It will appear on the review as soon as it is ready, and you always review it before posting.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * ONE obvious primary action for blocked reviews: hand off to the
     * dedicated risk/reportability workflow instead of publishing.
     */
    public static function reviewIssueAction(): Action
    {
        return Action::make('reviewIssue')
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
            ->label(__('Review risk alert'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('warning')
            ->visible(fn (Review $record): bool => self::openRiskAlert($record) !== null)
            ->url(fn (Review $record): string => ReviewRiskAlertResource::getUrl('view', ['record' => self::openRiskAlert($record)]));
    }

    public static function openReportabilityAction(): Action
    {
        return Action::make('openReportability')
            ->label(__('Open reportability review'))
            ->icon('heroicon-o-flag')
            ->color('info')
            ->visible(fn (Review $record): bool => in_array(
                $record->latestReportabilityAnalysis?->status,
                [
                    ReviewReportabilityStatus::LIKELY_REPORTABLE,
                    ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
                ],
                true,
            ))
            ->url(fn (): string => ReviewReportabilityAnalysisResource::getUrl('index'));
    }

    private static function openRiskAlert(Review $record): ?ReviewRiskAlert
    {
        return $record->latestOpenRiskAlert;
    }

    private static function issueHandoffUrl(Review $record): string
    {
        $alert = self::openRiskAlert($record);

        if ($alert !== null) {
            return ReviewRiskAlertResource::getUrl('view', ['record' => $alert]);
        }

        return ReviewReportabilityAnalysisResource::getUrl('index');
    }

    public static function readAndReplyAction(): Action
    {
        return Action::make('readAndReply')
            ->label(fn (Review $record): string => match (self::customerState($record)) {
                'ready' => __('Review reply'),
                'published' => __('View reply'),
                'blocked' => __('View details'),
                default => __('View'),
            })
            ->icon('heroicon-o-eye')
            ->tooltip(__('Open the full review details.'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (Review $record): string => __('Review from :reviewer · :location', [
                'reviewer' => self::reviewerLabel($record),
                'location' => self::locationLabel($record->location),
            ]))
            ->modalSubmitAction(fn (Action $action, Review $record): Action => $action
                ->label(__('Save'))
                ->visible(self::hasSuggestedReply($record)))
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions([
                self::editSuggestedReplyAction('editSuggestedReplyFromDetails'),
                self::copySuggestedReplyAction('copySuggestedReplyFromDetails')->hiddenLabel(),
                self::copyOriginalLanguageReplyAction('copyOriginalLanguageReplyFromDetails')->hiddenLabel(),
                self::openOriginalReviewAction('openOriginalReviewFromDetails')->hiddenLabel(),
            ])
            ->schema([
                Section::make(__('Review'))
                    ->schema([
                        Placeholder::make('review_rating')
                            ->label(__('Rating'))
                            ->content(fn (Review $record): string => self::ratingLabel($record)),
                        Placeholder::make('review_received')
                            ->label(__('Received'))
                            ->content(fn (Review $record): string => $record->reviewed_at?->format(config('app.datetime_format')) ?? '-'),
                        Placeholder::make('review_source')
                            ->label(__('Review Origin'))
                            ->content(fn (Review $record): string => self::sourceLabel($record->provider_slug)),
                        Placeholder::make('review_original_link')
                            ->label(__('Original Review'))
                            ->content(fn (Review $record): HtmlString => self::originalReviewLinkHtml($record)),
                        Placeholder::make('review_text_full')
                            ->label(__('Full review text'))
                            ->content(fn (Review $record): HtmlString => self::detailTextBlock(self::reviewText($record), ! self::hasReviewText($record)))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make(__('Suggested Reply'))
                    ->schema([
                        Textarea::make('draft_text')
                            ->label(__('Suggested Reply'))
                            ->helperText(__('Suggestions are drafts only. Review and edit before posting to Google.'))
                            ->rows(12)
                            ->maxLength(2000)
                            ->disabled(fn (Review $record): bool => ! self::hasSuggestedReply($record))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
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
                        Placeholder::make('status_reply_status')
                            ->label(__('Reply Status'))
                            ->content(fn (Review $record): string => self::replyStatusLabel($record)),
                        Placeholder::make('status_answered')
                            ->label(__('Answered'))
                            ->content(fn (Review $record): string => self::answeredLabel($record)),
                        Placeholder::make('status_reportability')
                            ->label(__('Reportability'))
                            ->content(fn (Review $record): string => self::reportabilityLabel($record->latestReportabilityAnalysis?->status)),
                        Placeholder::make('status_risk')
                            ->label(__('Risk'))
                            ->content(fn (Review $record): string => self::riskSummaryLabel($record)),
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
            ->action(function (Review $record, ReviewReplyDraftService $service, array $data): void {
                $draft = self::latestReplyDraft($record);

                if ($draft === null) {
                    return;
                }

                $service->updateDraftText($draft, auth()->user(), Filament::getTenant(), (string) $data['draft_text']);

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

    public static function postReplyToGoogleAction(): Action
    {
        return Action::make('postReplyToGoogle')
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
                $user = auth()->user();
                $tenant = Filament::getTenant();

                if ($user === null || $tenant === null) {
                    Notification::make()
                        ->title(__('You must be signed in to post replies.'))
                        ->warning()
                        ->send();

                    return;
                }

                try {
                    $publisher->publish($record, $user, $tenant);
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
            });
    }

    public static function connectGoogleBusinessAction(): Action
    {
        return Action::make('connectGoogleBusiness')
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

    public static function tableTextPreview(string $state, bool $isEmpty = false): HtmlString
    {
        if ($isEmpty && $state === '-') {
            return new HtmlString('<div class="flex min-h-[3.5rem] items-center justify-center text-sm text-gray-500 dark:text-gray-400">-</div>');
        }

        if ($isEmpty) {
            return new HtmlString('<div class="flex min-h-[3.5rem] items-center text-sm text-gray-500 dark:text-gray-400">'.e($state).'</div>');
        }

        return new HtmlString('<div class="line-clamp-2 max-w-[30rem] min-h-[3.5rem] whitespace-normal break-words text-sm leading-5">'.e(self::previewText($state)).'</div>');
    }

    public static function replyStatusLabel(Review $review): string
    {
        return match (self::customerState($review)) {
            'published' => __('Published'),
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
        return self::scopeReadySuggestedReplies(
            Review::query()->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
        )->count();
    }

    private static function scopeReplyStatusFilter(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'ready' => self::scopeReadySuggestedReplies($query),
            'published' => $query->where(function (Builder $query): void {
                $query
                    ->where('is_answered', true)
                    ->orWhere('has_owner_answer', true)
                    ->orWhereNotNull('owner_answer')
                    ->orWhereNotNull('owner_reply_text')
                    ->orWhereHas('replyDrafts', fn (Builder $query): Builder => $query->where('publish_status', ReviewReplyPublishStatus::PUBLISHED));
            }),
            'blocked' => $query->whereHas('replyDrafts', fn (Builder $query): Builder => $query
                ->where('publish_status', ReviewReplyPublishStatus::PUBLISH_BLOCKED)
                ->orWhereIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED])),
            'not_needed' => $query
                ->whereDoesntHave('replyDrafts')
                ->whereHas('latestAnalysisResult', fn (Builder $query): Builder => $query->where('reply_needed', false)),
            'needs_reply' => $query
                ->where('is_answered', false)
                ->where('has_owner_answer', false)
                ->whereNull('owner_answer')
                ->whereNull('owner_reply_text')
                ->whereDoesntHave('replyDrafts')
                ->where(function (Builder $query): void {
                    $query
                        ->whereDoesntHave('latestAnalysisResult')
                        ->orWhereHas('latestAnalysisResult', fn (Builder $query): Builder => $query->where('reply_needed', true));
                }),
            default => $query,
        };
    }

    /**
     * Default customer view: work that actually needs attention (needs reply,
     * ready to publish, blocked/attention). Already-replied and not-needed
     * reviews are excluded but remain reachable via "All reviews".
     */
    private static function scopeActionableView(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $query): Builder => self::scopeReplyStatusFilter($query, 'needs_reply'))
            ->orWhere(fn (Builder $query): Builder => self::scopeReplyStatusFilter($query, 'ready'))
            ->orWhere(fn (Builder $query): Builder => self::scopeReplyStatusFilter($query, 'blocked'));
    }

    private static function scopeReadySuggestedReplies(Builder $query): Builder
    {
        return $query
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text')
            ->whereHas('replyDrafts', fn (Builder $query): Builder => $query
                ->whereNotIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED])
                ->where(function (Builder $query): void {
                    $query
                        ->whereNull('publish_status')
                        ->orWhereNotIn('publish_status', [
                            ReviewReplyPublishStatus::PUBLISHED,
                            ReviewReplyPublishStatus::PUBLISH_BLOCKED,
                            ReviewReplyPublishStatus::FAILED,
                        ]);
                }));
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

    private static function replyNeededLabel(Review $review): string
    {
        if ($review->is_answered || $review->has_owner_answer) {
            return __('No');
        }

        return $review->latestAnalysisResult?->reply_needed ? __('Yes') : __('No');
    }

    private static function replyNeededColor(Review $review): string
    {
        return self::replyNeededLabel($review) === __('Yes') ? 'warning' : 'gray';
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

    private static function previewText(string $text): string
    {
        return Str::limit(Str::squish($text), 160);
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

    private static function riskSummaryLabel(Review $review): string
    {
        $parts = [
            self::analysisRiskLabel($review->latestAnalysisResult?->risk_level),
        ];

        if ($review->is_risky) {
            $parts[] = __('Needs attention');
        }

        return implode(' · ', array_unique(array_filter($parts)));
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
        if ($location === null) {
            return '';
        }

        if (filled($location->formatted_address)) {
            return (string) $location->formatted_address;
        }

        return collect([
            $location->address_line_1,
            $location->address_line_2,
            $location->city,
            $location->state,
            $location->postal_code,
            $location->country,
        ])
            ->filter(fn (?string $part): bool => filled($part))
            ->unique()
            ->implode(', ');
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
