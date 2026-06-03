<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\TenancyPermissionConstants;
use App\Services\Greplio\ReviewOperationsMetricsService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ReviewOperationsOverviewWidget extends BaseWidget
{
    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $metrics = app(ReviewOperationsMetricsService::class)->metricsForTenant(Filament::getTenant());

        return [
            Stat::make(__('Total Reviews'), $metrics['total_reviews'])
                ->description(__('All reviews for this workspace')),
            Stat::make(__('New This Week'), $metrics['new_reviews_this_week'])
                ->description(__('Reviews synced this week')),
            Stat::make(__('Unanswered'), $metrics['unanswered_reviews'])
                ->description(__('Reviews without an owner reply'))
                ->color($metrics['unanswered_reviews'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Open Risk Alerts'), $metrics['open_risk_alerts'])
                ->description(__('Risk alerts still open'))
                ->color($metrics['open_risk_alerts'] > 0 ? 'danger' : 'success'),
            Stat::make(__('Needs Approval'), $metrics['reply_drafts_needing_approval'])
                ->description(__('Reply drafts awaiting review'))
                ->color($metrics['reply_drafts_needing_approval'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Average Rating'), number_format($metrics['average_rating'], 2))
                ->description(__('Average review rating')),
            Stat::make(__('Risky Reviews'), $metrics['risky_reviews'])
                ->description(__('Reviews currently flagged as risky'))
                ->color($metrics['risky_reviews'] > 0 ? 'danger' : 'success'),
        ];
    }

    public static function canView(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }
}
