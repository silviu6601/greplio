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
                Section::make(__('Manager Command Center'))
                    ->schema([
                        TextEntry::make('playbook_urgency')
                            ->label(__('Urgency'))
                            ->state(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::urgencyLabel($record->getUrgencyAttribute()))
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::urgencyColor($record->getUrgencyAttribute())),
                        TextEntry::make('playbook_confidence')
                            ->label(__('Confidence'))
                            ->state(fn (ReviewRiskAlert $record): string => ucfirst($record->getConfidenceAttribute()))
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => ReviewRiskAlertResource::confidenceColor($record->getConfidenceAttribute())),
                        TextEntry::make('playbook_team')
                            ->label(__('Assigned team'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerPlaybookAttribute()['assigned_team_hint'] ?? '-'),
                        TextEntry::make('playbook_sla')
                            ->label(__('SLA'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerPlaybookAttribute()['sla'] ?? '-'),
                        TextEntry::make('playbook_what')
                            ->label(__('What happened'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerPlaybookAttribute()['what_happened'] ?? '-')
                            ->columnSpanFull(),
                        TextEntry::make('playbook_why')
                            ->label(__('Why it matters'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerPlaybookAttribute()['why_it_matters'] ?? '-')
                            ->columnSpanFull(),
                        TextEntry::make('playbook_steps')
                            ->label(__('Immediate next steps'))
                            ->state(fn (ReviewRiskAlert $record): string => implode("\n", $record->getManagerPlaybookAttribute()['immediate_next_steps'] ?? []) ?: '-')
                            ->columnSpanFull(),
                        TextEntry::make('playbook_evidence')
                            ->label(__('Evidence to collect'))
                            ->state(fn (ReviewRiskAlert $record): string => implode("\n", $record->getManagerPlaybookAttribute()['evidence_to_collect'] ?? []) ?: '-')
                            ->columnSpanFull(),
                        TextEntry::make('playbook_reply_guidance')
                            ->label(__('Public reply guidance'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerPlaybookAttribute()['public_reply_guidance'] ?? '-')
                            ->columnSpanFull(),
                        TextEntry::make('playbook_do_not')
                            ->label(__('Do not do'))
                            ->state(fn (ReviewRiskAlert $record): string => implode("\n", $record->getManagerPlaybookAttribute()['do_not_do'] ?? []) ?: '-')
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
