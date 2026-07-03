<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Widgets;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ReviewRiskAlertTriageOverview extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $stats = ReviewRiskAlertResource::triageSummaryStats();

        return [
            Stat::make(__('Critical open'), $stats['critical_open'])
                ->description(__('Highest-risk reviews still open'))
                ->color($stats['critical_open'] > 0 ? 'danger' : 'gray'),
            Stat::make(__('High open'), $stats['high_open'])
                ->description(__('High-priority reviews still open'))
                ->color($stats['high_open'] > 0 ? 'warning' : 'gray'),
            Stat::make(__('Needs attention'), $stats['needs_attention'])
                ->description(__('Open risky reviews'))
                ->color($stats['needs_attention'] > 0 ? 'primary' : 'gray'),
            Stat::make(__('Handled'), $stats['handled'])
                ->description(__('No longer open'))
                ->color($stats['handled'] > 0 ? 'success' : 'gray'),
        ];
    }

    public static function canView(): bool
    {
        return ReviewRiskAlertResource::canAccess();
    }
}
