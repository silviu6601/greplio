<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Models\ReviewRiskAlert;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;

class ViewReviewRiskAlert extends ViewRecord
{
    protected static string $resource = ReviewRiskAlertResource::class;

    /**
     * Step 26B.1 — legacy alert detail links (old bookmarks, notifications) go
     * to the Customer Issues workflow while it owns the customer experience.
     * The legacy detail page stays available behind the rollback switch.
     */
    public function mount(int|string $record): void
    {
        /*
         * The record is resolved first so the page renders its tenant and
         * authorization normally; the customer-visible destination is then
         * Customer Issues instead of the legacy detail page. Filament aborts
         * with a 404 when a page renders without a resolved record, which is
         * why the redirect cannot short-circuit mount().
         */
        parent::mount($record);

        if (config('services.greplio.customer_issues.enabled', true)) {
            $this->redirect(CustomerIssueResource::getUrl('index'), navigate: false);
        }
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function defaultInfolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->inlineLabel($this->hasInlineLabels())
            ->record($this->getRecord());
    }

    public function markResolved(): void
    {
        $record = $this->getRecord();

        ReviewRiskAlert::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('review_id', $record->review_id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->update([
                'status' => ReviewRiskAlertStatus::RESOLVED,
                'resolved_at' => now(),
            ]);

        Notification::make()->title(__('Risk alert resolved.'))->success()->send();

        $this->getRecord()->refresh();
    }

    public function dismiss(): void
    {
        $record = $this->getRecord();

        ReviewRiskAlert::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('review_id', $record->review_id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->update([
                'status' => ReviewRiskAlertStatus::DISMISSED,
                'resolved_at' => now(),
            ]);

        Notification::make()->title(__('Risk alert dismissed.'))->success()->send();

        $this->getRecord()->refresh();
    }
}
