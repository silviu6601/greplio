<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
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
                ->label(__('Create Campaign')),
            Action::make('importLeads')
                ->label(__('Import Leads'))
                ->icon('heroicon-o-arrow-up-tray')
                ->url(fn (): string => static::getResource()::getUrl('create')),
            Action::make('downloadSampleCsv')
                ->label(__('Download Sample CSV'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(
                    fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                    'review-request-recipients-sample.csv',
                    ['Content-Type' => 'text/csv'],
                )),
            Action::make('exportLeads')
                ->label(__('Export Leads'))
                ->icon('heroicon-o-document-arrow-down')
                ->action(fn () => response()->streamDownload(
                    fn () => print app(ReviewRequestLeadExportService::class)->forTenant(Filament::getTenant()),
                    'review-request-leads.csv',
                    ['Content-Type' => 'text/csv'],
                )),
            Action::make('reviewSendingSettings')
                ->label(__('Sending Settings'))
                ->icon('heroicon-o-cog-6-tooth')
                ->url(fn (): string => $this->settingsUrl()),
        ];
    }

    public function getHeading(): string
    {
        return __('Review Requests');
    }

    public function getSubheading(): ?string
    {
        $lastSent = ReviewRequestCampaign::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereNotNull('last_sent_at')
            ->latest('last_sent_at')
            ->first();

        $subheading = __('Send honest feedback requests by email or SMS.');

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
                    'createUrl' => static::getResource()::getUrl('create'),
                    'sampleCsvContent' => app(ReviewRequestSampleCsvService::class)->content(),
                    'statusCards' => $this->statusCards(),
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
        $readiness = app(ReviewRequestSendingReadinessService::class);
        $tenant = Filament::getTenant();
        $warnings = [];

        if (! $readiness->checkEmail($tenant)['is_ready']) {
            $warnings[] = [
                'title' => __('Email is not ready'),
                'description' => __('Email requires tenant SMTP settings, a from address, and compliance acknowledgement.'),
                'action' => __('Configure Email'),
            ];
        }

        if (! $readiness->checkSms($tenant)['is_ready']) {
            $warnings[] = [
                'title' => __('SMS is not ready'),
                'description' => __('SMS requires tenant Twilio settings, a sender, and compliance acknowledgement.'),
                'action' => __('Configure SMS'),
            ];
        }

        if (! $readiness->checkComplianceOnly($tenant)['is_ready']) {
            $warnings[] = [
                'title' => __('Compliance acknowledgement required'),
                'description' => __('Do not ask only happy customers, do not offer incentives, and do not ask for 5-star reviews.'),
                'action' => __('Acknowledge Compliance Rules'),
            ];
        }

        return $warnings;
    }

    /**
     * @return array<int, array{label: string, status: string, tone: string}>
     */
    public function statusCards(): array
    {
        $readiness = app(ReviewRequestSendingReadinessService::class);
        $tenant = Filament::getTenant();
        $lastCampaign = ReviewRequestCampaign::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->latest('last_sent_at')
            ->latest('updated_at')
            ->first();
        $emailReady = $readiness->checkEmail($tenant)['is_ready'];
        $smsReady = $readiness->checkSms($tenant)['is_ready'];
        $complianceReady = $readiness->checkComplianceOnly($tenant)['is_ready'];

        return [
            [
                'label' => __('Email sender'),
                'status' => $emailReady ? __('Ready') : __('Not configured'),
                'tone' => $emailReady ? 'ready' : 'warning',
            ],
            [
                'label' => __('SMS sender'),
                'status' => $smsReady ? __('Ready') : __('Not configured'),
                'tone' => $smsReady ? 'ready' : 'warning',
            ],
            [
                'label' => __('Compliance'),
                'status' => $complianceReady ? __('Acknowledged') : __('Needs acknowledgement'),
                'tone' => $complianceReady ? 'ready' : 'warning',
            ],
            [
                'label' => __('Last campaign'),
                'status' => $lastCampaign?->last_sent_at?->toDayDateTimeString() ?? ($lastCampaign?->status ? ReviewRequestCampaignStatus::options()[$lastCampaign->status] : __('No campaigns sent yet')),
                'tone' => 'neutral',
            ],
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
