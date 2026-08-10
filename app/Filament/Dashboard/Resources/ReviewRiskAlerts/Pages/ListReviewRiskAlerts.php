<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskSeverity;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRiskAlert;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListReviewRiskAlerts extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'risk_alerts';

    protected static string $resource = ReviewRiskAlertResource::class;

    public function getSubheading(): ?string
    {
        $query = ReviewRiskAlert::query()
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $criticalCount = (clone $query)->where('severity', ReviewRiskSeverity::CRITICAL)->distinct('review_id')->count('review_id');
        $highCount = (clone $query)->where('severity', ReviewRiskSeverity::HIGH)->distinct('review_id')->count('review_id');
        $openCount = (clone $query)->distinct('review_id')->count('review_id');

        $summary = "{$criticalCount} critical \u{00b7} {$highCount} high \u{00b7} {$openCount} open";

        return __('Prioritize reviews that may need manager attention, service recovery, or compliance review. Showing one row per review, ranked by biggest risk.');
    }

    public function getHeading(): string
    {
        return __('Risk Alerts');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(), ];
    }
}
