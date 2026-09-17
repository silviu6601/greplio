<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskSeverity;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRiskAlert;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ListReviewRiskAlerts extends ListRecords
{
    use HasPageHelp;

    /**
     * Step 26B.1 — while Customer Issues owns the customer workflow, the legacy
     * Risk Alerts list must never be the page a manager lands on (stale
     * bookmarks, old e-mail links, cached tabs). It redirects to Customer
     * Issues instead of rendering the legacy table. With the rollback switch
     * off (`services.greplio.customer_issues.enabled = false`) the legacy page
     * renders exactly as before.
     */
    public function mount(): void
    {
        if (config('services.greplio.customer_issues.enabled', true)) {
            $this->redirect(CustomerIssueResource::getUrl('index'), navigate: false);

            return;
        }

        parent::mount();
    }

    protected string $pageHelpKey = 'risk_alerts';

    protected static string $resource = ReviewRiskAlertResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $query = ReviewRiskAlert::query()
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $criticalCount = (clone $query)->where('severity', ReviewRiskSeverity::CRITICAL)->distinct('review_id')->count('review_id');
        $highCount = (clone $query)->where('severity', ReviewRiskSeverity::HIGH)->distinct('review_id')->count('review_id');
        $openCount = (clone $query)->distinct('review_id')->count('review_id');

        $summary = "{$criticalCount} critical \u{00b7} {$highCount} high \u{00b7} {$openCount} open";

        $text = __('Prioritize reviews that may need manager attention, service recovery, or compliance review. Showing one row per review, ranked by biggest risk.');

        return new HtmlString(e($text).$this->getInlineHelpLink());
    }

    public function getHeading(): string
    {
        return __('Risk Alerts');
    }
}
