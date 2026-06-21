<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewSentiment;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
use App\Services\Greplio\ReviewIntelligenceService;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewReportabilityService;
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
                    ->label(__('Provider'))
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->sortable()
                    ->formatStateUsing(fn (int $state, Review $record): string => "{$state}/{$record->rating_max}"),
                TextColumn::make('reviewer_name')
                    ->label(__('Reviewer'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review_text')
                    ->label(__('Review'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('reviewed_at')
                    ->label(__('Reviewed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                IconColumn::make('is_answered')
                    ->label(__('Answered'))
                    ->boolean(),
                IconColumn::make('is_risky')
                    ->label(__('Risky'))
                    ->boolean(),
                TextColumn::make('risk_score')
                    ->label(__('Risk Score'))
                    ->sortable(),
                TextColumn::make('sentiment')
                    ->label(__('Sentiment'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                TextColumn::make('latestAnalysisResult.risk_level')
                    ->label(__('Analysis Risk'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                IconColumn::make('latestAnalysisResult.reply_needed')
                    ->label(__('Reply Needed'))
                    ->boolean(),
                TextColumn::make('latestAnalysisResult.analyzed_at')
                    ->label(__('Analyzed At'))
                    ->dateTime(config('app.datetime_format')),
                TextColumn::make('latestReportabilityAnalysis.status')
                    ->label(__('Reportability'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        ReviewReportabilityStatus::LIKELY_REPORTABLE,
                        ReviewReportabilityStatus::POSSIBLY_REPORTABLE => __('Possible policy issue'),
                        ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => __('Human review needed'),
                        null => '-',
                        default => __('Reportability checked'),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        ReviewReportabilityStatus::LIKELY_REPORTABLE => 'success',
                        ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'warning',
                        ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'danger',
                        null => 'gray',
                        default => 'gray',
                    })
                    ->toggleable(),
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
                SelectFilter::make('provider_slug')
                    ->label(__('Provider'))
                    ->options(fn () => Review::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereNotNull('provider_slug')
                        ->distinct()
                        ->pluck('provider_slug', 'provider_slug')
                        ->toArray()),
                Filter::make('low_rating_reportability_needed')
                    ->label(__('Low rating reportability needed'))
                    ->query(fn (Builder $query): Builder => $query
                        ->where('rating', '<=', 3)
                        ->whereDoesntHave('latestReportabilityAnalysis')),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('checkReportability')
                    ->label(__('Check reportability'))
                    ->icon('heroicon-o-flag')
                    ->tooltip(__('Check whether this low-rating review may have a policy issue. This does not contact Google or post anything.'))
                    ->requiresConfirmation()
                    ->visible(fn (Review $record): bool => (int) $record->rating <= 3)
                    ->action(function (Review $record, ReviewReportabilityService $service): void {
                        if ($record->tenant_id !== Filament::getTenant()->id) {
                            return;
                        }

                        $analysis = $service->analyzeReview($record, true);

                        Notification::make()
                            ->success()
                            ->title(__('Reportability: :status', [
                                'status' => __(str($analysis->status)->headline()->toString()),
                            ]))
                            ->send();
                    }),
                Action::make('viewReportability')
                    ->label(__('Reportability: possible'))
                    ->icon('heroicon-o-eye')
                    ->url(fn (): string => ReviewReportabilityAnalysisResource::getUrl('index'))
                    ->visible(fn (Review $record): bool => $record->latestReportabilityAnalysis !== null
                        && in_array($record->latestReportabilityAnalysis->status, [
                            ReviewReportabilityStatus::LIKELY_REPORTABLE,
                            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
                        ], true)),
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
