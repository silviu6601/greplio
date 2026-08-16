<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\TenancyPermissionConstants;
use App\Services\Greplio\BundleSocial\SocialCoverageService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class SocialCoverageWidget extends Widget
{
    protected static ?int $sort = 60;

    protected static bool $isLazy = false;

    protected string $view = 'filament.dashboard.widgets.social-coverage';

    public function coverage(): array
    {
        return app(SocialCoverageService::class)->forTenant(Filament::getTenant());
    }

    public static function canView(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        );
    }
}
