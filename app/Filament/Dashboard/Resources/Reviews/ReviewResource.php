<?php

namespace App\Filament\Dashboard\Resources\Reviews;

use App\Constants\ReviewSentiment;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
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
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->toArray()),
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
            ])
            ->recordActions([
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
            ])
            ->defaultSort('reviewed_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviews::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['latestAnalysisResult', 'location'])
            ->where('tenant_id', Filament::getTenant()->id);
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
            ->where('tenant_id', Filament::getTenant()->id)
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
