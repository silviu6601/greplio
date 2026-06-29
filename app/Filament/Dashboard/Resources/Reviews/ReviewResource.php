<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewSentiment;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewIntelligenceService;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewReplyPublishPreparationService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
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
                ReviewManagementLocationColumn::make(),
                TextColumn::make('provider_slug')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::sourceLabel($state))
                    ->color('gray')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->sortable()
                    ->formatStateUsing(fn (int $state, Review $record): string => "{$state}/{$record->rating_max}"),
                TextColumn::make('reviewer_name')
                    ->label(__('Reviewer'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('review_text')
                    ->label(__('Review'))
                    ->tooltip(__('Customer review text imported from Google.'))
                    ->state(fn (Review $record): string => filled($record->review_text)
                        ? (string) $record->review_text
                        : __('No written review'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('suggested_reply')
                    ->label(__('Suggested Reply'))
                    ->state(fn (Review $record): string => self::suggestedReplyPreview($record))
                    ->tooltip(fn (Review $record): string => self::suggestedReplyPreview($record, 300))
                    ->limit(100),
                TextColumn::make('reply_status')
                    ->label(__('Reply Status'))
                    ->state(fn (Review $record): string => self::replyStatusLabel($record))
                    ->badge()
                    ->color(fn (Review $record): string => self::replyStatusColor($record)),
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
                    ->color(fn (Review $record): string => self::reportabilityColor($record->latestReportabilityAnalysis?->status)),
                TextColumn::make('reply_needed_display')
                    ->label(__('Reply Needed'))
                    ->tooltip(__('Shows whether this review may need a public reply.'))
                    ->state(fn (Review $record): string => self::replyNeededLabel($record))
                    ->badge()
                    ->color(fn (Review $record): string => self::replyNeededColor($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reviewed_at')
                    ->label(__('Reviewed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('latestAnalysisResult.analyzed_at')
                    ->label(__('Analyzed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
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
                Filter::make('low_rating_reportability_needed')
                    ->label(__('Low rating reportability needed'))
                    ->query(fn (Builder $query): Builder => $query
                        ->where('rating', '<=', 3)
                        ->whereDoesntHave('latestReportabilityAnalysis')),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    self::editSuggestedReplyAction(),
                    self::generateSuggestedReplyAction(),
                    self::blockReplyAction(),
                    self::unblockReplyAction(),
                    Action::make('openOriginalReview')
                        ->label(__('Open Original Review'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (Review $record): ?string => app(ReviewOriginalUrlService::class)->safeUrlForReview($record))
                        ->openUrlInNewTab()
                        ->extraAttributes(['rel' => 'noopener noreferrer'])
                        ->visible(fn (Review $record): bool => app(ReviewOriginalUrlService::class)->hasSafeUrl($record)),
                    self::checkReportabilityAction(),
                    DeleteAction::make()
                        ->visible(fn (Review $record): bool => auth()->user()?->can('delete', $record) ?? false),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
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
                        ->tooltip(__('Create suggested replies for selected reviews. Suggested replies are not posted publicly.'))
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewReplyDraftService $reviewReplyDraftService): void {
                            $generated = 0;
                            $skipped = 0;

                            foreach ($records as $review) {
                                if ($review->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

                                try {
                                    $draft = $reviewReplyDraftService->createDraftForReview($review, ['force' => true]);
                                    $draft === null ? $skipped++ : $generated++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title(__('Suggested replies generated: :generated. Skipped: :skipped.', [
                                    'generated' => $generated,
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
            ->defaultSort('reviewed_at', 'desc');
    }

    private static function editSuggestedReplyAction(): Action
    {
        return Action::make('editSuggestedReply')
            ->label(__('Edit/use suggested reply'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (Review $record): bool => self::canManageReviews() && self::latestReplyDraft($record) !== null)
            ->schema([
                Textarea::make('draft_text')
                    ->label(__('Suggested Reply'))
                    ->required()
                    ->maxLength(2000),
            ])
            ->fillForm(fn (Review $record): array => [
                'draft_text' => (string) self::latestReplyDraft($record)?->draft_text,
            ])
            ->action(function (Review $record, ReviewReplyDraftService $service, array $data): void {
                $draft = self::latestReplyDraft($record);

                if ($draft === null) {
                    return;
                }

                $service->updateDraftText($draft, auth()->user(), Filament::getTenant(), (string) $data['draft_text']);

                Notification::make()
                    ->title(__('Suggested reply updated. Copy it and post manually.'))
                    ->success()
                    ->send();
            });
    }

    private static function generateSuggestedReplyAction(): Action
    {
        return Action::make('generateSuggestedReply')
            ->label(__('Generate suggested reply'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(fn (): bool => self::canManageReviews())
            ->requiresConfirmation()
            ->modalDescription(__('Greplio creates a suggested reply only. It will not post to Google automatically.'))
            ->action(function (Review $record, ReviewReplyDraftService $service): void {
                $draft = $service->createDraftForReview($record, ['force' => true]);

                Notification::make()
                    ->title($draft === null ? __('Suggested reply was not generated.') : __('Suggested reply generated.'))
                    ->success()
                    ->send();
            });
    }

    private static function blockReplyAction(): Action
    {
        return Action::make('blockReply')
            ->label(__('Block reply'))
            ->icon('heroicon-o-lock-closed')
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && ($draft = self::latestReplyDraft($record)) !== null
                && $draft->publish_status !== ReviewReplyPublishStatus::PUBLISH_BLOCKED
                && $draft->publish_status !== ReviewReplyPublishStatus::PUBLISHED)
            ->schema([
                Textarea::make('reason')
                    ->label(__('Reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (Review $record, ReviewReplyPublishPreparationService $service, array $data): void {
                $draft = self::latestReplyDraft($record);

                if ($draft === null) {
                    return;
                }

                $service->blockPublish($draft, (string) $data['reason'], auth()->user());

                Notification::make()
                    ->title(__('Reply blocked.'))
                    ->success()
                    ->send();
            });
    }

    private static function unblockReplyAction(): Action
    {
        return Action::make('unblockReply')
            ->label(__('Unblock reply'))
            ->icon('heroicon-o-lock-open')
            ->visible(fn (Review $record): bool => self::canManageReviews()
                && self::latestReplyDraft($record)?->publish_status === ReviewReplyPublishStatus::PUBLISH_BLOCKED)
            ->requiresConfirmation()
            ->action(function (Review $record, ReviewReplyPublishPreparationService $service): void {
                $draft = self::latestReplyDraft($record);

                if ($draft === null) {
                    return;
                }

                $service->unmarkReadyToPublish($draft, auth()->user());

                Notification::make()
                    ->title(__('Reply unblocked.'))
                    ->success()
                    ->send();
            });
    }

    private static function checkReportabilityAction(): Action
    {
        return Action::make('checkReportability')
            ->label(__('Check reportability'))
            ->icon('heroicon-o-flag')
            ->visible(fn (Review $record): bool => self::canManageReviews() && $record->rating <= 3)
            ->action(function (Review $record, ReviewReportabilityService $service): void {
                $service->analyzeReview($record, true);

                Notification::make()
                    ->title(__('Reportability checked.'))
                    ->success()
                    ->send();
            });
    }

    private static function suggestedReplyPreview(Review $review, int $limit = 100): string
    {
        $draft = self::latestReplyDraft($review);

        if ($draft === null || blank($draft->draft_text)) {
            return '-';
        }

        return str((string) $draft->draft_text)->limit($limit)->toString();
    }

    private static function replyStatusLabel(Review $review): string
    {
        $draft = self::latestReplyDraft($review);

        if ($review->is_answered || $review->has_owner_answer || filled($review->owner_answer) || filled($review->owner_reply_text)) {
            return __('Published');
        }

        if ($draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            return __('Published');
        }

        if ($draft?->publish_status === ReviewReplyPublishStatus::PUBLISH_BLOCKED
            || in_array($draft?->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            return __('Blocked');
        }

        if ($draft !== null) {
            return __('Ready');
        }

        if ($review->latestAnalysisResult !== null && ! $review->latestAnalysisResult->reply_needed) {
            return __('Not needed');
        }

        return __('Needs reply');
    }

    private static function replyStatusColor(Review $review): string
    {
        return match (self::replyStatusLabel($review)) {
            __('Ready') => 'info',
            __('Published'), __('Not needed') => 'success',
            __('Blocked') => 'danger',
            default => 'warning',
        };
    }

    private static function latestReplyDraft(Review $review): ?ReviewReplyDraft
    {
        if ($review->relationLoaded('replyDrafts')) {
            return $review->replyDrafts->sortByDesc('id')->first();
        }

        return $review->replyDrafts()->latest('id')->first();
    }

    private static function sourceLabel(?string $provider): string
    {
        return match ($provider) {
            'dataforseo', 'google-business-profile' => __('Google'),
            'fake' => __('Demo'),
            null, '' => __('Unknown'),
            default => __(str($provider)->replace(['-', '_'], ' ')->headline()->toString()),
        };
    }

    private static function analysisRiskLabel(?string $riskLevel): string
    {
        return match ($riskLevel) {
            'low' => __('Low'),
            'medium' => __('Medium'),
            'critical', 'high' => __('Critical'),
            default => __('None'),
        };
    }

    private static function analysisRiskColor(?string $riskLevel): string
    {
        return match ($riskLevel) {
            'low' => 'success',
            'medium' => 'warning',
            'critical', 'high' => 'danger',
            default => 'gray',
        };
    }

    private static function reportabilityLabel(?string $status): string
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

    private static function reportabilityColor(?string $status): string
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
            ->with(['latestAnalysisResult', 'latestReportabilityAnalysis', 'location', 'replyDrafts'])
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
        return __('Review Management');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = Review::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('is_answered', false)
            ->count();

        return $count > 0 ? (string) $count : null;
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
