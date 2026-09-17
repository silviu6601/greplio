<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages;

use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 27B — the Reportable Reviews queue.
 *
 * One page, one workflow, three questions: which review, why Greplio flagged
 * it, what to do. Analysis happens in the queue, so nothing here calls the AI
 * provider while the page renders.
 */
class ListReviewReportabilityAnalyses extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'reportable_reviews';

    protected static string $resource = ReviewReportabilityAnalysisResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string
    {
        return __('Reportable Reviews');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Reviews that may conflict with current Google review policies. Greplio shows the policy reason and the evidence; you decide whether to report it.'));
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return ReviewReportabilityAnalysisResource::tabs();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'needs_review';
    }
}
