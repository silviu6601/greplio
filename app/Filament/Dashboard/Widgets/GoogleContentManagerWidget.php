<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Tenant;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GoogleContentManagerService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GoogleContentManagerWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.google-content-manager-widget';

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

        $locationIds = app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        return app(GoogleContentManagerService::class)->briefFor($tenant, $user, $locationIds);
    }

    public function googlePostsUrl(?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        return GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
