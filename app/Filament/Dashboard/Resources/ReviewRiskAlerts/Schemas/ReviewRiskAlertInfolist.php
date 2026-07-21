<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Models\ReviewRiskAlert;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReviewRiskAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Related Review'))
                    ->schema([
                        TextEntry::make('location.name')
                            ->label(__('Location'))
                            ->placeholder('-'),
                        TextEntry::make('review.reviewer_name')
                            ->label(__('Reviewer'))
                            ->placeholder('-'),
                        TextEntry::make('review.rating')
                            ->label(__('Rating'))
                            ->formatStateUsing(fn (?int $state, ReviewRiskAlert $record): string => $state === null
                                ? '-'
                                : "{$state}/{$record->review?->rating_max}"),
                        TextEntry::make('review.reviewed_at')
                            ->label(__('Received'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('review.review_text')
                            ->label(__('Review text'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make(__('Triage Assessment'))
                    ->schema([
                        TextEntry::make('biggest_risk')
                            ->label(__('Biggest risk'))
                            ->state(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::biggestRiskLabel(
                                $record->getBiggestRiskAttribute()
                            )),
                        TextEntry::make('composite_severity')
                            ->label(__('Severity'))
                            ->state(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::severityLabel(
                                $record->getCompositeSeverityAttribute()
                            ))
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::severityColor(
                                $record->getCompositeSeverityAttribute()
                            )),
                        TextEntry::make('next_step')
                            ->label(__('Recommended next step'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getRecommendedNextStepAttribute()),
                        TextEntry::make('evidence')
                            ->label(__('Why'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getEvidenceAttribute()),
                        TextEntry::make('risk_signals')
                            ->label(__('Risk signals'))
                            ->state(fn (ReviewRiskAlert $record): string => implode(', ', $record->getRiskSignalsAttribute()) ?: '-'),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                        TextEntry::make('detected_at')
                            ->label(__('Detected'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                    ])
                    ->columns(2),
            ]);
    }
}
