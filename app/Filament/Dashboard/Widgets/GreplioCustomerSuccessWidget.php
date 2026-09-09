<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Tenant;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSuccessLoopService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 22A — compact "Since Greplio went live" dashboard block for LIVE (and
 * demo) tenants. Pure reads from persisted summaries/managers; zero AI, zero
 * provider calls, zero writes on render.
 */
class GreplioCustomerSuccessWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-customer-success-widget';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    public function successState(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if (! $tenant instanceof Tenant || $user === null) {
            return [];
        }

        $state = app(GreplioCustomerSuccessLoopService::class)->stateFor($tenant, $user);
        $state['demo'] = (bool) $tenant->is_demo;

        return $state;
    }

    public function summaryUrl(): ?string
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            ? CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant)
            : null;
    }

    public function reviewsUrl(): ?string
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            ? ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant)
            : null;
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        if (! $tenant instanceof Tenant || auth()->user()?->canAccessTenant($tenant) !== true) {
            return false;
        }

        if ((bool) $tenant->is_demo) {
            return true;
        }

        return in_array($tenant->go_live_state, ['live', 'live_with_exceptions'], true);
    }
}
