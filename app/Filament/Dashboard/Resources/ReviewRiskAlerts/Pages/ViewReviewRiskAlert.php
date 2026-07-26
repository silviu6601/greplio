<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOriginalUrlService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\HtmlString;

class ViewReviewRiskAlert extends ViewRecord
{
    protected static string $resource = ReviewRiskAlertResource::class;

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();

        return [
            Action::make('openOriginalReview')
                ->label(__('Open original review'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer'])
                ->visible(fn (): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
            Action::make('viewInReviews')
                ->label(__('Reviews & A.I. Replies'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->url(fn (): string => ReviewResource::getUrl('view', ['record' => $record->review_id]))
                ->visible(fn (): bool => $record->review_id !== null),
            Action::make('copyReplyGuidance')
                ->label(__('Copy reply guidance'))
                ->icon('heroicon-o-clipboard-document')
                ->color('gray')
                ->action(function () use ($record): void {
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
            Action::make('copyActionPlan')
                ->label(__('Copy action plan'))
                ->icon('heroicon-o-clipboard-document-list')
                ->color('gray')
                ->action(function () use ($record): void {
                    $lines = [];
                    $lines[] = 'Owner action: '.$record->getOwnerActionLabelAttribute();
                    $lines[] = '';
                    $lines[] = 'Next steps:';
                    foreach ($record->getInternalNextStepsAttribute() as $s) {
                        $lines[] = '- '.$s;
                    }
                    $lines[] = '';
                    $evidence = $record->getEvidenceToCollectAttribute();
                    if ($evidence !== []) {
                        $lines[] = 'Evidence to collect:';
                        foreach ($evidence as $e) {
                            $lines[] = '- '.$e;
                        }
                        $lines[] = '';
                    }
                    $avoid = $record->getAvoidDoingAttribute();
                    if ($avoid !== []) {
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
            Action::make('markResolved')
                ->label(__('Mark resolved'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->action(function () use ($record): void {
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
            Action::make('dismiss')
                ->label(__('Dismiss'))
                ->icon('heroicon-o-x-circle')
                ->color('gray')
                ->action(function () use ($record): void {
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
        ];
    }
}
