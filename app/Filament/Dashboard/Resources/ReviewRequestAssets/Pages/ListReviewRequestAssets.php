<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestAssets extends ListRecords
{
    protected static string $resource = ReviewRequestAssetResource::class;

    public function getSubheading(): ?string
    {
        return __('Create QR signs and cards that ask customers for honest feedback.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->tooltip(__('Create a simple QR sign or card before setting up email or SMS review requests.')),
        ];
    }
}
