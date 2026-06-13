<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ReviewOperationsOverviewWidget extends BaseWidget
{
    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            Filament::getTenant(),
            LocationScopedDashboardResource::locationIds()->map(fn (int|string $id): int => (int) $id)->all(),
        );
        $stats = $metrics['stats'];
        $googleRating = $stats['canonical_average_rating'] === null
            ? __('Waiting for Business Profile sync')
            : number_format((float) $stats['canonical_average_rating'], 2);
        $googleReviews = $metrics['metadata']['data_source'] === 'no_data'
            ? __('Waiting for sync')
            : number_format((int) $stats['canonical_total_reviews']);

        return [
            Stat::make(__('Google rating'), $googleRating)
                ->description(__('Official profile rating · Business Profile snapshot')),
            Stat::make(__('Google total reviews'), $googleReviews)
                ->description(__('Official profile review count · Business Profile snapshot')),
            Stat::make(__('New This Week'), $stats['new_reviews_in_period'])
                ->description(__('Synced during selected period · Synced reviews')),
            Stat::make(__('Unanswered'), $stats['unanswered_reviews'])
                ->description(__('Reviews without an owner reply · Synced reviews'))
                ->color($stats['unanswered_reviews'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Open Risk Alerts'), $stats['open_risk_alerts'])
                ->description(__('Risk alerts still open · Synced review analysis'))
                ->color($stats['open_risk_alerts'] > 0 ? 'danger' : 'success'),
            Stat::make(__('Pending Reply Drafts'), $stats['pending_reply_drafts'])
                ->description(__('Requires human review · Drafts'))
                ->color($stats['pending_reply_drafts'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Open Staff Tasks'), $stats['open_staff_tasks'])
                ->description(__('Follow-up work that is still open · Staff tasks'))
                ->color($stats['open_staff_tasks'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Profile Sync Status'), str($stats['profile_sync_status'])->headline()->toString())
                ->description(__('Official profile data · Business Profile snapshot')),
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
