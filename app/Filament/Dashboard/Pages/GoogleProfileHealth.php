<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use UnitEnum;

class GoogleProfileHealth extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'google_profile_health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation Overview';

    protected static ?int $navigationSort = 35;

    protected string $view = 'filament.dashboard.pages.google-profile-health';

    public static function getNavigationLabel(): string
    {
        return __('Google Profile Health');
    }

    public function getTitle(): string
    {
        return __('Google Profile Health');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('What is missing, stale, or incomplete on your Google Business Profiles.'));
    }

    /**
     * @return Collection<int, array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}>
     */
    public function issues(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return app(GoogleProfileHealthService::class)->issuesForTenant((int) $tenant->id, auth()->user(), $tenant);
    }

    public function createGooglePostUrl(): string
    {
        return GooglePostResource::getUrl('create');
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }
}
