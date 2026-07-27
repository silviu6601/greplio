<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas;

use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOriginalUrlService;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ReviewRiskAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // ─── 1. Customer Review ───────────────────────────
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
                                '<div class="rounded-lg bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10">'
                                .nl2br(e($state))
                                .'</div>'
                            ))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('owner_reply')
                            ->label(__('Existing public reply'))
                            ->state(fn (ReviewRiskAlert $record): ?string => $record->review?->owner_answer ?? $record->review?->owner_reply_text)
                            ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString(
                                '<div class="rounded-lg bg-green-50 px-4 py-3 text-sm leading-6 text-green-950 ring-1 ring-green-950/10 dark:bg-green-400/10 dark:text-green-400 dark:ring-green-400/20">'
                                .self::safeLineBreaks((string) $state)
                                .'</div>'
                            ))
                            ->visible(fn (?string $state): bool => filled($state))
                            ->columnSpanFull(),
                    ])
                    ->columns(['md' => 2, 'xl' => 5]),
                // ─── 2. Suggested Public Reply ─────────────────────
                Section::make(__('Suggested Public Reply'))
                    ->schema([
                        TextEntry::make('suggested_reply_display')
                            ->label(__('Suggested public reply'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getSuggestedReplyDisplayAttribute())
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(
                                '<div class="rounded-lg bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950 ring-1 ring-blue-950/10 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/20">'
                                .nl2br(e($state))
                                .'</div>'
                            ))
                            ->visible(fn (ReviewRiskAlert $record): bool => $record->getHasSuggestedReplyAttribute())
                            ->columnSpanFull(),
                        ViewEntry::make('inline_copy_reply')
                            ->hiddenLabel()
                            ->view('filament.dashboard.resources.review-risk-alerts.inline-copy-reply')
                            ->viewData(fn (ReviewRiskAlert $record): array => [
                                'copyLabel' => $record->getCopyReplyLabelAttribute(),
                                'copyText' => $record->getCopyReplyTextAttribute(),
                                'reviewsUrl' => $record->review_id !== null
                                    ? ReviewResource::getUrl('view', ['record' => $record->review_id])
                                    : null,
                            ])
                            ->visible(fn (ReviewRiskAlert $record): bool => $record->getHasSuggestedReplyAttribute())
                            ->columnSpanFull(),
                        ViewEntry::make('empty_suggested_reply')
                            ->hiddenLabel()
                            ->view('filament.dashboard.resources.review-risk-alerts.empty-suggested-reply')
                            ->viewData(fn (ReviewRiskAlert $record): array => [
                                'reviewsUrl' => $record->review_id !== null
                                    ? ReviewResource::getUrl('view', ['record' => $record->review_id])
                                    : null,
                            ])
                            ->visible(fn (ReviewRiskAlert $record): bool => ! $record->getHasSuggestedReplyAttribute())
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->collapsed(false),
                // ─── 3. Manager Brief ──────────────────────────────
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
                    ->columns(['md' => 2, 'xl' => 4]),
                // ─── 4. Recommended Action Plan ────────────────────
                Section::make(__('Recommended Action Plan'))
                    ->schema([
                        TextEntry::make('playbook_what')
                            ->label(__('What happened'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getManagerSummaryAttribute()),
                        TextEntry::make('playbook_why')
                            ->label(__('Why it matters'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getBusinessImpactAttribute()),
                        TextEntry::make('owner_action_display')
                            ->label(__('Owner action'))
                            ->state(fn (ReviewRiskAlert $record): string => $record->getOwnerActionLabelAttribute())
                            ->columnSpanFull(),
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
                    ->columns(['md' => 2]),
                // ─── 5. Status / Audit ─────────────────────────────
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
                    ->columns(['md' => 3]),
                // ─── 6. Quick Actions ──────────────────────────────
                Section::make(__('Quick Actions'))
                    ->schema([
                        ViewEntry::make('quick_actions')
                            ->hiddenLabel()
                            ->view('filament.dashboard.resources.review-risk-alerts.quick-actions')
                            ->viewData(fn (ReviewRiskAlert $record): array => [
                                'openReviewUrl' => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)
                                    ? app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review)
                                    : null,
                                'reviewsUrl' => $record->review_id !== null
                                    ? ReviewResource::getUrl('view', ['record' => $record->review_id])
                                    : null,
                                'copyReplyLabel' => $record->getCopyReplyLabelAttribute(),
                                'copyReplyText' => $record->getCopyReplyTextAttribute(),
                                'copyActionPlanText' => $record->getCopyActionPlanTextAttribute(),
                                'canResolve' => $record->status === ReviewRiskAlertStatus::OPEN,
                                'canDismiss' => $record->status === ReviewRiskAlertStatus::OPEN,
                            ]),
                    ])
                    ->columns(1),
            ]);
    }

    /**
     * Convert raw <br> tags and HTML entities to readable text with line breaks.
     */
    public static function safeLineBreaks(string $text): string
    {
        // Decode HTML entities (&#039; -> ', &lt;br&gt; -> <br>, etc.)
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Convert <br> variants to newlines
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);

        // Strip any remaining HTML tags
        $text = strip_tags($text);

        // Normalise whitespace: collapse multiple blank lines to at most 2
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return nl2br(e(trim($text)), false);
    }

    private static function bulletList(array $items): HtmlString
    {
        if ($items === []) {
            return new HtmlString('<span class="text-sm text-gray-400">-</span>');
        }

        $html = collect($items)
            ->map(fn (string $item): string => '<li class="text-sm text-gray-700 dark:text-gray-300">'.e($item).'</li>')
            ->implode('');

        return new HtmlString('<ul class="list-disc pl-5 space-y-1">'.$html.'</ul>');
    }
}
