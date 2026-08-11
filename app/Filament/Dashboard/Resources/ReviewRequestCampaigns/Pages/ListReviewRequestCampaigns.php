<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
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
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class ListReviewRequestCampaigns extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'review_requests';

    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            CreateAction::make()
                ->label(__('Create Campaign')),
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
                    ->label(__('Export All Leads'))
                    ->icon('heroicon-o-document-arrow-down')
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestLeadExportService::class)->forTenant(Filament::getTenant()),
                        'review-request-leads.csv',
                        ['Content-Type' => 'text/csv'],
                    ))
            ),
            GreplioActionStyle::secondary(
                Action::make('reviewSendingSettings')
                    ->label(__('Sending Settings'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->url(fn (): string => $this->settingsUrl())
            ),
        ];
    }

    public function getHeading(): string
    {
        return __('Review Requests');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $lastSent = ReviewRequestCampaign::query()
            ->tap(fn ($query) => LocationScopedDashboardResource::scope($query))
            ->whereNotNull('last_sent_at')
            ->latest('last_sent_at')
            ->first();

        $subheading = __('Send review requests by email or SMS to customers who gave permission. Configure your sender, add consented leads, then preview and send.');

        if ($lastSent === null) {
            return new HtmlString(e($subheading).$this->getInlineHelpLink());
        }

        $text = $subheading.' '.__('Last sent campaign: :name at :time', [
            'name' => $lastSent->name,
            'time' => $lastSent->last_sent_at?->toDayDateTimeString(),
        ]);

        return new HtmlString(e($text).$this->getInlineHelpLink());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.dashboard.review-requests-home')
                ->viewData(fn (): array => [
                    'settingsUrl' => $this->settingsUrl(),
                    'statusCards' => $this->statusCards(),
                ]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    /**
     * @return array<int, array{label: string, status: string, tone: string}>
     */
    public function statusCards(): array
    {
        $readiness = app(ReviewRequestSendingReadinessService::class);
        $tenant = Filament::getTenant();
        $lastCampaign = ReviewRequestCampaign::query()
            ->tap(fn ($query) => LocationScopedDashboardResource::scope($query))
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
