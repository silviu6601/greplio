<?php

namespace App\Filament\Dashboard\Resources\CustomerIssues\Pages;

use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

class ListCustomerIssues extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'customer_issues';

    protected static string $resource = CustomerIssueResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string
    {
        return __('Customer Issues');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Reviews that need a business decision: what happened, what to do next, and whether it keeps happening.'));
    }

    /**
     * The single Customer Issues workflow. Every tab is defined from the
     * persisted workflow status in CustomerIssueResource::scopeStatusTab().
     *
     * @return array<string, \Filament\Schemas\Components\Tabs\Tab>
     */
    public function getTabs(): array
    {
        return CustomerIssueResource::tabs();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'needs_attention';
    }
}
