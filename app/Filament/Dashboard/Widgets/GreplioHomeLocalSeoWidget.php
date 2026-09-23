<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\LocalSeo\LocalSeoHealthService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 36B — portfolio Google presence summary: one compact row per location
 * from the canonical Local SEO health contract. No numeric score.
 */
class GreplioHomeLocalSeoWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-home-local-seo';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 10;

    protected static bool $isLazy = false;

    /** Step 36B.2 — these sections always own a full row. */
    public function getColumnSpan(): int|string|array
    {
        return 'full';
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * Step 36B.2 — the portfolio health rows. When the location's top
     * opportunity is already represented in Needs your attention / Ready for
     * you, the row keeps the state and the opportunity text but does not repeat
     * the action; it offers neutral details navigation instead.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        $brief = app(DashboardOrchestrationService::class)
            ->brief($tenant, auth()->user());
        $represented = (array) ($brief['represented_actions'] ?? []);

        return array_map(function (array $row) use ($represented, $tenant): array {
            $key = ($row['location_id'] ?? 0).'|'.($row['canonical_owner'] ?? '');

            if (in_array($key, $represented, true)) {
                $row['top_opportunity_already_listed'] = true;
                $row['cta_label'] = __('View health');
                $row['cta_url'] = GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $tenant);
            }

            return $row;
        }, app(LocalSeoHealthService::class)->portfolio($tenant));
    }
}
