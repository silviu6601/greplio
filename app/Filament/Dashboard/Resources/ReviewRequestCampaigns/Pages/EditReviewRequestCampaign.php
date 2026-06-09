<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Storage;

class EditReviewRequestCampaign extends EditRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('saveHeader')
                ->label(__('Save'))
                ->icon('heroicon-o-check')
                ->action(fn (): mixed => $this->save()),
            Action::make('preview')
                ->label(__('Preview'))
                ->icon('heroicon-o-eye')
                ->modalHeading(__('Preview Messages'))
                ->modalContent(fn () => view('filament.dashboard.review-request-preview', [
                    'messages' => app(ReviewRequestCampaignService::class)->preview($this->record),
                ])),
            Action::make('send')
                ->label(__('Send Now'))
                ->icon('heroicon-o-paper-airplane')
                ->requiresConfirmation()
                ->disabled(fn (): bool => ! ReviewRequestCampaignResource::readiness($this->record)['is_ready'])
                ->tooltip(fn (): ?string => ReviewRequestCampaignResource::readiness($this->record)['is_ready']
                    ? null
                    : (ReviewRequestCampaignResource::readiness($this->record)['errors'][0] ?? __('Sending is not ready yet')))
                ->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::FAILED], true))
                ->action(function (): void {
                    if ($this->record->status === ReviewRequestCampaignStatus::DRAFT) {
                        $this->record->update(['status' => ReviewRequestCampaignStatus::READY]);
                    }

                    app(ReviewRequestCampaignService::class)->sendCampaign($this->record, auth()->user());
                }),
            Action::make('schedule')
                ->label(__('Schedule'))
                ->icon('heroicon-o-calendar-days')
                ->disabled(fn (): bool => ! ReviewRequestCampaignResource::readiness($this->record)['is_ready'])
                ->tooltip(fn (): ?string => ReviewRequestCampaignResource::readiness($this->record)['is_ready']
                    ? null
                    : (ReviewRequestCampaignResource::readiness($this->record)['errors'][0] ?? __('Sending is not ready yet')))
                ->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true))
                ->schema([
                    DateTimePicker::make('scheduled_at')
                        ->label(__('Scheduled date and time'))
                        ->helperText(__('Choose a future time to send this campaign.'))
                        ->required()
                        ->after(now()),
                    TextInput::make('scheduled_timezone')
                        ->label(__('Timezone'))
                        ->default(config('app.timezone'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'scheduled_at' => $data['scheduled_at'],
                        'scheduled_timezone' => $data['scheduled_timezone'] ?? config('app.timezone'),
                        'status' => ReviewRequestCampaignStatus::SCHEDULED,
                    ]);

                    Notification::make()
                        ->title(__('Campaign scheduled'))
                        ->success()
                        ->send();
                }),
            Action::make('cancelSchedule')
                ->label(__('Cancel schedule'))
                ->icon('heroicon-o-calendar')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record->status === ReviewRequestCampaignStatus::SCHEDULED)
                ->action(function (): void {
                    $this->record->update([
                        'status' => ReviewRequestCampaignStatus::READY,
                        'scheduled_at' => null,
                        'scheduled_timezone' => null,
                    ]);
                }),
            Action::make('reviewSendingSettings')
                ->label(__('Settings'))
                ->icon('heroicon-o-cog-6-tooth')
                ->url(fn (): string => $this->settingsUrl()),
            ActionGroup::make([
                Action::make('addRecipient')
                    ->label(__('Add Lead Manually'))
                    ->icon('heroicon-o-user-plus')
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->action(function (array $data): void {
                        app(ReviewRequestCampaignService::class)->addRecipient($this->record, $data);
                        $this->record->refresh();
                    }),
                Action::make('importCsv')
                    ->label(__('Import Leads'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->modalHeading(__('Upload Leads CSV'))
                    ->schema([
                        FileUpload::make('csv_file')
                            ->label(__('CSV file'))
                            ->disk('local')
                            ->directory('review-request-imports')
                            ->storeFiles(false)
                            ->maxSize(5120)
                            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                            ->rules(['file', 'mimes:csv,txt', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel'])
                            ->helperText(__('Upload a CSV with lead contact and consent fields. Download the sample CSV for the exact headers.')),
                        Textarea::make('csv_content')
                            ->label(__('Advanced: paste CSV content'))
                            ->helperText(__('Fallback for copied CSV content. The file upload above is preferred.'))
                            ->rows(10),
                    ])
                    ->action(function (array $data): void {
                        $csvContent = $this->csvContent($data);

                        if (! filled($csvContent)) {
                            Notification::make()->title(__('Choose a CSV file or paste CSV content.'))->danger()->send();

                            return;
                        }

                        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                        $summary = app(ReviewRequestCampaignService::class)->importRecipients($this->record->refresh(), $csvContent);
                        $this->record->refresh();
                        Notification::make()
                            ->title(__('Imported :imported leads. Skipped :skipped rows.', [
                                'imported' => $summary['imported_rows'],
                                'skipped' => $summary['skipped_rows'],
                            ]))
                            ->body(__('Total rows: :total. Duplicates: :duplicates. Invalid: :invalid.', [
                                'total' => $summary['total_rows'],
                                'duplicates' => $summary['duplicate_rows'],
                                'invalid' => $summary['invalid_rows'],
                            ]))
                            ->success()
                            ->send();
                    }),
                Action::make('downloadSampleCsv')
                    ->label(__('Download Sample CSV'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                        'review-request-recipients-sample.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
                Action::make('exportLeads')
                    ->label(__('Export Campaign Leads'))
                    ->icon('heroicon-o-document-arrow-down')
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestLeadExportService::class)->forCampaign($this->record),
                        'review-request-campaign-leads.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
                Action::make('duplicate')
                    ->label(__('Duplicate'))
                    ->icon('heroicon-o-document-duplicate')
                    ->action(function (): void {
                        $copy = $this->record->replicate(['status', 'sent_count', 'skipped_count', 'failed_count', 'last_sent_at', 'scheduled_at', 'scheduled_timezone']);
                        $copy->name = $this->record->name.' copy';
                        $copy->status = ReviewRequestCampaignStatus::DRAFT;
                        $copy->save();

                        Notification::make()->title(__('Campaign duplicated'))->success()->send();
                    }),
                DeleteAction::make()
                    ->label(__('Delete Campaign'))
                    ->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::FAILED, ReviewRequestCampaignStatus::CANCELLED], true)),
            ])->label(__('More')),
        ];
    }

    public function getHeading(): string
    {
        return __('Build Campaign: :name', ['name' => $this->record->name]);
    }

    public function getSubheading(): ?string
    {
        return __(':channel campaign for :location', [
            'channel' => ucfirst((string) $this->record->channel),
            'location' => $this->record->location?->name ?? __('selected location'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ReviewRequestCampaignResource::getUrl() => __('Review Requests'),
            $this->record->name,
            __('Builder'),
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function csvContent(array $data): string
    {
        $file = $data['csv_file'] ?? null;
        $path = is_array($file) ? reset($file) : $file;

        if (is_object($path) && method_exists($path, 'getRealPath')) {
            $realPath = $path->getRealPath();

            if (is_string($realPath) && is_file($realPath)) {
                return (string) file_get_contents($realPath);
            }
        }

        if (filled($path) && Storage::disk('local')->exists((string) $path)) {
            return Storage::disk('local')->get((string) $path);
        }

        return (string) ($data['csv_content'] ?? '');
    }
}
