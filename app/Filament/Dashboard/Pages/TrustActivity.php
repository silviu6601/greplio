<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GreplioActionType;
use App\Constants\GreplioTrustEventType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Step 10A — one coherent Trust & Activity surface.
 *
 * Read-only append-only timeline. Zero provider calls, zero AI, zero writes
 * on render. Filtered by accessible locations; never exposes PII/secrets.
 */
class TrustActivity extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'trust_activity';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    /** Step 24H.3 — audit history is support/admin access; records preserved. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Activity';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.trust-activity';

    public ?string $filterActionType = null;

    public ?string $filterEventType = null;

    public ?string $filterActorType = null;

    public int $filterDays = 30;

    public static function getNavigationLabel(): string
    {
        return __('Trust & Activity');
    }

    public function getTitle(): string
    {
        return __('Trust & Activity');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('A factual history of what Greplio observed, prepared, approved, executed, and verified. No confidence scores — real lifecycle facts.'));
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
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return ['records' => collect(), 'filters' => []];
        }

        $locationIds = app(LocationAccessService::class)->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $records = app(GreplioTrustRecordService::class)->timeline(
            $tenant,
            $locationIds,
            $this->filterActionType,
            $this->filterEventType,
            $this->filterActorType,
            max(1, min(365, $this->filterDays)),
        );

        return [
            'records' => $records,
            'filters' => [
                'action_types' => GreplioActionType::options(),
                'event_types' => GreplioTrustEventType::options(),
                'actor_types' => [
                    'greplio' => __('Greplio'),
                    'user' => __('Human'),
                    'provider' => __('Provider'),
                    'system' => __('System'),
                ],
            ],
            'count' => $records->count(),
        ];
    }

    /**
     * @return Collection<int, mixed>
     */
    public function timeline(): Collection
    {
        return collect($this->summary()['records']);
    }
}
