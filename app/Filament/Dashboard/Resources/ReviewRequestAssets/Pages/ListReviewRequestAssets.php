<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestAssets extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'qr_review_assets';

    protected static string $resource = ReviewRequestAssetResource::class;

    public function getSubheading(): ?string
    {
        return __('Create QR signs and cards that ask customers for honest feedback.');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),
            CreateAction::make()
                ->tooltip(__('Create a simple QR sign or card before setting up email or SMS review requests.')),
        ];
    }
}
