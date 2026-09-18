<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages;

use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Support\Greplio\Reportability\ReportabilityReportingGuide;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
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

    /**
     * Step 27B.2 — the same table plus one lightweight educational section under
     * it: how Google review reporting works, and that a negative review is not
     * reportable by itself.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            View::make('filament.dashboard.review-reportability.how-google-review-reporting-works')
                ->viewData(fn (): array => [
                    'steps' => ReportabilityReportingGuide::bottomSteps(),
                    'truth' => ReportabilityReportingGuide::truthStatement(),
                ]),
        ]);
    }
}
