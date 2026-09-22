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

    /**
     * Typed access to the campaign being built.
     */
    private function campaign(): ReviewRequestCampaign
    {
        $record = $this->record;

        if (! $record instanceof ReviewRequestCampaign) {
            throw new \RuntimeException('The campaign builder requires a review request campaign.');
        }

        return $record;
    }

    #[On('review-request-campaign-updated')]
    public function refreshCampaignBuilderState(): void
    {
        $this->campaign()->refresh();
        $this->dispatch('$refresh');
    }

    /**
     * Step 32B — the campaign name is Greplio's business, not the customer's:
     * keep it filled even if the Advanced field was cleared.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (blank($data['name'] ?? null)) {
            $location = $this->campaign()->location;

            $data['name'] = $location === null
                ? __('Review request — :month', ['month' => now()->format('M Y')])
                : app(ReviewRequestCampaignService::class)->suggestedName($location);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            /*
             * Step 32B — one Preview action. Save/Approve/Send/Schedule are no
             * longer page-header buttons: the form owns the single Save, and the
             * Review & send summary owns the one state-based next action.
             */
            GreplioActionStyle::secondary(
                Action::make('preview')
                    ->label(__('Preview'))
                    ->icon('heroicon-o-eye')
                    ->modalHeading(__('Preview message'))
                    ->modalContent(fn () => view('filament.dashboard.review-request-preview', [
                        'record' => $this->campaign(),
                        'preview' => ReviewRequestCampaignResource::messagePreviewData(
                            channel: (string) $this->campaign()->channel,
                            subject: $this->campaign()->subject,
                            body: $this->campaign()->message_body,
                            locationId: $this->campaign()->location_id,
                        ),
                        'messages' => app(ReviewRequestCampaignService::class)->preview($this->campaign(), 3),
                    ]))
            ),
            /*
             * Registered for the Review & send summary (and for the existing
             * focused tests): never rendered as header buttons.
             */
            Action::make('approve')
                ->extraAttributes(['class' => 'hidden'])
                ->label(__('Approve'))
                ->icon('heroicon-o-check-badge')
                ->requiresConfirmation()
                ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true) && $this->campaign()->approved_at === null)
                ->action(function (): void {
                    app(ReviewRequestCampaignService::class)->approve($this->campaign(), auth()->user());

                    Notification::make()
                        ->title(__('Campaign approved'))
                        ->body(__('The audience is frozen and the campaign is ready. Sending still requires the send gate. Nothing was sent.'))
                        ->success()
                        ->send();
                }),
            Action::make('send')
                ->extraAttributes(['class' => 'hidden'])
                ->label(__('Review & send'))
                ->icon('heroicon-o-paper-airplane')
                ->requiresConfirmation()
                ->modalSubmitActionLabel(__('Send review requests'))
                ->disabled(fn (): bool => ! ReviewRequestCampaignResource::readiness($this->campaign())['is_ready'])
                ->tooltip(fn (): ?string => ReviewRequestCampaignResource::readiness($this->campaign())['is_ready']
                    ? null
                    : (ReviewRequestCampaignResource::readiness($this->campaign())['errors'][0] ?? __('Sending is not ready yet')))
                ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::FAILED], true))
                ->action(function (): void {
                    if ($this->campaign()->status === ReviewRequestCampaignStatus::DRAFT) {
                        $this->campaign()->update(['status' => ReviewRequestCampaignStatus::READY]);
                    }

                    app(ReviewRequestCampaignService::class)->sendCampaign($this->campaign(), auth()->user());
                }),
            Action::make('schedule')
                ->extraAttributes(['class' => 'hidden'])
                ->label(__('Schedule'))
                ->icon('heroicon-o-calendar-days')
                ->disabled(fn (): bool => ! ReviewRequestCampaignResource::approvalReadiness($this->campaign())['is_ready'])
                ->tooltip(fn (): ?string => ReviewRequestCampaignResource::approvalReadiness($this->campaign())['is_ready']
                    ? null
                    : (ReviewRequestCampaignResource::approvalReadiness($this->campaign())['errors'][0] ?? __('Sending is not ready yet')))
                ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true))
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

                    app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($this->campaign());

                    $this->campaign()->refresh()->update([
                        'scheduled_at' => $scheduledAtUtc,
                        'scheduled_timezone' => $data['scheduled_timezone'],
                        'status' => ReviewRequestCampaignStatus::SCHEDULED,
                        'approved_by_user_id' => $this->campaign()->approved_by_user_id ?? auth()->id(),
                        'approved_at' => $this->campaign()->approved_at ?? now(),
                        'audience_frozen_at' => $this->campaign()->audience_frozen_at ?? now(),
                    ]);

                    Notification::make()
                        ->title(__('Campaign scheduled'))
                        ->success()
                        ->send();
                }),
            Action::make('cancelSchedule')
                ->extraAttributes(['class' => 'hidden'])
                ->label(__('Cancel schedule'))
                ->icon('heroicon-o-calendar')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->campaign()->status === ReviewRequestCampaignStatus::SCHEDULED)
                ->action(function (): void {
                    $this->campaign()->update([
                        'status' => ReviewRequestCampaignStatus::READY,
                        'scheduled_at' => null,
                        'scheduled_timezone' => null,
                    ]);
                }),
            GreplioActionStyle::secondary(
                Action::make('reviewSendingSettings')
                    ->label(__('Settings'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->url(fn (): string => $this->settingsUrl())
            ),
            ActionGroup::make([
                GreplioActionStyle::secondary(
                    Action::make('approveFromMenu')
                        ->label(__('Approve campaign'))
                        ->icon('heroicon-o-check-badge')
                        ->requiresConfirmation()
                        ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true) && $this->campaign()->approved_at === null)
                        ->action(fn () => $this->mountAction('approve'))
                ),
                GreplioActionStyle::secondary(
                    Action::make('scheduleFromMenu')
                        ->label(__('Schedule for later'))
                        ->icon('heroicon-o-calendar-days')
                        ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED], true))
                        ->action(fn () => $this->mountAction('schedule'))
                ),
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
                            fn () => print app(ReviewRequestLeadExportService::class)->forCampaign($this->campaign()),
                            'review-request-campaign-leads.csv',
                            ['Content-Type' => 'text/csv'],
                        ))
                ),
                GreplioActionStyle::secondary(
                    Action::make('duplicate')
                        ->label(__('Duplicate'))
                        ->icon('heroicon-o-document-duplicate')
                        ->action(function (): void {
                            $copy = $this->campaign()->replicate(['status', 'sent_count', 'skipped_count', 'failed_count', 'last_sent_at', 'scheduled_at', 'scheduled_timezone']);
                            $copy->name = $this->campaign()->name.' copy';
                            $copy->status = ReviewRequestCampaignStatus::DRAFT;
                            $copy->save();

                            Notification::make()->title(__('Campaign duplicated'))->success()->send();
                        })
                ),
                DeleteAction::make()
                    ->label(__('Delete Campaign'))
                    ->visible(fn (): bool => in_array($this->campaign()->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::FAILED, ReviewRequestCampaignStatus::CANCELLED], true)),
            ])->label(__('More')),
        ];
    }

    public function getHeading(): string
    {
        return __('Build Campaign: :name', ['name' => $this->campaign()->name]);
    }

    /**
     * Step 32B — exactly one Save control on the builder. It stays visually
     * neutral so the single state-based next action stands out.
     */
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('Save changes'))
            ->color('gray');
    }

    public function getSubheading(): ?string
    {
        return __(':channel campaign for :location', [
            'channel' => ucfirst((string) $this->campaign()->channel),
            'location' => $this->campaign()->location?->name ?? __('selected location'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ReviewRequestCampaignResource::getUrl() => __('Review Requests'),
            $this->campaign()->name,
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
