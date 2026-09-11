<?php

namespace App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages;

use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListMonthlyValueReviews extends ListRecords
{
    protected static string $resource = MonthlyValueReviewResource::class;

    public function getTitle(): string
    {
        return __('Monthly Greplio reviews');
    }

    public function getSubheading(): ?string
    {
        return __('Every month Greplio keeps a factual review of what it watched, prepared and completed — ready to share with an owner, HQ or a client.');
    }
}
