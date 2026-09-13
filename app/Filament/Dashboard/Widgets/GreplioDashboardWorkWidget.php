<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

/**
 * Step 24A — what Greplio did for you, locations needing attention (or
 * single-location signals) and the one monthly-review / summary entry point.
 */
class GreplioDashboardWorkWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-dashboard-work';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $trendPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    #[On('greplio-trend-period-changed')]
    public function syncTrendPeriod(string $period): void
    {
        $this->trendPeriod = $this->normalizeTrendPeriod($period);
    }

    /**
     * @return array<string, mixed>
     */
    public function work(): array
    {
        $tenant = $this->dashboardTenant();
        $user = $this->dashboardUser();

        if ($tenant === null || $user === null) {
            return [];
        }

        $locationIds = $this->dashboardLocationIds();
        $service = $this->executiveDashboard();

        return [
            'value' => $service->valueBlock($tenant, $user, $locationIds, $this->trendPeriod),
            'attention' => $service->attention($tenant, $user, $locationIds, $this->trendPeriod),
            'monthly_review_url' => $service->monthlyReviewUrl($tenant),
            'monthly_review_label' => $service->monthlyReviewLabel($tenant),
            'summary_url' => $service->summaryUrl($tenant),
            'location_comparison_url' => $service->locationComparisonUrl($tenant),
            'detailed_analytics_url' => $service->detailedAnalyticsUrl($tenant),
        ];
    }

    public function monthlyEntryLabel(): string
    {
        $tenant = $this->dashboardTenant();
        $label = $tenant !== null ? $this->executiveDashboard()->monthlyReviewLabel($tenant) : null;

        return $label !== null
            ? __('Your :period Greplio review is ready', ['period' => $label])
            : __('Your Greplio review is ready');
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true
            && config('services.greplio.executive_dashboard_enabled', true) === true;
    }
}
