<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditReviewRequestSendingSetting extends EditRecord
{
    protected static string $resource = ReviewRequestSendingSettingResource::class;

    public function getTitle(): string
    {
        return __('Sending Settings');
    }

    public function getSubheading(): ?string
    {
        return __('Connect your email and SMS senders for review request campaigns.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ReviewRequestCampaignResource::getUrl() => __('Review Requests'),
            __('Sending Settings'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToReviewRequests')
                ->label(__('Back to Review Requests'))
                ->url(fn (): string => ReviewRequestCampaignResource::getUrl()),
        ];
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('Save Settings'));
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $acknowledged = (bool) ($data['compliance_acknowledged'] ?? false);
        unset($data['compliance_acknowledged']);

        if ($acknowledged && $record->compliance_acknowledged_at === null) {
            $data['compliance_acknowledged_at'] = now();
            $data['compliance_acknowledged_by_user_id'] = auth()->id();
        }

        $record->update($data);

        return $record;
    }
}
