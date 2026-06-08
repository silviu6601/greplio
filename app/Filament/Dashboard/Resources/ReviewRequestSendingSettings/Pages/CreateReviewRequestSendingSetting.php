<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestSendingSetting extends CreateRecord
{
    protected static string $resource = ReviewRequestSendingSettingResource::class;

    protected static bool $canCreateAnother = false;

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

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(__('Save Settings'));
    }

    protected function handleRecordCreation(array $data): Model
    {
        $acknowledged = (bool) ($data['compliance_acknowledged'] ?? false);
        unset($data['compliance_acknowledged']);

        return static::getModel()::query()->create([
            ...$data,
            'tenant_id' => Filament::getTenant()->id,
            'compliance_acknowledged_at' => $acknowledged ? now() : null,
            'compliance_acknowledged_by_user_id' => $acknowledged ? auth()->id() : null,
        ]);
    }
}
