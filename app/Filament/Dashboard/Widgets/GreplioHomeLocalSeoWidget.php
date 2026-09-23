<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\Tenant;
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

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        return app(LocalSeoHealthService::class)->portfolio($tenant);
    }
}
