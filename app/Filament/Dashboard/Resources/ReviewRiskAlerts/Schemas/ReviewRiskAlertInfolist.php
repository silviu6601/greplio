<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas;

use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOriginalUrlService;
use Filament\Infolists\Components\Actions\Action as InfolistAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ReviewRiskAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // ─── Customer Review ──────────────────────────────
                Section::make(__('Customer Review'))
                    ->schema([
                        TextEntry::make('review.rating')
                            ->label(__('Rating'))
                            ->formatStateUsing(fn (?int $state, ReviewRiskAlert $record): string => $state === null
                                ? '-'
                                : "{$state}/{$record->review?->rating_max}")
                            ->badge()
                            ->color(fn (?int $state): string => match (true) {
                                $state <= 1 => 'danger',
                                $state === 2 => 'warning',
                                $state === 3 => 'warning',
                                default => 'success',
                            }),
                        TextEntry::make('review.reviewer_name')
                            ->label(__('Reviewer'))
                            ->placeholder('-'),
                        TextEntry::make('review.reviewed_at')
                            ->label(__('Received'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('location.name')
                            ->label(__('Location'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->location?->name ?? '-')
                            ->placeholder('-'),
                        TextEntry::make('location.locality')
                            ->label(__('City'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->location?->city ?? '-')
                            ->placeholder('-'),
                        TextEntry::make('review.review_text')
                            ->label(__('Review text'))
                            ->state(fn (ReviewRiskAlert $record): string => filled($record->review?->review_text)
                                ? (string) $record->review->review_text
                                : __('Rating-only review with no written text.'))
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(
                                '<div class=\"rounded-lg bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10\">'
                                .nl2br(e($state))
                                .'</div>'
                            ))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('owner_reply')
                            ->label(__('Existing public reply'))
                            ->state(fn (ReviewRiskAlert $record): ?string => $record->review?->owner_answer ?? $record->review?->owner_reply_text)
                            ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString(
                                '<div class=\"rounded-lg bg-green-50 px-4 py-3 text-sm leading-6 text-green-950 ring-1 ring-green-950/10 dark:bg-green-400/10 dark:text-green-400 dark:ring-green-400/20\">'
                                .nl2br(e((string) $state))
                                .'</div>'
                            ))
                            ->visible(fn (?string $state): bool => filled($state))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
                // ─── Suggested Public Reply ───────────────────────
                Section::make(__('Suggested Public Reply'))
                    ->schema([
                        TextEntry::make('public_reply_guidance')
                            ->label(__('Reply guidance'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getPublicReplyGuidanceAttribute())
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(
                                '<div class=\"rounded-lg bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950 ring-1 ring-blue-950/10 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/20\">'
                                .nl2br(e($state))
                                .'</div>'
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->collapsed(false),
                // ─── Manager Brief ────────────────────────────────
                Section::make(__('Manager Brief'))
                    ->schema([
                        TextEntry::make('priority_display')
                            ->label(__('Priority'))
                            ->state(fn (ReviewRiskAlert $record): string => ucfirst($record->getCompositeSeverityAttribute()))
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => match ($record->getCompositeSeverityAttribute()) {
                                'critical' => 'danger',
                                'high' => 'danger',
                                'medium' => 'warning',
                                'low' => 'success',
                                default => 'gray',
                            }),
                        TextEntry::make('urgency_display')
                            ->label(__('Urgency / SLA'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getDueLabelAttribute()),
                        TextEntry::make('playbook_team')
                            ->label(__('Assigned team'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getAssignedTeamLabelAttribute()),
                        TextEntry::make('confidence_display')
                            ->label(__('Confidence'))
                            ->state(fn (ReviewRiskAlert $record): string => ucfirst($record->getConfidenceAttribute()))
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => match ($record->getConfidenceAttribute()) {
                                'high' => 'success',
                                'medium' => 'warning',
                                'low' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('risk_type_display')
                            ->label(__('Risk type'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getBiggestRiskAttribute()),
                        TextEntry::make('cluster_display')
                            ->label(__('Cluster'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getIncidentClusterNameAttribute() ?? '-'),
                        TextEntry::make('triage_source_display')
                            ->label(__('Source'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getTriageQualityLabelAttribute())
                            ->badge()
                            ->color(fn (ReviewRiskAlert $record): string => match ($record->getTriageQualityLabelAttribute()) {
                                'AI guidance' => 'success',
                                'Fallback guidance' => 'warning',
                                default => 'gray',
                            }),
                    ])
                    ->columns(2),
                // ─── Recommended Action Plan ──────────────────────
                Section::make(__('Recommended Action Plan'))
                    ->schema([
                        TextEntry::make('playbook_what')
                            ->label(__('What happened'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerSummaryAttribute())
                            ->columnSpanFull(),
                        TextEntry::make('playbook_why')
                            ->label(__('Why it matters'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getBusinessImpactAttribute())
                            ->columnSpanFull(),
                        TextEntry::make('owner_action_display')
                            ->label(__('Owner action'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getOwnerActionLabelAttribute()),
                        TextEntry::make('steps_display')
                            ->label(__('Immediate next steps'))
                            ->state(fn (ReviewRiskAlert $record): HtmlString => self::bulletList($record->getInternalNextStepsAttribute()))
                            ->columnSpanFull(),
                        TextEntry::make('playbook_evidence')
                            ->label(__('Evidence to collect'))
                            ->state(fn (ReviewRiskAlert $record): HtmlString => self::bulletList($record->getEvidenceToCollectAttribute()))
                            ->columnSpanFull(),
                        TextEntry::make('playbook_do_not')
                            ->label(__('Do not do'))
                            ->state(fn (ReviewRiskAlert $record): HtmlString => self::bulletList($record->getAvoidDoingAttribute()))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                // ─── Status ───────────────────────────────────────
                Section::make(__('Status'))
                    ->schema([
                        TextEntry::make('alert_status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => match ($state) {
                                ReviewRiskAlertStatus::OPEN => __('Open'),
                                ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
                                ReviewRiskAlertStatus::DISMISSED => __('Dismissed'),
                                default => __(str($state)->headline()->toString()),
                            })
                            ->color(fn (string $state): string => match ($state) {
                                ReviewRiskAlertStatus::OPEN => 'warning',
                                ReviewRiskAlertStatus::RESOLVED => 'success',
                                ReviewRiskAlertStatus::DISMISSED => 'gray',
                                default => 'info',
                            }),
                        TextEntry::make('detected_at')
                            ->label(__('Detected'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('risk_signals')
                            ->label(__('Risk signals'))
                            ->state(fn (ReviewRiskAlert $record): string => implode(', ', $record->getRiskSignalsAttribute()) ?: '-')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                // ─── Quick Actions ────────────────────────────────
                Section::make(__('Quick Actions'))
                    ->schema([
                        InfolistAction::make('openOriginalReview')
                            ->label(__('Open original review'))
                            ->icon('heroicon-o-arrow-top-right-on-square')
                            ->url(fn (ReviewRiskAlert $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                            ->openUrlInNewTab()
                            ->extraAttributes(['rel' => 'noopener noreferrer'])
                            ->visible(fn (ReviewRiskAlert $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
                        InfolistAction::make('viewInReviews')
                            ->label(__('Reviews & A.I. Replies'))
                            ->icon('heroicon-o-chat-bubble-left-right')
                            ->url(fn (ReviewRiskAlert $record): string => ReviewResource::getUrl('view', ['record' => $record->review_id]))
                            ->visible(fn (ReviewRiskAlert $record): bool => $record->review_id !== null),
                        InfolistAction::make('copyReplyGuidance')
                            ->label(__('Copy reply guidance'))
                            ->icon('heroicon-o-clipboard-document')
                            ->color('gray')
                            ->action(function (ReviewRiskAlert $record): void {
                                $draft = $record->review?->replyDrafts()
                                    ->where('status', 'pending_review')
                                    ->latest()
                                    ->first();
                                $text = $draft?->getAttribute('content')
                                    ?? $draft?->getAttribute('reply_text')
                                    ?? $draft?->getAttribute('body')
                                    ?? $record->getPublicReplyGuidanceAttribute();
                                Notification::make()
                                    ->title(__('Reply guidance ready to copy'))
                                    ->body(new HtmlString('<pre class=\"text-xs whitespace-pre-wrap max-h-32 overflow-y-auto\">'.e($text).'</pre>'))
                                    ->success()
                                    ->persistent()
                                    ->send();
                            }),
                        InfolistAction::make('copyActionPlan')
                            ->label(__('Copy action plan'))
                            ->icon('heroicon-o-clipboard-document-list')
                            ->color('gray')
                            ->action(function (ReviewRiskAlert $record): void {
                                $lines = [];
                                $lines[] = 'Owner action: '.$record->getOwnerActionLabelAttribute();
                                $lines[] = '';
                                $lines[] = 'Next steps:';
                                foreach ($record->getInternalNextStepsAttribute() as $s) {
                                    $lines[] = '- '.$s;
                                }
                                $evidence = $record->getEvidenceToCollectAttribute();
                                if ($evidence !== []) {
                                    $lines[] = '';
                                    $lines[] = 'Evidence to collect:';
                                    foreach ($evidence as $e) {
                                        $lines[] = '- '.$e;
                                    }
                                }
                                $avoid = $record->getAvoidDoingAttribute();
                                if ($avoid !== []) {
                                    $lines[] = '';
                                    $lines[] = 'Do not:';
                                    foreach ($avoid as $a) {
                                        $lines[] = '- '.$a;
                                    }
                                }
                                Notification::make()
                                    ->title(__('Action plan ready to copy'))
                                    ->body(new HtmlString('<pre class=\"text-xs whitespace-pre-wrap max-h-48 overflow-y-auto\">'.e(implode("\n", $lines)).'</pre>'))
                                    ->success()
                                    ->persistent()
                                    ->send();
                            }),
                        InfolistAction::make('markResolved')
                            ->label(__('Mark resolved'))
                            ->icon('heroicon-o-check-circle')
                            ->color('success')
                            ->action(function (ReviewRiskAlert $record): void {
                                ReviewRiskAlert::query()
                                    ->where('tenant_id', $record->tenant_id)
                                    ->where('review_id', $record->review_id)
                                    ->where('status', ReviewRiskAlertStatus::OPEN)
                                    ->update([
                                        'status' => ReviewRiskAlertStatus::RESOLVED,
                                        'resolved_at' => now(),
                                    ]);
                                Notification::make()->title(__('Risk alert resolved.'))->success()->send();
                            }),
                        InfolistAction::make('dismiss')
                            ->label(__('Dismiss'))
                            ->icon('heroicon-o-x-circle')
                            ->color('gray')
                            ->action(function (ReviewRiskAlert $record): void {
                                ReviewRiskAlert::query()
                                    ->where('tenant_id', $record->tenant_id)
                                    ->where('review_id', $record->review_id)
                                    ->where('status', ReviewRiskAlertStatus::OPEN)
                                    ->update([
                                        'status' => ReviewRiskAlertStatus::DISMISSED,
                                        'resolved_at' => now(),
                                    ]);
                                Notification::make()->title(__('Risk alert dismissed.'))->success()->send();
                            }),
                    ]),
            ]);
    }

    private static function bulletList(array $items): HtmlString
    {
        if ($items === []) {
            return new HtmlString('<span class=\"text-sm text-gray-400\">-</span>');
        }

        $html = collect($items)
            ->map(fn (string $item): string => '<li class=\"text-sm text-gray-700 dark:text-gray-300\">'.e($item).'</li>')
            ->implode('');

        return new HtmlString('<ul class=\"list-disc pl-5 space-y-1\">'.$html.'</ul>');
    }
}
