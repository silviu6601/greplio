<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GreplioAttentionWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\ReviewOperationsOverviewWidget;
use App\Filament\Dashboard\Widgets\TodaysPrioritiesWidget;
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
        return [
            GreplioGettingStartedWidget::class,
            ReviewOperationsOverviewWidget::class,
            GreplioAttentionWidget::class,
            TodaysPrioritiesWidget::class,
        ];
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
            return __('Monitoring is active. Review urgent risks, pending replies, staff tasks, and growth opportunities.');
        }

        return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }
}
