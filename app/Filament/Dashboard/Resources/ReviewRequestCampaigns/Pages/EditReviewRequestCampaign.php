<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditReviewRequestCampaign extends EditRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addRecipient')
                ->label(__('Add Contact Manually'))
                ->icon('heroicon-o-user-plus')
                ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                ->action(fn (array $data) => app(ReviewRequestCampaignService::class)->addRecipient($this->record, $data)),
            Action::make('importCsv')
                ->label(__('Upload CSV'))
                ->icon('heroicon-o-arrow-up-tray')
                ->modalHeading(__('Import Contacts'))
                ->schema([
                    Textarea::make('csv_content')
                        ->label(__('Paste CSV content'))
                        ->helperText(__('Use CSV upload when you have many contacts. Only upload contacts who gave permission to receive review requests.'))
                        ->required()
                        ->rows(10),
                ])
                ->action(function (array $data): void {
                    $summary = app(ReviewRequestRecipientImportService::class)->import($this->record->tenant, $this->record->location, (string) $data['csv_content']);
                    $this->record->location->reviewRequestRecipients()->whereDoesntHave('campaignRecipients', fn ($query) => $query->where('campaign_id', $this->record->id))->get()
                        ->each(fn ($recipient) => app(ReviewRequestCampaignService::class)->attachRecipient($this->record, $recipient));
                    Notification::make()->title(__('Imported :count recipients', ['count' => $summary['imported_rows']]))->success()->send();
                }),
            Action::make('downloadSampleCsv')
                ->label(__('Download Sample CSV'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(
                    fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                    'review-request-recipients-sample.csv',
                    ['Content-Type' => 'text/csv'],
                )),
            Action::make('preview')
                ->label(__('Preview Messages'))
                ->icon('heroicon-o-eye')
                ->modalHeading(__('Preview Messages'))
                ->modalContent(fn () => view('filament.dashboard.review-request-preview', [
                    'messages' => app(ReviewRequestCampaignService::class)->preview($this->record),
                ])),
            Action::make('send')
                ->label(__('Send Now'))
                ->icon('heroicon-o-paper-airplane')
                ->requiresConfirmation()
                ->disabled(fn (): bool => ! app(ReviewRequestCampaignService::class)->validateReadiness($this->record)['is_ready'])
                ->visible(fn (): bool => $this->record->status === ReviewRequestCampaignStatus::READY)
                ->action(fn () => app(ReviewRequestCampaignService::class)->sendCampaign($this->record, auth()->user())),
            Action::make('schedule')
                ->label(__('Schedule'))
                ->icon('heroicon-o-calendar-days')
                ->disabled(fn (): bool => ! app(ReviewRequestCampaignService::class)->validateReadiness($this->record)['is_ready'])
                ->visible(fn (): bool => $this->record->status === ReviewRequestCampaignStatus::READY)
                ->schema([
                    DateTimePicker::make('scheduled_at')
                        ->label(__('Scheduled date and time'))
                        ->helperText(__('Choose a future time to send this campaign.'))
                        ->required()
                        ->after(now()),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'scheduled_at' => $data['scheduled_at'],
                    ]);

                    Notification::make()
                        ->title(__('Campaign scheduled'))
                        ->success()
                        ->send();
                }),
            Action::make('reviewSendingSettings')
                ->label(__('Settings'))
                ->icon('heroicon-o-cog-6-tooth')
                ->url(fn (): string => $this->settingsUrl()),
            DeleteAction::make()->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY], true)),
        ];
    }

    private function settingsUrl(): string
    {
        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();

        if ($setting === null) {
            return ReviewRequestSendingSettingResource::getUrl('create');
        }

        return ReviewRequestSendingSettingResource::getUrl('edit', ['record' => $setting]);
    }
}
