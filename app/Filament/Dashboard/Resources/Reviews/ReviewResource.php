<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewSentiment;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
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
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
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
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->tooltip(__('The monitored location this item belongs to.'))
                    ->searchable()
                    ->sortable(),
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
                TextColumn::make('reviewed_at')
                    ->label(__('Reviewed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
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
                    ->color(fn (Review $record): string => self::analysisRiskColor($record->latestAnalysisResult?->risk_level)),
                TextColumn::make('latestReportabilityAnalysis.status')
                    ->label(__('Reportability'))
                    ->tooltip(__('Shows whether this review may need Google policy review.'))
                    ->state(fn (Review $record): string => self::reportabilityLabel($record->latestReportabilityAnalysis?->status))
                    ->badge()
                    ->color(fn (Review $record): string => self::reportabilityColor($record->latestReportabilityAnalysis?->status)),
                TextColumn::make('reply_needed_display')
                    ->label(__('Reply Needed'))
                    ->tooltip(__('Shows whether this review may need a public reply.'))
                    ->state(fn (Review $record): string => self::replyNeededLabel($record))
                    ->badge()
                    ->color(fn (Review $record): string => self::replyNeededColor($record)),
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
                    Action::make('openOriginalReview')
                        ->label(__('Open Original Review'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (Review $record): ?string => app(ReviewOriginalUrlService::class)->safeUrlForReview($record))
                        ->openUrlInNewTab()
                        ->extraAttributes(['rel' => 'noopener noreferrer'])
                        ->visible(fn (Review $record): bool => app(ReviewOriginalUrlService::class)->hasSafeUrl($record)),
                    Action::make('viewReplyDrafts')
                        ->label(__('View Reply Drafts'))
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->url(fn (): string => ReviewReplyDraftResource::getUrl('index'))
                        ->visible(fn (Review $record): bool => $record->replyDrafts()->exists()),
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
                        ->label(__('Generate Reply Drafts'))
                        ->tooltip(__('Create draft replies for selected reviews. Drafts are not posted publicly.'))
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
                                ->title(__('Reply drafts generated: :generated. Skipped: :skipped.', [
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
            ->with(['latestAnalysisResult', 'latestReportabilityAnalysis', 'location'])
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
