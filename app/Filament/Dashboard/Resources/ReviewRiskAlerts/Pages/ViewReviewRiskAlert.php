<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Models\ReviewRiskAlert;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;

class ViewReviewRiskAlert extends ViewRecord
{
    protected static string $resource = ReviewRiskAlertResource::class;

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
