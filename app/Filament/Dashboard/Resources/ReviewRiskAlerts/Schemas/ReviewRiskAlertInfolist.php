<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Models\ReviewRiskAlert;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReviewRiskAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Risk Details'))
                    ->schema([
                        ViewEntry::make('risk_details')
                            ->label(__('Review triage details'))
                            ->view('filament.dashboard.review-risk-alerts.details')
                            ->viewData(fn (ReviewRiskAlert $record): array => ReviewRiskAlertResource::detailViewData(
                                $record->loadMissing([
                                    'location',
                                    'review.riskAlerts',
                                    'review.latestReportabilityAnalysis',
                                    'review.replyDrafts',
                                ]),
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
