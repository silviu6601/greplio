<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class EditReviewRequestCampaign extends EditRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    #[On('review-request-campaign-updated')]
    public function refreshCampaignBuilderState(): void
    {
        $this->record->refresh();
        $this->dispatch('$refresh');
    }

    protected function getHeaderActions(): array
    {
        return [
            GreplioActionStyle::primary(
                Action::make('saveHeader')
                    ->label(__('Save'))
                    ->icon('heroicon-o-check')
                    ->action(fn (): mixed => $this->save())
            ),
            GreplioActionStyle::secondary(
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check-badge')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true) && $this->record->approved_at === null)
                    ->action(function (): void {
                        app(ReviewRequestCampaignService::class)->approve($this->record, auth()->user());

                        Notification::make()
                            ->title(__('Campaign approved'))
                            ->body(__('The audience is frozen and the campaign is ready. Sending still requires the send gate. Nothing was sent.'))
                            ->success()
                            ->send();
                    })
            ),
            GreplioActionStyle::secondary(
                Action::make('preview')
                    ->label(__('Preview'))
                    ->icon('heroicon-o-eye')
                    ->modalHeading(__('Preview Messages'))
                    ->modalContent(fn () => view('filament.dashboard.review-request-preview', [
                        'messages' => app(ReviewRequestCampaignService::class)->preview($this->record),
                    ]))
            ),
            GreplioActionStyle::secondary(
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
                    })
            ),
            GreplioActionStyle::secondary(
                Action::make('schedule')
                    ->label(__('Schedule'))
                    ->icon('heroicon-o-calendar-days')
                    ->disabled(fn (): bool => ! ReviewRequestCampaignResource::approvalReadiness($this->record)['is_ready'])
                    ->tooltip(fn (): ?string => ReviewRequestCampaignResource::approvalReadiness($this->record)['is_ready']
                        ? null
                        : (ReviewRequestCampaignResource::approvalReadiness($this->record)['errors'][0] ?? __('Sending is not ready yet')))
                    ->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true))
                    ->schema([
                        DateTimePicker::make('scheduled_at')
                            ->label(__('Scheduled date and time'))
                            ->helperText(__('We’ll send this campaign at the selected date and time in this timezone.'))
                            ->required(),
                        Select::make('scheduled_timezone')
                            ->label(__('Timezone'))
                            ->options(fn (): array => array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers()))
                            ->searchable()
                            ->default(fn (): string => self::defaultScheduleTimezone())
                            ->required()
                            ->helperText(__('We’ll send this campaign at the selected date and time in this timezone.'))
                            ->extraAlpineAttributes(fn (Select $component): array => [
                                'x-init' => 'queueMicrotask(() => { const tz = Intl.DateTimeFormat().resolvedOptions().timeZone; if (! tz) return; const path = '.Js::from($component->getStatePath()).'; const fallback = '.Js::from(self::defaultScheduleTimezone()).'; const current = $wire.get(path); if (! current || current === fallback) $wire.set(path, tz); })',
                            ]),
                    ])
                    ->action(function (array $data): void {
                        if (! in_array($data['scheduled_timezone'] ?? null, \DateTimeZone::listIdentifiers(), true)) {
                            throw ValidationException::withMessages([
                                'scheduled_timezone' => __('Choose a valid timezone.'),
                            ]);
                        }

                        $scheduledAtUtc = ReviewRequestCampaign::scheduledLocalTimeToUtc($data['scheduled_at'], $data['scheduled_timezone']);

                        if ($scheduledAtUtc->lte(now('UTC'))) {
                            throw ValidationException::withMessages([
                                'scheduled_at' => __('Choose a future date and time.'),
                            ]);
                        }

                        app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($this->record);

                        $this->record->refresh()->update([
                            'scheduled_at' => $scheduledAtUtc,
                            'scheduled_timezone' => $data['scheduled_timezone'],
                            'status' => ReviewRequestCampaignStatus::SCHEDULED,
                            'approved_by_user_id' => $this->record->approved_by_user_id ?? auth()->id(),
                            'approved_at' => $this->record->approved_at ?? now(),
                            'audience_frozen_at' => $this->record->audience_frozen_at ?? now(),
                        ]);

                        Notification::make()
                            ->title(__('Campaign scheduled'))
                            ->success()
                            ->send();
                    })
            ),
            GreplioActionStyle::secondary(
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
                    })
            ),
            GreplioActionStyle::secondary(
                Action::make('reviewSendingSettings')
                    ->label(__('Settings'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->url(fn (): string => $this->settingsUrl())
            ),
            ActionGroup::make([
                GreplioActionStyle::secondary(
                    Action::make('downloadSampleCsv')
                        ->label(__('Download Sample CSV'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                            'review-request-recipients-sample.csv',
                            ['Content-Type' => 'text/csv'],
                        ))
                ),
                GreplioActionStyle::secondary(
                    Action::make('exportLeads')
                        ->label(__('Export Campaign Leads'))
                        ->icon('heroicon-o-document-arrow-down')
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestLeadExportService::class)->forCampaign($this->record),
                            'review-request-campaign-leads.csv',
                            ['Content-Type' => 'text/csv'],
                        ))
                ),
                GreplioActionStyle::secondary(
                    Action::make('duplicate')
                        ->label(__('Duplicate'))
                        ->icon('heroicon-o-document-duplicate')
                        ->action(function (): void {
                            $copy = $this->record->replicate(['status', 'sent_count', 'skipped_count', 'failed_count', 'last_sent_at', 'scheduled_at', 'scheduled_timezone']);
                            $copy->name = $this->record->name.' copy';
                            $copy->status = ReviewRequestCampaignStatus::DRAFT;
                            $copy->save();

                            Notification::make()->title(__('Campaign duplicated'))->success()->send();
                        })
                ),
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

    private static function defaultScheduleTimezone(): string
    {
        return ReviewRequestCampaign::normalizeTimezone(config('app.timezone') ?: 'UTC');
    }
}
