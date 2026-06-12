<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers;

use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Actions\HeaderActionsPosition;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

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
                    ->state(fn (ReviewRequestCampaignRecipient $record): string => $this->consentLabel($record))
                    ->color(fn (ReviewRequestCampaignRecipient $record): string => match ($this->consentLabel($record)) {
                        __('Consent recorded') => 'success',
                        __('Consent, date missing') => 'warning',
                        default => 'warning',
                    }),
                TextColumn::make('eligibility')
                    ->label(__('Eligibility'))
                    ->badge()
                    ->state(fn (ReviewRequestCampaignRecipient $record): string => $this->eligibilityLabel($record))
                    ->color(fn (ReviewRequestCampaignRecipient $record): string => $this->eligibilityColor($record)),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $this->statusLabel($state))
                    ->color(fn (?string $state): string => $this->statusColor($state)),
                TextColumn::make('recipient.last_sent_at')
                    ->label(__('Last sent'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('skip_reason')
                    ->label(__('Skip/failure reason'))
                    ->state(fn (ReviewRequestCampaignRecipient $record): ?string => $record->skip_reason ?: $record->failure_reason)
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Action::make('uploadCsv')
                    ->label(__('Import Leads'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->url(fn (): string => ReviewRequestCampaignResource::getUrl('import-leads', ['record' => $this->ownerRecord])),
                Action::make('addLead')
                    ->label(__('Add Lead'))
                    ->icon('heroicon-o-user-plus')
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->action(function (array $data): void {
                        $this->addLead($data);
                    }),
                ActionGroup::make([
                    Action::make('downloadSampleCsv')
                        ->label(__('Download Sample CSV'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->tooltip(__('Download the CSV format Greplio expects for review request leads.'))
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                            'review-request-leads-sample.csv',
                            ['Content-Type' => 'text/csv'],
                        )),
                    Action::make('pasteCsv')
                        ->label(__('Paste CSV Content'))
                        ->icon('heroicon-o-clipboard-document')
                        ->modalHeading(__('Paste CSV Content'))
                        ->schema([
                            Textarea::make('csv_content')
                                ->label(__('CSV content'))
                                ->helperText(__('Paste CSV rows here if file upload is restricted. Duplicates are skipped and existing leads are reused.'))
                                ->required()
                                ->rows(8),
                        ])
                        ->action(fn (array $data) => $this->importLeads($data)),
                    Action::make('exportLeads')
                        ->label(__('Export Campaign Leads'))
                        ->icon('heroicon-o-document-arrow-down')
                        ->tooltip(__('Download this campaign’s leads, eligibility, consent, and send status.'))
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestLeadExportService::class)->forCampaign($this->ownerRecord),
                            'review-request-campaign-leads.csv',
                            ['Content-Type' => 'text/csv'],
                        )),
                    Action::make('selectAllEligible')
                        ->label(__('Select All Eligible'))
                        ->icon('heroicon-o-check-circle')
                        ->tooltip(__('Select leads that have consent, a usable contact method, and have not opted out.'))
                        ->action(fn () => $this->selectEligibleLeads()),
                    Action::make('deselectAll')
                        ->label(__('Deselect All'))
                        ->icon('heroicon-o-x-circle')
                        ->action(fn () => $this->deselectAllLeads()),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-horizontal'),
            ], HeaderActionsPosition::Bottom)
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
                        'consent_source' => $record->recipient->consent_source,
                        'consented_at' => $record->recipient->consented_at,
                        'consent_note' => $record->recipient->consent_note,
                    ])
                    ->action(function (ReviewRequestCampaignRecipient $record, array $data): void {
                        try {
                            app(ReviewRequestCampaignService::class)->updateRecipientForCampaign($this->ownerRecord->refresh(), $record, $data);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->title($exception->validator->errors()->first() ?: __('Lead could not be updated.'))
                                ->danger()
                                ->send();

                            return;
                        }

                        $this->refreshCampaignState();
                        Notification::make()->title(__('Lead updated'))->success()->send();
                    }),
                DeleteAction::make()
                    ->label(__('Remove from campaign'))
                    ->modalHeading(__('Remove lead from campaign'))
                    ->after(fn (): mixed => $this->refreshCampaignState()),
                Action::make('deleteLead')
                    ->label(__('Delete lead'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete lead permanently?'))
                    ->modalDescription(__('This deletes the lead record and removes it from campaigns. This is only available when the lead has no sent review request history.'))
                    ->visible(fn (ReviewRequestCampaignRecipient $record): bool => ! $record->recipient->campaignRecipients()->whereNotNull('sent_at')->exists())
                    ->action(function (ReviewRequestCampaignRecipient $record): void {
                        $record->recipient->delete();
                        $this->refreshCampaignState();
                        Notification::make()->title(__('Lead deleted'))->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('excludeSelected')
                        ->label(__('Exclude selected from send'))
                        ->icon('heroicon-o-x-circle')
                        ->action(fn (Collection $records) => $this->setSelectedForRecords($records, false)),
                    BulkAction::make('deselectSelected')
                        ->label(__('Deselect selected'))
                        ->icon('heroicon-o-x-circle')
                        ->action(fn (Collection $records) => $this->setSelectedForRecords($records, false)),
                    DeleteBulkAction::make()
                        ->label(__('Remove selected from campaign'))
                        ->after(fn (): mixed => $this->refreshCampaignState()),
                ]),
            ])
            ->emptyStateHeading(__('Add leads'))
            ->emptyStateDescription(__('Upload a CSV or add leads manually. Only include people who gave permission to receive review requests.'))
            ->emptyStateActions([
                Action::make('uploadCsvEmpty')
                    ->label(__('Import Leads'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->url(fn (): string => ReviewRequestCampaignResource::getUrl('import-leads', ['record' => $this->ownerRecord])),
                Action::make('addLeadEmpty')
                    ->label(__('Add Lead'))
                    ->schema(ReviewRequestCampaignResource::recipientActionSchema())
                    ->action(function (array $data): void {
                        $this->addLead($data);
                    }),
                Action::make('downloadSampleCsvEmpty')
                    ->label(__('Download Sample CSV'))
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                        'review-request-leads-sample.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
                Action::make('pasteCsvEmpty')
                    ->label(__('Paste CSV Content'))
                    ->icon('heroicon-o-clipboard-document')
                    ->schema([
                        Textarea::make('csv_content')
                            ->label(__('CSV content'))
                            ->required()
                            ->rows(8),
                    ])
                    ->action(fn (array $data) => $this->importLeads($data)),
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
        $csvContent = (string) ($data['csv_content'] ?? '');

        if (! filled($csvContent)) {
            Notification::make()->title(__('Upload a CSV file or paste CSV content.'))->danger()->send();

            return;
        }

        $summary = app(ReviewRequestCampaignService::class)->importRecipients($this->ownerRecord->refresh(), $csvContent);
        $this->refreshCampaignState();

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
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function addLead(array $data): void
    {
        try {
            app(ReviewRequestCampaignService::class)->addRecipient($this->ownerRecord->refresh(), $data);
        } catch (ValidationException $exception) {
            Notification::make()
                ->title($exception->validator->errors()->first() ?: __('Lead could not be added.'))
                ->danger()
                ->send();

            return;
        }

        $this->refreshCampaignState();
        Notification::make()->title(__('Lead added to campaign'))->success()->send();
    }

    private function setSelected(ReviewRequestCampaignRecipient $record, bool $selected): void
    {
        $this->updateSelectedState($record, $selected);
        $this->refreshCampaignState();

        Notification::make()->title($selected ? __('Lead included') : __('Lead excluded'))->success()->send();
    }

    private function updateSelectedState(ReviewRequestCampaignRecipient $record, bool $selected): void
    {
        $record->update([
            'is_selected' => $selected,
            'excluded_at' => $selected ? null : now(),
            'excluded_reason' => $selected ? null : 'Excluded by user.',
        ]);
    }

    private function setSelectedForRecords(Collection $records, bool $selected): void
    {
        $records->each(fn (ReviewRequestCampaignRecipient $record) => $this->updateSelectedState($record, $selected));
        $this->refreshCampaignState();

        Notification::make()->title($selected ? __('Leads included') : __('Leads excluded'))->success()->send();
    }

    private function selectEligibleLeads(): void
    {
        $this->ownerRecord->campaignRecipients()
            ->with('recipient')
            ->get()
            ->each(function (ReviewRequestCampaignRecipient $record): void {
                if ($this->isLeadEligible($record)) {
                    $this->updateSelectedState($record, true);
                }
            });

        $this->refreshCampaignState();
        Notification::make()->title(__('Eligible leads selected'))->success()->send();
    }

    private function deselectAllLeads(): void
    {
        $this->ownerRecord->campaignRecipients()
            ->update([
                'is_selected' => false,
                'excluded_at' => now(),
                'excluded_reason' => 'Excluded by user.',
            ]);

        $this->refreshCampaignState();
        Notification::make()->title(__('All leads deselected'))->success()->send();
    }

    private function eligibilityLabel(ReviewRequestCampaignRecipient $record): string
    {
        if (! $record->is_selected) {
            return __('Excluded');
        }

        if ($record->status === ReviewRequestRecipientStatus::SENT) {
            return __('Already sent');
        }

        if ($record->recipient->opted_out_at !== null) {
            return __('Unsubscribed');
        }

        if ($record->campaign->channel === ReviewRequestChannel::EMAIL) {
            if ($record->recipient->email_opted_out_at !== null) {
                return __('Email unsubscribed');
            }

            if (! filled($record->recipient->email)) {
                return __('Missing email');
            }

            if (! $record->recipient->email_consent) {
                return __('Missing consent');
            }
        }

        if ($record->campaign->channel === ReviewRequestChannel::SMS) {
            if ($record->recipient->sms_opted_out_at !== null) {
                return __('SMS unsubscribed');
            }

            if (! filled($record->recipient->phone_normalized)) {
                return __('Missing phone');
            }

            if (! ReviewRequestRecipient::isE164Phone($record->recipient->phone_normalized)) {
                return __('Phone must be in E.164 format, for example +40712345678');
            }

            if (! $record->recipient->sms_consent) {
                return __('Missing consent');
            }
        }

        return $this->isLeadEligible($record) ? __('Eligible') : __('Not eligible');
    }

    private function eligibilityColor(ReviewRequestCampaignRecipient $record): string
    {
        return match ($this->eligibilityLabel($record)) {
            __('Eligible') => 'success',
            __('Already sent') => 'info',
            __('Missing consent'), __('Missing email'), __('Missing phone'), __('Excluded'), __('Phone must be in E.164 format, for example +40712345678') => 'warning',
            __('Email unsubscribed'), __('SMS unsubscribed'), __('Unsubscribed') => 'danger',
            default => 'danger',
        };
    }

    private function isLeadEligible(ReviewRequestCampaignRecipient $record): bool
    {
        if ($record->recipient->opted_out_at !== null) {
            return false;
        }

        if ($record->campaign->channel === ReviewRequestChannel::EMAIL) {
            if ($record->recipient->email_opted_out_at !== null) {
                return false;
            }

            return filled($record->recipient->email) && $record->recipient->email_consent;
        }

        if ($record->recipient->sms_opted_out_at !== null) {
            return false;
        }

        return ReviewRequestRecipient::isE164Phone($record->recipient->phone_normalized) && $record->recipient->sms_consent;
    }

    private function consentLabel(ReviewRequestCampaignRecipient $record): string
    {
        $hasChannelConsent = $record->campaign->channel === ReviewRequestChannel::EMAIL
            ? $record->recipient->email_consent
            : $record->recipient->sms_consent;

        if (! $hasChannelConsent) {
            return __('Missing consent');
        }

        return $record->recipient->consented_at === null
            ? __('Consent, date missing')
            : __('Consent recorded');
    }

    private function statusLabel(?string $state): string
    {
        return match ($state) {
            ReviewRequestRecipientStatus::PENDING => __('Pending'),
            ReviewRequestRecipientStatus::SENT => __('Sent'),
            ReviewRequestRecipientStatus::FAILED => __('Failed'),
            ReviewRequestRecipientStatus::SKIPPED => __('Skipped'),
            ReviewRequestRecipientStatus::OPTED_OUT => __('Unsubscribed'),
            default => $state === null ? __('Pending') : str($state)->headline()->toString(),
        };
    }

    private function statusColor(?string $state): string
    {
        return match ($state) {
            ReviewRequestRecipientStatus::PENDING => 'gray',
            ReviewRequestRecipientStatus::SENT => 'success',
            ReviewRequestRecipientStatus::FAILED => 'danger',
            ReviewRequestRecipientStatus::SKIPPED => 'warning',
            ReviewRequestRecipientStatus::OPTED_OUT => 'danger',
            default => 'gray',
        };
    }

    private function refreshCampaignState(): void
    {
        app(ReviewRequestCampaignService::class)->refreshCounts($this->ownerRecord->refresh());
        $this->ownerRecord->refresh();
        $this->dispatch('review-request-campaign-updated');
        $this->dispatch('$refresh');
    }
}
