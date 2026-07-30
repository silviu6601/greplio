<?php

namespace App\Filament\Dashboard\Resources\Reviews\Schemas;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\Review;
use App\Services\Greplio\ReviewOriginalUrlService;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReviewInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Review'))
                    ->schema([
                        TextEntry::make('location.name')
                            ->label(__('Location'))
                            ->state(fn (Review $record): string => trim(implode(' ', array_filter([
                                $record->location?->name,
                                ReviewManagementLocationColumn::locality($record->location),
                            ]))) ?: '-')
                            ->placeholder('-'),
                        TextEntry::make('rating')
                            ->label(__('Rating'))
                            ->formatStateUsing(fn (int $state, $record): string => "{$state}/{$record->rating_max}"),
                        TextEntry::make('reviewer_name')
                            ->label(__('Reviewer'))
                            ->placeholder('-'),
                        TextEntry::make('reviewed_at')
                            ->label(__('Received'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('provider_slug')
                            ->label(__('Review Origin'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (?string $state): string => match ($state) {
                                'dataforseo', 'google-business-profile' => __('Google'),
                                'fake' => __('Demo'),
                                null, '' => __('Unknown'),
                                default => __(str($state)->replace(['-', '_'], ' ')->headline()->toString()),
                            }),
                        TextEntry::make('original_review_link')
                            ->label(__('Original Review Link'))
                            ->state(fn (Review $record): string => app(ReviewOriginalUrlService::class)->hasSafeUrl($record) ? __('Open original review') : '-')
                            ->url(fn (Review $record): ?string => app(ReviewOriginalUrlService::class)->safeUrlForReview($record))
                            ->openUrlInNewTab(),
                        IconEntry::make('is_answered')
                            ->label(__('Answered'))
                            ->boolean(),
                        TextEntry::make('reply_status')
                            ->label(__('Reply Status'))
                            ->state(fn (Review $record): string => ReviewResource::replyStatusLabel($record))
                            ->badge()
                            ->color(fn (Review $record): string => ReviewResource::replyStatusColor($record)),
                        TextEntry::make('latestReportabilityAnalysis.status')
                            ->label(__('Reportability Status'))
                            ->state(fn (Review $record): string => ReviewResource::reportabilityLabel($record->latestReportabilityAnalysis?->status))
                            ->badge()
                            ->color(fn (Review $record): string => ReviewResource::reportabilityColor($record->latestReportabilityAnalysis?->status)),
                        TextEntry::make('latestAnalysisResult.risk_level')
                            ->label(__('Risk'))
                            ->state(fn (Review $record): string => ReviewResource::analysisRiskLabel($record->latestAnalysisResult?->risk_level))
                            ->badge()
                            ->color(fn (Review $record): string => ReviewResource::analysisRiskColor($record->latestAnalysisResult?->risk_level)),
                        TextEntry::make('sentiment')
                            ->label(__('Sentiment'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                        TextEntry::make('latestAnalysisResult.analyzed_at')
                            ->label(__('Analyzed At'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('review_text')
                            ->label(__('Review Text'))
                            ->state(fn (Review $record): string => ReviewResource::reviewText($record))
                            ->columnSpanFull(),
                        TextEntry::make('suggested_reply')
                            ->label(__('Suggested Reply'))
                            ->state(fn (Review $record): string => ReviewResource::suggestedReplyText($record))
                            ->columnSpanFull(),
                        TextEntry::make('original_language_reply')
                            ->label(fn (Review $record): string => __('Suggested Reply — :language', ['language' => ReviewResource::originalLanguageName($record)]))
                            ->state(fn (Review $record): string => ReviewResource::originalLanguageReplyText($record))
                            ->visible(fn (Review $record): bool => ReviewResource::hasOriginalLanguageReply($record))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('owner_reply_text')
                            ->label(__('Owner Reply'))
                            ->state(fn (Review $record): string => filled($record->owner_reply_text)
                                ? (string) $record->owner_reply_text
                                : (filled($record->owner_answer) ? (string) $record->owner_answer : '-'))
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
