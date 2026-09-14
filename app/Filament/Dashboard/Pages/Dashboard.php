<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GreplioActivationStatusWidget;
use App\Filament\Dashboard\Widgets\GreplioAllLocationsWidget;
use App\Filament\Dashboard\Widgets\GreplioCustomerSuccessWidget;
use App\Filament\Dashboard\Widgets\GreplioDashboardKpisWidget;
use App\Filament\Dashboard\Widgets\GreplioDashboardStatusHeroWidget;
use App\Filament\Dashboard\Widgets\GreplioDashboardWorkWidget;
use App\Filament\Dashboard\Widgets\GreplioDemoBannerWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Filament\Dashboard\Widgets\GreplioReputationTrendChart;
use App\Filament\Dashboard\Widgets\GreplioReviewActivityChart;
use App\Filament\Dashboard\Widgets\GreplioReviewDistributionWidget;
use App\Filament\Dashboard\Widgets\LocationPerformanceTableWidget;
use App\Models\Tenant;
use App\Services\Greplio\Activation\GreplioActivationJourneyService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends \Filament\Pages\Dashboard
{
    use HasPageHelp;

    protected string $pageHelpKey = 'dashboard';

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        $widgets = [GreplioDemoBannerWidget::class];

        /*
         * Config rollback: GREPLIO_EXECUTIVE_DASHBOARD_ENABLED=false restores
         * the previous widget layout immediately without a deploy.
         */
        if (! config('services.greplio.executive_dashboard_enabled', true)) {
            $legacy = [GreplioCustomerSuccessWidget::class, GreplioManagerWidget::class, LocationPerformanceTableWidget::class];

            if (! $this->isSetupComplete()) {
                array_unshift($legacy, GreplioGettingStartedWidget::class);
            }

            return array_merge($widgets, $legacy);
        }

        /*
         * Step 24A — activation takes precedence. Until the workspace is live
         * (or it is the sales demo), the dashboard stays the Step 21A
         * activation experience and does not show the mature executive
         * cockpit. The detailed analytics live behind Overview/HQ.
         */
        if (! $this->isSetupComplete()) {
            $widgets[] = GreplioGettingStartedWidget::class;
            $widgets[] = GreplioActivationStatusWidget::class;

            return $widgets;
        }

        // Step 24H.3 — surface an operational activation/connection issue for
        // established tenants without re-running first-time onboarding.
        $widgets[] = GreplioActivationStatusWidget::class;
        $widgets[] = GreplioDashboardStatusHeroWidget::class;
        $widgets[] = GreplioDashboardKpisWidget::class;
        $widgets[] = GreplioReputationTrendChart::class;
        $widgets[] = GreplioReviewActivityChart::class;
        $widgets[] = GreplioDashboardWorkWidget::class;
        $widgets[] = GreplioReviewDistributionWidget::class;
        $widgets[] = GreplioAllLocationsWidget::class;

        return $widgets;
    }

    private function isSetupComplete(): bool
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return false;
        }

        if ((bool) $tenant->is_demo) {
            return true;
        }

        if ($user->canAccessTenant($tenant)) {
            $journey = app(GreplioActivationJourneyService::class)->journeyFor($tenant, $user);
            if (in_array($journey['stage'] ?? null, ['ready_to_go_live', 'live'], true)) {
                return true;
            }
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return true; // Non-owner users don't see setup; treat as complete for display purposes
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();

        return $total > 0 && $completed === $total;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp($this->dashboardSubheadingCopy());
    }

    private function dashboardSubheadingCopy(): string
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null) {
            return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
        }

        if ((bool) $tenant->is_demo) {
            return __('Sample business overview — see what needs attention and what Greplio has done.');
        }

        if (! $this->isSetupComplete()) {
            return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
        }

        return __('Your Google reputation at a glance.');
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }
}
