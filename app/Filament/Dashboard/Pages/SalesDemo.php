<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Tenant;
use App\Services\Greplio\Demo\GreplioDemoBusinessService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\RedirectResponse;
use UnitEnum;

/**
 * Step 21A — first-class sales demo entry point.
 *
 * Prospects who are not ready to connect a real Google Business Profile can
 * open a clearly labeled sample workspace. Provisioning is explicit (button
 * click), idempotent and never touches the user's real tenants.
 */
class SalesDemo extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    /** Step 24H.3 — surfaced inside Help & Setup (lifecycle-aware); route preserved. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Help';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.dashboard.pages.sales-demo';

    public static function getNavigationLabel(): string
    {
        return __('Explore the demo');
    }

    public function getTitle(): string
    {
        return __('Explore the Greplio demo');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('See Greplio on a clearly labeled sample business before you connect Google. Sample data only — external actions are blocked.');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function demoState(): ?array
    {
        $user = auth()->user();
        $tenant = Filament::getTenant();
        if ($user === null || $tenant === null) {
            return null;
        }
        $service = app(GreplioDemoBusinessService::class);
        $demo = $service->demoTenantFor($user);

        return [
            'provisioned' => $demo !== null,
            'demo_url' => $demo !== null ? Dashboard::getUrl([], true, 'dashboard', tenant: $demo) : null,
            'demo_tenant_name' => $demo?->name,
            'path' => $demo !== null ? $this->demoPath($demo) : [],
        ];
    }

    /**
     * @return array<int, array{label: string, url: string}>
     */
    private function demoPath(Tenant $demo): array
    {
        return [
            ['label' => __('Demo dashboard'), 'url' => Dashboard::getUrl([], true, 'dashboard', tenant: $demo)],
            ['label' => __('Reviews'), 'url' => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $demo)],
            ['label' => __('Google Profile Health'), 'url' => GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $demo)],
            ['label' => __('Google Posts'), 'url' => GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $demo)],
            ['label' => __('Local Visibility'), 'url' => LocalVisibility::getUrl([], true, 'dashboard', tenant: $demo)],
            ['label' => __('Manager & next best action'), 'url' => Overview::getUrl([], true, 'dashboard', tenant: $demo)],
            ['label' => __('HQ Intelligence'), 'url' => HqIntelligence::getUrl([], true, 'dashboard', tenant: $demo)],
            ['label' => __('Outcomes (Growth & Issues)'), 'url' => GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $demo)],
        ];
    }

    public function openDemo(): RedirectResponse
    {
        $user = auth()->user();
        if ($user === null) {
            return redirect()->to('/login');
        }

        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);

        return redirect()->to(Dashboard::getUrl([], true, 'dashboard', tenant: $demo));
    }

    public function realBusinessUrl(): string
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            ? LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant)
            : '/dashboard';
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
