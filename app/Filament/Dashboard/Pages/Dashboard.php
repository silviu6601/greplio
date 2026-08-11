<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GreplioAttentionWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\ReviewOperationsOverviewWidget;
use App\Filament\Dashboard\Widgets\TodaysPrioritiesWidget;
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
        return $this->subheadingWithHelp(__('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.'));
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
        ];
    }
}
