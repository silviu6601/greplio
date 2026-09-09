<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GreplioCustomerSuccessWidget;
use App\Filament\Dashboard\Widgets\GreplioDemoBannerWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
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
        $widgets = [GreplioDemoBannerWidget::class, GreplioCustomerSuccessWidget::class, GreplioManagerWidget::class, LocationPerformanceTableWidget::class];

        if (! $this->isSetupComplete()) {
            array_unshift($widgets, GreplioGettingStartedWidget::class);
        }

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

        if ($tenant === null || $user === null) {
            return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return __('Review risks, replies, tasks, and growth opportunities across your locations.');
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();
        $complete = $total > 0 && $completed === $total;

        if ($complete) {
            return __('Location performance at a glance. Compare 1 day, 7 days, 3 months, 6 months, and 12 months.');
        }

        return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }
}
