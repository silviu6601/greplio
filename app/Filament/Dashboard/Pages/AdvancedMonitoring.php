<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class AdvancedMonitoring extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.dashboard.pages.advanced-monitoring';

    public static function getNavigationLabel(): string
    {
        return __('Advanced Monitoring');
    }

    public function getTitle(): string
    {
        return __('Advanced Monitoring');
    }

    public function getSubheading(): ?string
    {
        return __('Check whether monitoring is working and what changed recently.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Settings'),
            __('Advanced Monitoring'),
        ];
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    public function reviewImportHistoryUrl(): string
    {
        return ReviewSyncRunResource::getUrl('index');
    }

    public function googleProfileDataUpdatesUrl(): string
    {
        return BusinessProfileSyncRunResource::getUrl('index');
    }

    public function googleLiveChecksUrl(): string
    {
        return GoogleLiveCheckResource::getUrl('index');
    }

    /** @return array<string, mixed> */
    public function googlePolicySnapshot(): array
    {
        return app(GoogleReviewPolicySourceService::class)->snapshot();
    }

    /** @return array<int, array<string, mixed>> */
    public function googlePolicyChangeLog(): array
    {
        return app(GoogleReviewPolicySourceService::class)->changeLog();
    }
}
