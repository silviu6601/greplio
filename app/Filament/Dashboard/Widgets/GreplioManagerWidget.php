<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\GreplioManagerBriefService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GreplioManagerWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-manager-widget';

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

        return app(GreplioManagerBriefService::class)->briefFor($tenant, $user);
    }

    public function linkUrl(string $key, ?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        return self::linkUrlFor($key, $tenant);
    }

    /**
     * Step 23A — shared deep-link resolver for manager/Next Best Action keys
     * (used by the monthly value review surface as well).
     */
    public static function linkUrlFor(string $key, Tenant $tenant): ?string
    {
        return match ($key) {
            'reviews' => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            /*
             * Step 26B.1 / Step 38A.1 — manager briefs point at the Customer
             * Issues business-problem board, not the legacy Risk Alerts list or
             * the review-level history table. See ReviewManagerWidget::linkUrl().
             */
            'risk_alerts' => config('services.greplio.customer_issues.enabled', true)
                ? CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant)
                : ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'reportable' => ReviewReportabilityAnalysisResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'google_posts' => GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            /*
             * Step 29A — "suggestions" now resolves to Content Ideas when the
             * canonical workflow is on, so no customer link lands on a hidden
             * legacy page.
             */
            'suggestions' => app(ContentOpportunityPoolService::class)->enabled()
                ? ContentIdeas::getUrl([], true, 'dashboard', tenant: $tenant)
                : LocationSeoSuggestionResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'profile_health' => GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $tenant),
            'local_visibility' => LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant),
            'growth_and_issues' => GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $tenant),
            'locations' => LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'staff_tasks' => ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'add_location' => LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant),
            default => null,
        };
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
