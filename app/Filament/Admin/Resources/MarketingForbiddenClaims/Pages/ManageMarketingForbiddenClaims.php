<?php

namespace App\Filament\Admin\Resources\MarketingForbiddenClaims\Pages;

use App\Filament\Admin\Resources\MarketingForbiddenClaims\MarketingForbiddenClaimResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMarketingForbiddenClaims extends ManageRecords
{
    protected static string $resource = MarketingForbiddenClaimResource::class;

    public function getSubheading(): ?string
    {
        return __('Hard claims that block autonomous publishing. A deterministic validator checks every generated post and article against this list.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
