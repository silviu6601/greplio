<?php

namespace App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages;

use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListMonthlyValueReviews extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'monthly_review';

    protected static string $resource = MonthlyValueReviewResource::class;

    public function getTitle(): string
    {
        return __('Monthly Review');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Every month Greplio keeps a factual review of what it watched, prepared and completed — ready to share with an owner, HQ or a client.'));
    }
}
