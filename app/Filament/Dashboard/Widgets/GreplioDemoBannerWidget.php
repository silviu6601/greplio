<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\Tenant;
use App\Services\Greplio\Activation\GreplioActivationJourneyService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 21A — demo workspace banner.
 *
 * Visible only inside is_demo tenants. It keeps the sample-data label and the
 * conversion CTA in front of every real product surface so demo rows can
 * never be mistaken for a real customer business.
 */
class GreplioDemoBannerWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-demo-banner-widget';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>|null
     */
    public function demoContext(): ?array
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null || ! (bool) $tenant->is_demo) {
            return null;
        }

        $journey = app(GreplioActivationJourneyService::class)->journeyFor($tenant, $user);

        return [
            'tenant_name' => (string) $tenant->name,
            'cta_label' => $journey['primary_cta']['label'] ?? __('Set up my real business'),
            'cta_url' => $journey['primary_cta']['url'] ?? null,
            'is_demo' => true,
        ];
    }

    public static function canView(): bool
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        return $tenant?->is_demo === true
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
