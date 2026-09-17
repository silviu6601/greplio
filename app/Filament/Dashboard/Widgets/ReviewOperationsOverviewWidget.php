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
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            Filament::getTenant(),
            LocationScopedDashboardResource::locationIds()->map(fn (int|string $id): int => (int) $id)->all(),
        );
        $stats = $metrics['stats'];
        $googleRating = $stats['canonical_average_rating'] === null
            ? __('Waiting for Google profile data')
            : number_format((float) $stats['canonical_average_rating'], 2);
        $googleReviews = $metrics['metadata']['data_source'] === 'no_data'
            ? __('Waiting for Google profile data')
            : number_format((int) $stats['canonical_total_reviews']);

        return [
            Stat::make(__('Google rating'), $googleRating)
                ->description(__('From latest Google profile data')),
            Stat::make(__('Google total reviews'), $googleReviews)
                ->description(__('From latest Google profile data')),
            Stat::make(__('New This Week'), $stats['new_reviews_in_period'])
                ->description(__('Reviews synced this week')),
            Stat::make(__('Unanswered'), $stats['unanswered_reviews'])
                ->description(__('Reviews without an owner reply'))
                ->color($stats['unanswered_reviews'] > 0 ? 'warning' : 'success'),
            /*
             * Step 26B — the customer-facing backlog is Customer Issues. The
             * legacy alert count stays available for reports and health scoring
             * and is shown again if the rollback switch turns Customer Issues off.
             */
            ...(config('services.greplio.customer_issues.enabled', true)
                ? [Stat::make(__('Customer issues needing attention'), $stats['open_customer_issues'])
                    ->description(__('Open customer issues from recent feedback'))
                    ->color($stats['open_customer_issues'] > 0 ? 'warning' : 'success')]
                : [Stat::make(__('Open Risk Alerts'), $stats['open_risk_alerts'])
                    ->description(__('Risk alerts still open'))
                    ->color($stats['open_risk_alerts'] > 0 ? 'danger' : 'success')]),
            Stat::make(__('Pending Reply Drafts'), $stats['pending_reply_drafts'])
                ->description(__('AI-assisted drafts waiting for human review'))
                ->color($stats['pending_reply_drafts'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Open Staff Tasks'), $stats['open_staff_tasks'])
                ->description(__('Follow-up work that is still open'))
                ->color($stats['open_staff_tasks'] > 0 ? 'warning' : 'success'),
            Stat::make(__('QR scans'), number_format((int) ($stats['qr_total_scans'] ?? 0)))
                ->description(__('Total scans from review QR assets'))
                ->icon('heroicon-o-qr-code'),
            Stat::make(__('Review requests sent'), number_format((int) ($stats['review_requests_total_sent'] ?? 0)))
                ->description(__('Requests sent from Greplio'))
                ->icon('heroicon-o-envelope'),
            Stat::make(__('Failed requests'), number_format((int) ($stats['review_requests_total_failed'] ?? 0)))
                ->description(__('Review requests that failed to send'))
                ->icon('heroicon-o-exclamation-triangle')
                ->color($stats['review_requests_total_failed'] > 0 ? 'warning' : 'success'),
            Stat::make(__('Google monitoring status'), str($stats['profile_sync_status'])->headline()->toString())
                ->description(__('Google profile data import status')),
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
