<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReviewRiskAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Risk Alert'))
                    ->schema([
                        TextEntry::make('location.name')
                            ->label(__('Location'))
                            ->placeholder('-'),
                        TextEntry::make('severity')
                            ->label(__('Severity'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                        TextEntry::make('category')
                            ->label(__('Risk Type'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                        TextEntry::make('detected_at')
                            ->label(__('Detected At'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('risk_score')
                            ->label(__('Risk Score'))
                            ->placeholder('-'),
                        TextEntry::make('matched_keyword')
                            ->label(__('Matched Keyword'))
                            ->placeholder('-'),
                        TextEntry::make('recommended_action')
                            ->label(__('Recommended Action'))
                            ->placeholder('-')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                        TextEntry::make('resolved_at')
                            ->label(__('Resolved At'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('summary')
                            ->label(__('Safe Summary'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('review.review_text')
                            ->label(__('Related Review'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
