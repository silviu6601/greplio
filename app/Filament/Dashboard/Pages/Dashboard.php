<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Widgets\GreplioAttentionWidget;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Filament\Dashboard\Widgets\ReviewOperationsOverviewWidget;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected static ?int $navigationSort = 10;

    public static function getNavigationLabel(): string
    {
        return __('Command Center');
    }

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return [
            GreplioGettingStartedWidget::class,
            ReviewOperationsOverviewWidget::class,
            GreplioAttentionWidget::class,
        ];
    }

    public function getSubheading(): ?string
    {
        return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
    }

    public function getTitle(): string
    {
        return __('Command Center');
    }
}
