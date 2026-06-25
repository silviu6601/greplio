<?php

namespace App\Filament\Dashboard\Resources\Reviews\Schemas;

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
                            ->placeholder('-'),
                        TextEntry::make('rating')
                            ->label(__('Rating'))
                            ->formatStateUsing(fn (int $state, $record): string => "{$state}/{$record->rating_max}"),
                        TextEntry::make('reviewer_name')
                            ->label(__('Reviewer'))
                            ->placeholder('-'),
                        TextEntry::make('reviewed_at')
                            ->label(__('Review Date'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('provider_slug')
                            ->label(__('Source'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (?string $state): string => match ($state) {
                                'dataforseo', 'google-business-profile' => __('Google'),
                                'fake' => __('Demo'),
                                null, '' => __('Unknown'),
                                default => __(str($state)->replace(['-', '_'], ' ')->headline()->toString()),
                            }),
                        TextEntry::make('sentiment')
                            ->label(__('Sentiment'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                        IconEntry::make('is_answered')
                            ->label(__('Answered'))
                            ->boolean(),
                        IconEntry::make('is_risky')
                            ->label(__('Risky'))
                            ->boolean(),
                        TextEntry::make('risk_score')
                            ->label(__('Risk Score'))
                            ->placeholder('-'),
                        TextEntry::make('review_text')
                            ->label(__('Review Text'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('owner_reply_text')
                            ->label(__('Owner Reply'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
