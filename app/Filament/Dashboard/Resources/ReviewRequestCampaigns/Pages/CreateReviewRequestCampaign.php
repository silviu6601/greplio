<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestCampaign extends CreateRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected static bool $canCreateAnother = false;

    public function getSubheading(): ?string
    {
        return __('Greplio prepares the campaign and an approved message. You add the customers who gave permission next.');
    }

    protected function getHeaderActions(): array
    {
        return [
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
                Action::make('reviewSendingSettings')
                    ->label(__('Sending setup'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->url(fn (): string => $this->settingsUrl())
            ),
        ];
    }

    protected function getCreateFormAction(): Action
    {
        return GreplioActionStyle::primary(
            parent::getCreateFormAction()
                ->label(__('Create Review Request'))
        );
    }

    protected function handleRecordCreation(array $data): Model
    {
        LocationScopedDashboardResource::locations()->findOrFail($data['location_id']);

        return app(ReviewRequestCampaignService::class)->createCampaign(Filament::getTenant(), auth()->user(), $data);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record]);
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
