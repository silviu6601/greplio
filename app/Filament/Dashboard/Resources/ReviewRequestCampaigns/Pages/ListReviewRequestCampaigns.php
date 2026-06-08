<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;

class ListReviewRequestCampaigns extends ListRecords
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('New Campaign')),
            Action::make('downloadSampleCsv')
                ->label(__('Download Sample CSV'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(
                    fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                    'review-request-recipients-sample.csv',
                    ['Content-Type' => 'text/csv'],
                )),
            Action::make('reviewSendingSettings')
                ->label(__('Review Sending Settings'))
                ->icon('heroicon-o-cog-6-tooth')
                ->url(fn (): string => $this->settingsUrl()),
        ];
    }

    public function getHeading(): string
    {
        return __('Send review requests');
    }

    public function getSubheading(): ?string
    {
        $lastSent = ReviewRequestCampaign::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereNotNull('last_sent_at')
            ->latest('last_sent_at')
            ->first();

        $subheading = __('Ask real customers for honest feedback by email or SMS.');

        if ($lastSent === null) {
            return $subheading;
        }

        return $subheading.' '.__('Last sent campaign: :name at :time', [
            'name' => $lastSent->name,
            'time' => $lastSent->last_sent_at?->toDayDateTimeString(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.dashboard.review-requests-home')
                ->viewData(fn (): array => [
                    'settingsUrl' => $this->settingsUrl(),
                    'warningCards' => $this->warningCards(),
                ]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, action: string}>
     */
    public function warningCards(): array
    {
        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();
        $warnings = [];

        if ($setting === null || ! $setting->email_enabled || blank($setting->from_email)) {
            $warnings[] = [
                'title' => __('Email is not ready'),
                'description' => __('Email requires mail provider configuration and a from address.'),
                'action' => __('Configure Email'),
            ];
        }

        if ($setting === null || ! $setting->sms_enabled || blank($setting->sms_from_number ?: config('services.twilio.from'))) {
            $warnings[] = [
                'title' => __('SMS is not ready'),
                'description' => __('SMS requires Twilio configuration and a from number.'),
                'action' => __('Configure SMS'),
            ];
        }

        if ($setting === null || $setting->compliance_acknowledged_at === null) {
            $warnings[] = [
                'title' => __('Compliance acknowledgement required'),
                'description' => __('Do not ask only happy customers, do not offer incentives, and do not ask for 5-star reviews.'),
                'action' => __('Acknowledge Compliance Rules'),
            ];
        }

        return $warnings;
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
