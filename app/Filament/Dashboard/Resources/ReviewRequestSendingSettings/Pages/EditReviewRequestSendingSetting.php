<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestEmailSender;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\Greplio\ReviewRequestSmsSender;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Throwable;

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

    /**
     * Step 32A — the test senders live inside the Email / SMS sections of the
     * form. These resolvers keep the same action names mountable from the page.
     */
    public function sendTestEmailAction(): Action
    {
        return ReviewRequestSendingSettingResource::sendTestEmailAction();
    }

    public function sendTestSmsAction(): Action
    {
        return ReviewRequestSendingSettingResource::sendTestSmsAction();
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

    /**
     * @param  array<string, mixed>  $data
     */
    public function sendTestEmail(array $data): void
    {
        /** @var ReviewRequestSendingSetting $setting */
        $setting = $this->record->refresh();
        $readiness = app(ReviewRequestSendingReadinessService::class)->checkEmailSetting($setting);

        if (! $readiness['is_ready']) {
            Notification::make()
                ->title(__('Test email failed: :reason', ['reason' => $readiness['errors'][0] ?? __('Email sender is not ready.')]))
                ->danger()
                ->send();

            return;
        }

        try {
            app(ReviewRequestEmailSender::class)->sendTest(
                setting: $setting,
                recipientEmail: (string) $data['recipient_email'],
                subject: filled($data['subject'] ?? null) ? (string) $data['subject'] : 'Greplio test email',
                message: filled($data['message'] ?? null) ? (string) $data['message'] : 'This is a test email from your Greplio review request settings.',
            );

            $this->record->update([
                'metadata' => [
                    ...($this->record->metadata ?? []),
                    'last_test_email_sent_at' => now()->toISOString(),
                ],
            ]);

            Notification::make()->title(__('Test email sent.'))->success()->send();
        } catch (Throwable $throwable) {
            Notification::make()
                ->title(__('Test email failed: :reason', ['reason' => str($throwable->getMessage())->limit(120)->toString()]))
                ->danger()
                ->send();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function sendTestSms(array $data): void
    {
        /** @var ReviewRequestSendingSetting $setting */
        $setting = $this->record->refresh();
        $readiness = app(ReviewRequestSendingReadinessService::class)->checkSmsSetting($setting);

        if (! $readiness['is_ready']) {
            Notification::make()
                ->title(__('Test SMS failed: :reason', ['reason' => $readiness['errors'][0] ?? __('SMS sender is not ready.')]))
                ->danger()
                ->send();

            return;
        }

        try {
            app(ReviewRequestSmsSender::class)->sendTest(
                setting: $setting,
                recipientPhone: (string) $data['recipient_phone'],
                message: filled($data['message'] ?? null) ? (string) $data['message'] : 'This is a test SMS from your Greplio review request settings.',
            );

            $this->record->update([
                'metadata' => [
                    ...($this->record->metadata ?? []),
                    'last_test_sms_sent_at' => now()->toISOString(),
                ],
            ]);

            Notification::make()->title(__('Test SMS sent.'))->success()->send();
        } catch (Throwable $throwable) {
            Notification::make()
                ->title(__('Test SMS failed: :reason', ['reason' => str($throwable->getMessage())->limit(120)->toString()]))
                ->danger()
                ->send();
        }
    }
}
