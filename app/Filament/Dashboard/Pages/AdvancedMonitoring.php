<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class AdvancedMonitoring extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'advanced_monitoring';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    /** Step 24H.3 — operator/support diagnostics, not customer navigation. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 70;

    protected string $view = 'filament.dashboard.pages.advanced-monitoring';

    public static function getNavigationLabel(): string
    {
        return __('Advanced Monitoring');
    }

    public function getTitle(): string
    {
        return __('Advanced Monitoring');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Check whether monitoring is working and what changed recently.'));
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

    /** @return array<string, mixed> */
    public function reviewHealth(): array
    {
        $tenantId = Filament::getTenant()?->id;
        $maxAgeHours = 30;
        $threshold = now()->subHours($maxAgeHours);

        $latestAt = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');

        $latestSync = DB::table('review_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('finished_at');

        $last24h = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestAt === null || Carbon::parse($latestAt)->lt($threshold);
        $status = $latestAt === null ? 'no_data' : ($stale ? 'stale' : 'healthy');

        return [
            'status' => $status,
            'stale' => $stale,
            'latest_at' => $latestAt,
            'latest_sync_at' => $latestSync,
            'imported_24h' => $last24h,
            'action' => $stale ? __('Import may have missed a scheduled run.') : ($last24h > 0 ? __('Recent imports found.') : __('No new reviews today.')),
        ];
    }

    /** @return array<string, mixed> */
    public function profileHealth(): array
    {
        $tenantId = Filament::getTenant()?->id;
        $maxAgeHours = 30;
        $threshold = now()->subHours($maxAgeHours);

        $latestAt = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');

        $latestSync = DB::table('business_profile_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('finished_at');

        $last24h = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestAt === null || Carbon::parse($latestAt)->lt($threshold);
        $status = $latestAt === null ? 'no_data' : ($stale ? 'stale' : 'healthy');

        return [
            'status' => $status,
            'stale' => $stale,
            'latest_at' => $latestAt,
            'latest_sync_at' => $latestSync,
            'imported_24h' => $last24h,
            'action' => $stale ? __('Profile import may have missed a scheduled run.') : ($last24h > 0 ? __('Recent imports found.') : __('No new snapshots today.')),
        ];
    }

    /** @return array<string, mixed> */
    public function liveCheckHealth(): array
    {
        $tenantId = Filament::getTenant()?->id;
        $maxAgeHours = 30;
        $threshold = now()->subHours($maxAgeHours);

        $latest = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('updated_at')
            ->first();

        $latestAt = $latest?->last_checked_at ?? $latest?->updated_at;
        $latestStatus = $latest?->status ?? null;

        $stale = $latestAt === null || Carbon::parse($latestAt)->lt($threshold);
        $status = $latestAt === null ? 'no_data' : ($stale ? 'stale' : ($latestStatus === 'failed' ? 'failing' : 'healthy'));

        return [
            'status' => $status,
            'stale' => $stale,
            'latest_at' => $latestAt,
            'latest_status' => $latestStatus,
            'action' => $stale ? __('Live checks may be stale. Check scheduling.') : ($latestStatus === 'failed' ? __('Last check failed.') : __('Recent check found.')),
        ];
    }

    /** @return array<string, mixed> */
    public function policyCacheHealth(): array
    {
        $snapshot = $this->googlePolicySnapshot();
        $sourceStatus = $snapshot['policy_source_status'] ?? 'missing';

        return [
            'status' => $sourceStatus,
            'label' => match ($sourceStatus) {
                'live_cached' => __('Live Cached'),
                'stale_cached' => __('Stale Cache'),
                'static_fallback' => __('Static Fallback'),
                default => __('Unknown'),
            },
            'badge' => match ($sourceStatus) {
                'live_cached' => 'healthy',
                'stale_cached' => 'warning',
                'static_fallback' => 'fallback',
                default => 'failing',
            },
            'action' => $sourceStatus === 'static_fallback'
                ? __('Using bundled policy rules. Live refresh not enabled or failed.')
                : ($sourceStatus === 'stale_cached' ? __('Cache stale. Refresh recommended.') : __('Cache is current.')),
            'fallback_acceptable' => $sourceStatus === 'static_fallback',
        ];
    }

    private function formatTimestamp(?string $value): string
    {
        if ($value === null) {
            return __('never');
        }

        return Carbon::parse($value)->diffForHumans();
    }
}
