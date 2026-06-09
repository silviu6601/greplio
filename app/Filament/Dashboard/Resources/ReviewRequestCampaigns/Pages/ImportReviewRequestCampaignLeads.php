<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class ImportReviewRequestCampaignLeads extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ReviewRequestCampaignResource::class;

    protected string $view = 'filament.dashboard.resources.review-request-campaigns.pages.import-review-request-campaign-leads';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string|Htmlable
    {
        return __('Import Leads');
    }

    public function getHeading(): string|Htmlable
    {
        return __('Import Leads');
    }

    public function getSubheading(): ?string
    {
        return __('Upload a CSV file or paste CSV content. Duplicates are skipped and existing leads are reused.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ReviewRequestCampaignResource::getUrl() => __('Review Requests'),
            ReviewRequestCampaignResource::getUrl('edit', ['record' => $this->getRecord()]) => $this->campaign()->name,
            __('Import Leads'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToCampaign')
                ->label(__('Back to Campaign Builder'))
                ->icon('heroicon-o-arrow-left')
                ->url(fn (): string => ReviewRequestCampaignResource::getUrl('edit', ['record' => $this->getRecord()])),
            Action::make('downloadSampleCsv')
                ->label(__('Download Sample CSV'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(
                    fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                    'review-request-leads-sample.csv',
                    ['Content-Type' => 'text/csv'],
                )),
        ];
    }

    public static function canAccess(array $parameters = []): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        );
    }

    public function importActionUrl(): string
    {
        return route('dashboard.review-request-campaigns.import-leads', [
            'tenant' => Filament::getTenant(),
            'campaign' => $this->getRecord(),
        ]);
    }

    public function builderUrl(): string
    {
        return ReviewRequestCampaignResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    public function sampleCsvContent(): string
    {
        return app(ReviewRequestSampleCsvService::class)->content();
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function readiness(): array
    {
        return app(ReviewRequestSendingReadinessService::class)->check(
            $this->campaign()->tenant,
            $this->campaign()->refresh(),
        );
    }

    private function campaign(): ReviewRequestCampaign
    {
        /** @var ReviewRequestCampaign $campaign */
        $campaign = $this->getRecord();

        return $campaign;
    }
}
