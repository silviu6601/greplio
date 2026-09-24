<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Tenant;
use App\Services\Greplio\ReviewManagerBriefService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class ReviewManagerWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.review-manager-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array<string, mixed>
     */
    public function briefing(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        return app(ReviewManagerBriefService::class)->briefFor($tenant, $user);
    }

    public function linkUrl(string $key, ?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        return match ($key) {
            'reviews' => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            /*
             * Step 26B.1 / Step 38A.1 — the manager-facing backlog is the
             * Customer Issues business-problem board. Neither the legacy Risk
             * Alerts list nor the review-level history table is a customer
             * destination while Customer Issues owns the workflow.
             */
            'risk_alerts' => config('services.greplio.customer_issues.enabled', true)
                ? CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant)
                : ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'reportable' => ReviewReportabilityAnalysisResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            default => null,
        };
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
