<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers;

use App\Constants\ReviewRequestChannel;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class CampaignRecipientsRelationManager extends RelationManager
{
    protected static string $relationship = 'campaignRecipients';

    protected static ?string $title = 'Leads';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Leads'))
            ->description(__('Upload a CSV or add leads manually. Only selected eligible leads receive this campaign.'))
            ->recordTitle(fn (ReviewRequestCampaignRecipient $record): string => trim(($record->recipient->first_name ?? '').' '.($record->recipient->last_name ?? '')) ?: ($record->recipient->email ?? $record->recipient->phone ?? __('Lead')))
            ->columns([
                IconColumn::make('is_selected')
                    ->label(__('Selected'))
                    ->boolean(),
                TextColumn::make('recipient_name')
                    ->label(__('Name'))
                    ->state(fn (ReviewRequestCampaignRecipient $record): string => trim(($record->recipient->first_name ?? '').' '.($record->recipient->last_name ?? '')) ?: __('Unnamed lead'))
                    ->searchable(query: fn ($query, string $search) => $query->whereHas('recipient', fn ($recipientQuery) => $recipientQuery
                        ->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%"))),
                TextColumn::make('recipient.email')
                    ->label(__('Email'))
                    ->searchable(),
                TextColumn::make('recipient.phone')
                    ->label(__('Phone'))
                    ->searchable(),
                TextColumn::make('consent')
                    ->label(__('Consent'))
                    ->badge()
                    ->state(fn (ReviewRequestCampaignRecipient $record): string => $record->campaign->channel === ReviewRequestChannel::EMAIL
                        ? ($record->recipient->email_consent ? __('Email consent') : __('Missing email consent'))
                        : ($record->recipient->sms_consent ? __('SMS consent') : __('Missing SMS consent'))),
                TextColumn::make('eligibility')
                    ->label(__('Eligibility'))
                    ->badge()
                    ->state(fn (ReviewRequestCampaignRecipient $record): string => $this->eligibilityLabel($record)),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('recipient.last_sent_at')
                    ->label(__('Last sent'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('skip_reason')
                    ->label(__('Skip/failure reason'))
                    ->state(fn (ReviewRequestCampaignRecipient $record): ?string => $record->skip_reason ?: $record->failure_reason)
                    ->wrap()
                    ->toggleable(),
            ])
            ->headerActions([
                Action::make('downloadSampleCsv')
                    ->label(__('Download Sample CSV'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                        'review-request-leads-sample.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
                Action::make('uploadCsv')
                    ->label(__('Upload CSV'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->modalHeading(__('Upload Leads CSV'))
                    ->schema([
                        FileUpload::make('csv_file')
                            ->label(__('CSV file'))
                            ->disk('local')
                            ->directory('review-request-imports')
                            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                            ->helperText(__('Upload a CSV with first_name,last_name,email,phone,email_consent,sms_consent,channel_preference.')),
                        Textarea::make('csv_content')
                            ->label(__('Paste CSV content'))
                            ->helperText(__('Fallback for copied CSV content. The file upload above is preferred.'))
                            ->rows(8),
                    ])
                    ->action(fn (array $data) => $this->importLeads($data)),
                Action::make('addLead')
                    ->label(__('Add Lead Manually'))
                    ->icon('heroicon-o-user-plus')
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->action(function (array $data): void {
                        app(ReviewRequestCampaignService::class)->addRecipient($this->ownerRecord, $data);
                        Notification::make()->title(__('Lead added to campaign'))->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('include')
                    ->label(__('Include'))
                    ->icon('heroicon-o-check-circle')
                    ->visible(fn (ReviewRequestCampaignRecipient $record): bool => ! $record->is_selected)
                    ->action(fn (ReviewRequestCampaignRecipient $record) => $this->setSelected($record, true)),
                Action::make('exclude')
                    ->label(__('Exclude'))
                    ->icon('heroicon-o-x-circle')
                    ->visible(fn (ReviewRequestCampaignRecipient $record): bool => $record->is_selected)
                    ->action(fn (ReviewRequestCampaignRecipient $record) => $this->setSelected($record, false)),
                Action::make('editLead')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->fillForm(fn (ReviewRequestCampaignRecipient $record): array => [
                        'first_name' => $record->recipient->first_name,
                        'last_name' => $record->recipient->last_name,
                        'email' => $record->recipient->email,
                        'phone' => $record->recipient->phone,
                        'email_consent' => $record->recipient->email_consent,
                        'sms_consent' => $record->recipient->sms_consent,
                        'channel_preference' => $record->recipient->channel_preference,
                    ])
                    ->action(function (ReviewRequestCampaignRecipient $record, array $data): void {
                        $record->recipient->update($data);
                        Notification::make()->title(__('Lead updated'))->success()->send();
                    }),
                DeleteAction::make()
                    ->label(__('Remove'))
                    ->modalHeading(__('Remove lead from campaign')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('Remove selected leads')),
                ]),
            ])
            ->emptyStateHeading(__('Add leads'))
            ->emptyStateDescription(__('Upload a CSV or add leads manually. Only include people who gave permission to receive review requests.'))
            ->emptyStateActions([
                Action::make('uploadCsvEmpty')
                    ->label(__('Upload CSV'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->schema([
                        FileUpload::make('csv_file')
                            ->label(__('CSV file'))
                            ->disk('local')
                            ->directory('review-request-imports')
                            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel']),
                        Textarea::make('csv_content')
                            ->label(__('Paste CSV content'))
                            ->rows(8),
                    ])
                    ->action(fn (array $data) => $this->importLeads($data)),
                Action::make('addLeadEmpty')
                    ->label(__('Add Lead Manually'))
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->action(function (array $data): void {
                        app(ReviewRequestCampaignService::class)->addRecipient($this->ownerRecord, $data);
                        Notification::make()->title(__('Lead added to campaign'))->success()->send();
                    }),
                Action::make('downloadSampleCsvEmpty')
                    ->label(__('Download Sample CSV'))
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                        'review-request-leads-sample.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
            ]);
    }

    public static function canViewForRecord(Model|ReviewRequestCampaign $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->tenant_id === Filament::getTenant()->id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importLeads(array $data): void
    {
        $csvContent = $this->csvContent($data);

        if (! filled($csvContent)) {
            Notification::make()->title(__('Choose a CSV file or paste CSV content.'))->danger()->send();

            return;
        }

        $summary = app(ReviewRequestRecipientImportService::class)->import($this->ownerRecord->tenant, $this->ownerRecord->location, $csvContent);
        $this->ownerRecord->location->reviewRequestRecipients()
            ->whereDoesntHave('campaignRecipients', fn ($query) => $query->where('campaign_id', $this->ownerRecord->id))
            ->get()
            ->each(fn ($recipient) => app(ReviewRequestCampaignService::class)->attachRecipient($this->ownerRecord, $recipient));

        Notification::make()
            ->title(__('Imported :imported of :total leads', [
                'imported' => $summary['imported_rows'],
                'total' => $summary['total_rows'],
            ]))
            ->body(__('Skipped: :skipped. Duplicates: :duplicates. Invalid: :invalid.', [
                'skipped' => $summary['skipped_rows'],
                'duplicates' => $summary['duplicate_rows'],
                'invalid' => $summary['invalid_rows'],
            ]))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function csvContent(array $data): string
    {
        $file = $data['csv_file'] ?? null;
        $path = is_array($file) ? reset($file) : $file;

        if (filled($path) && Storage::disk('local')->exists((string) $path)) {
            return Storage::disk('local')->get((string) $path);
        }

        return (string) ($data['csv_content'] ?? '');
    }

    private function setSelected(ReviewRequestCampaignRecipient $record, bool $selected): void
    {
        $record->update([
            'is_selected' => $selected,
            'excluded_at' => $selected ? null : now(),
            'excluded_reason' => $selected ? null : 'Excluded by user.',
        ]);

        app(ReviewRequestCampaignService::class)->validateReadiness($this->ownerRecord);
        Notification::make()->title($selected ? __('Lead included') : __('Lead excluded'))->success()->send();
    }

    private function eligibilityLabel(ReviewRequestCampaignRecipient $record): string
    {
        if (! $record->is_selected) {
            return __('Excluded');
        }

        if ($record->recipient->opted_out_at !== null) {
            return __('Opted out');
        }

        if ($record->campaign->channel === ReviewRequestChannel::EMAIL) {
            return filled($record->recipient->email) && $record->recipient->email_consent
                ? __('Eligible')
                : __('Not eligible');
        }

        return filled($record->recipient->phone_normalized) && $record->recipient->sms_consent
            ? __('Eligible')
            : __('Not eligible');
    }
}
