<?php

namespace App\Filament\Dashboard\Pages;

use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SetupGreplio extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static string|UnitEnum|null $navigationGroup = 'Start Here';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.dashboard.pages.setup-greplio';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Setup Greplio');
    }

    public function getTitle(): string
    {
        return __('Setup Greplio');
    }

    public function getSubheading(): ?string
    {
        return __('Follow the required and optional steps to start monitoring your first location.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Start Here'),
            __('Setup Greplio'),
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, completed: int, total: int, percent: int, next: array<string, mixed>|null, owner_setup: bool}|null
     */
    public function setupData(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return null;
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();

        return [
            'items' => $items,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next' => collect($items)->firstWhere('completed', false),
            'owner_setup' => $service->isOwnerSetupUser($tenant, $user),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
