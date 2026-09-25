<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GreplioActivationState;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GreplioActivationHomeWidget;
use App\Filament\Dashboard\Widgets\GreplioCustomerSuccessWidget;
use App\Filament\Dashboard\Widgets\GreplioDemoBannerWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeBriefWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeLocalSeoWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeValueWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeWatchingWidget;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Filament\Dashboard\Widgets\GreplioPerformanceMatrixWidget;
use App\Filament\Dashboard\Widgets\GreplioStatisticsWidget;
use App\Filament\Dashboard\Widgets\LocationPerformanceTableWidget;
use App\Models\Tenant;
use App\Services\Greplio\Activation\GreplioActivationStateService;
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
         * Step 41 — one compact activation experience. Until the workspace is
         * up and running (or it is the sales demo), the dashboard shows the
         * single activation card derived from persisted truth instead of the
         * mature executive cockpit. The detailed analytics live behind
         * Overview/HQ.
         */
        if (! $this->isSetupComplete()) {
            $widgets[] = GreplioActivationHomeWidget::class;

            return $widgets;
        }

        /*
         * Step 36B — Home is the Greplio manager briefing. Analytics (KPI tiles,
         * rating trend, review activity, review distribution, the location
         * performance table) keep living in Reports / Reviews / advanced
         * monitoring and are no longer registered here.
         *
         * Step 36B.1 — the standalone activation/setup card is no longer its own
         * widget: real setup blockers surface as canonical actions inside the
         * briefing (see DashboardOrchestrationService::setupItems()).
         */
        $widgets[] = GreplioHomeBriefWidget::class;
        $widgets[] = GreplioStatisticsWidget::class;
        $widgets[] = GreplioHomeLocalSeoWidget::class;
        $widgets[] = GreplioPerformanceMatrixWidget::class;
        $widgets[] = GreplioHomeValueWidget::class;
        $widgets[] = GreplioHomeWatchingWidget::class;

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

        if (! $user->canAccessTenant($tenant)) {
            return true; // Non-members never see setup; treat as complete for display purposes
        }

        $state = app(GreplioActivationStateService::class)->stateFor($tenant, $user);

        return GreplioActivationState::isActive($state['state'] ?? GreplioActivationState::ACTIVE);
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
            return __('Your Greplio manager briefing.');
        }

        if (! $this->isSetupComplete()) {
            return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
        }

        return __('Your Greplio manager briefing.');
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }
}
