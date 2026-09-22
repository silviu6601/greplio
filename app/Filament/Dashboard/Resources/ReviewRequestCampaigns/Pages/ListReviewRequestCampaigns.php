<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
            CreateAction::make()
                ->label(__('New campaign'))
                ->icon('heroicon-o-plus'),
            GreplioActionStyle::secondary(
                Action::make('reviewSendingSettings')
                    ->label(__('Sending setup'))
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
                        ->label(__('Export All Leads'))
                        ->icon('heroicon-o-document-arrow-down')
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestLeadExportService::class)->forTenant(Filament::getTenant()),
                            'review-request-leads.csv',
                            ['Content-Type' => 'text/csv'],
                        ))
                ),
            ])
                ->label(__('More actions'))
                ->icon('heroicon-o-ellipsis-vertical')
                ->iconButton(),
        ];
    }

    public function getHeading(): string
    {
        return __('Review Requests');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return new HtmlString(e(__('Send review requests to real customers who gave permission.')).$this->getInlineHelpLink()->toHtml());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.dashboard.review-requests-home')
                ->visible(fn (): bool => $this->setupBanner() !== null)
                ->viewData(fn (): array => [
                    'banner' => $this->setupBanner(),
                ]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    /**
     * Step 32A — ONE compact contextual setup banner, and only while sending
     * genuinely cannot work yet. Email is the minimum viable sender; SMS is
     * optional and never a warning. Compliance blocks sending, so it is
     * surfaced here instead of in a permanent dashboard card.
     *
     * @return array{message: string, action_label: string, url: string}|null
     */
    public function setupBanner(): ?array
    {
        $readiness = app(ReviewRequestSendingReadinessService::class);
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        $emailReady = $readiness->checkEmail($tenant)['is_ready'];
        $smsReady = $readiness->checkSms($tenant)['is_ready'];
        $complianceReady = $readiness->checkComplianceOnly($tenant)['is_ready'];

        if (! $emailReady && ! $smsReady) {
            return [
                'message' => __('Connect email to start sending review requests.'),
                'action_label' => __('Set up email'),
                'url' => $this->settingsUrl(),
            ];
        }

        if (! $complianceReady) {
            return [
                'message' => __('Finish sender setup before this campaign can be sent.'),
                'action_label' => __('Finish setup'),
                'url' => $this->settingsUrl(),
            ];
        }

        return null;
    }

    private function settingsUrl(): string
    {
        return ReviewRequestCampaignResource::sendingSettingsUrl();
    }
}
