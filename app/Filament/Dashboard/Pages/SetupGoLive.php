<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GreplioSetupProfile;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Invitation;
use App\Models\ReputationTask;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\GoLive\GreplioActivationService;
use App\Services\Greplio\GoLive\GreplioBulkLocationImportService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\Greplio\GoLive\GreplioSetupProfileService;
use App\Services\Greplio\ReputationSources\GreplioMultiSourceReputationService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 12A — one coherent SETUP & GO-LIVE surface.
 *
 * Portfolio readiness for new AND existing tenants. Read-only render (zero
 * writes); every configuration change happens from an explicit action.
 */
class SetupGoLive extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'setup_go_live';

    /**
     * Step 24H.2 — activation parity reached: Locations owns add/import,
     * business settings, responsible people and Go live. The page stays
     * routable for compatibility but is no longer a navigation destination.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.setup-go-live';

    public string $profile = GreplioSetupProfile::MANAGED;

    public bool $confirmedExternalAutonomy = false;

    public ?int $defaultOperationsOwnerUserId = null;

    public string $csvContent = '';

    /** @var array<string, mixed>|null */
    public ?array $importPreview = null;

    /** @var array<string, mixed>|null */
    public ?array $importResult = null;

    public static function getNavigationLabel(): string
    {
        return __('Setup & Go-Live');
    }

    public function getTitle(): string
    {
        return __('Setup & Go-Live');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Get your portfolio running: locations, owners, connections, automation, and activation in one place.'));
    }

    public function mount(): void
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return;
        }

        $this->defaultOperationsOwnerUserId = $tenant->operations_default_owner_user_id;
        $this->profile = $tenant->setup_profile ?? GreplioSetupProfile::MANAGED;
    }

    /**
     * @return array<string, mixed>
     */
    public function readiness(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return ['portfolio_state' => 'not_started', 'total_locations' => 0];
        }

        $locationIds = app(LocationAccessService::class)->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        return app(GreplioGoLiveReadinessService::class)->tenantReadiness($tenant, $locationIds);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return [];
        }

        $user = auth()->user();
        $locationIds = $user !== null
            ? app(LocationAccessService::class)->accessibleLocationIds($user, $tenant)->map(fn (int|string $id): int => (int) $id)->values()->all()
            : [];

        return [
            'readiness' => $this->readiness(),
            'multi_source' => app(GreplioMultiSourceReputationService::class)->portfolioReputation($tenant, $locationIds),
            'unassigned_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('source', 'business_issue')
                ->whereNull('assigned_to_user_id')
                ->whereIn('status', ['open', 'in_progress', 'overdue'])
                ->count(),
            'invitations_pending' => Invitation::query()->where('tenant_id', $tenant->id)->where('status', 'pending')->count(),
            'autonomy_proposal' => app(GreplioSetupProfileService::class)->propose($this->profile),
            'go_live_state' => $tenant->go_live_state,
            'go_live_at' => $tenant->go_live_at?->toDateTimeString(),
            'tenant_users' => $tenant->users()->orderBy('users.name')->get(['users.id as id', 'users.name', 'users.email'])->map(fn ($u): array => ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email])->all(),
        ];
    }

    public function previewImport(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return;
        }

        $this->importPreview = app(GreplioBulkLocationImportService::class)->preview($tenant, $this->csvContent, $user);
        $this->importResult = null;
    }

    public function importLocations(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null || $this->importPreview === null) {
            Notification::make()->title(__('Preview the import first'))->danger()->send();

            return;
        }

        $this->importResult = app(GreplioBulkLocationImportService::class)->import($tenant, $this->csvContent, $user);
        $this->importPreview = null;
        $this->csvContent = '';
        Notification::make()->title(__('Locations imported'))->success()->send();
    }

    public function applyProfile(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return;
        }

        $result = app(GreplioSetupProfileService::class)->apply(
            $tenant,
            $user,
            $this->profile,
            $this->confirmedExternalAutonomy,
            $this->defaultOperationsOwnerUserId,
        );

        Notification::make()
            ->title($result['applied'] ? __('Profile applied') : __('Confirmation required'))
            ->body($result['reason'] ?? null)
            ->{$result['applied'] ? 'success' : 'warning'}()
            ->send();
    }

    public function activate(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null) {
            return;
        }

        $result = app(GreplioActivationService::class)->activate($tenant, $user);
        Notification::make()->title($result['message'])->info()->send();
    }

    public function configureNotifications(): void
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return;
        }

        app(AlertNotificationPreferenceService::class)->createDefaultInAppPreferences($tenant);
        Notification::make()->title(__('Notification preferences configured'))->success()->send();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function locationOptions(): array
    {
        return collect(LocationScopedDashboardResource::locationOptions())->map(fn (string $name, mixed $id): array => [
            'id' => (int) $id,
            'name' => $name,
        ])->values()->all();
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        );
    }
}
