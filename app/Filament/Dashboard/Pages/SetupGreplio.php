<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\LocationOnboardingProgressService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

class SetupGreplio extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'setup_greplio';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    /** Step 24H.3 — surfaced inside Help & Setup; route preserved. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Help';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.setup-greplio';

    public static function getNavigationLabel(): string
    {
        return __('Setup Greplio');
    }

    public function getTitle(): string
    {
        return __('Setup Greplio');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Follow the required and optional steps to start monitoring your first location.'));
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            GreplioDocumentation::getUrl() => __('Help'),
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

    /**
     * @return array{rows: array<int, array<string, mixed>>, connected: int, read_only: int, social_accounts_url: string, locations_url: string}|null
     */
    public function dualProviderSetup(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return null;
        }

        $progress = app(LocationOnboardingProgressService::class)->forTenant($tenant);

        return [
            'rows' => $progress['rows'],
            'connected' => $progress['connected'],
            'read_only' => $progress['read_only'],
            'social_accounts_url' => SocialDestinationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'locations_url' => LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
