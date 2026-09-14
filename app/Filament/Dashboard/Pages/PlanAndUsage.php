<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\AgencyProvisioningService;
use App\Services\Greplio\Billing\GreplioCommercialReadinessService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\Billing\LocationEntitlementService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 18A — one coherent customer-facing PLAN & USAGE surface.
 *
 * Read-only canonical state; never calls a payment provider on render.
 * Deep links to the existing SaaSykit checkout for upgrades. No opaque
 * billing codes and no invented paid status.
 */
class PlanAndUsage extends Page implements HasActions
{
    use HasPageHelp;
    use InteractsWithActions;

    protected string $pageHelpKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    /** Step 24H.3 — surfaced inside Plan & Billing; route preserved. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.plan-and-usage';

    public function getHeading(): string|Htmlable
    {
        return __('Plan & Usage');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Plan & Usage');
    }

    public function getSubheading(): string|Htmlable
    {
        return $this->subheadingWithHelp(__('Your current plan, included capabilities, and usage limits. No billing codes.'));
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
            TenancyPermissionConstants::PERMISSION_VIEW_SUBSCRIPTIONS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function usage(): array
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return ['no_tenant' => true];
        }

        $entitlements = app(GreplioEntitlementService::class);
        $readiness = app(GreplioCommercialReadinessService::class)->readiness($tenant);
        $resolved = $entitlements->resolve($tenant);
        $plan = $this->currentPlan($tenant, $resolved['plan_id']);

        return [
            'readiness' => $readiness,
            'entitlement' => $resolved,
            'current_plan' => $plan !== null ? [
                'name' => (string) $plan->product?->name,
                'slug' => (string) $plan->slug,
                'product_slug' => (string) $plan->product?->slug,
            ] : null,
            'upgrade_targets' => $this->upgradeTargets($tenant, $resolved['max_locations']),
            'location_capacity' => app(LocationEntitlementService::class)->summary($tenant),
            'can_provision_agency' => $this->canProvisionAgency(),
            'no_opaque_score' => true,
        ];
    }

    public function createAgencyAction(): Action
    {
        return Action::make('createAgency')
            ->label(__('Create agency account'))
            ->schema([
                TextInput::make('agency_name')
                    ->label(__('Agency name'))
                    ->required()
                    ->maxLength(120),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();
                if ($user === null || ! $this->canProvisionAgency()) {
                    return;
                }
                $agency = app(AgencyProvisioningService::class)->createForUser(
                    $user,
                    (string) ($data['agency_name'] ?? ''),
                    (string) $user->email,
                );
                Notification::make()
                    ->title(__('Agency account created.'))
                    ->body(__('You are the owner. Configure branding, invite staff, and link clients from the agency panel.'))
                    ->success()
                    ->send();
                $this->redirect(route('filament.agency.pages.agency-settings'));
            });
    }

    private function canProvisionAgency(): bool
    {
        $user = auth()->user();
        if ($user === null || app(AgencyAccessService::class)->agencyForUser($user) !== null) {
            return false;
        }

        return (bool) config('greplio-entitlements.dev_unlock_all', false);
    }

    private function currentPlan(Tenant $tenant, ?int $planId): ?Plan
    {
        if ($planId === null) {
            return null;
        }

        return Plan::query()
            ->where('id', $planId)
            ->with('product')
            ->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function upgradeTargets(Tenant $tenant, ?int $currentMax): array
    {
        $products = Plan::query()
            ->whereHas('product', fn ($query) => $query->where('slug', 'like', 'greplio-%'))
            ->where('is_active', true)
            ->with('product')
            ->get()
            ->filter(function (Plan $plan) use ($currentMax): bool {
                $max = $this->planMaxLocations($plan);

                return $currentMax === null || $max > $currentMax;
            })
            ->sortBy(fn (Plan $plan): int => $this->planMaxLocations($plan))
            ->values();

        return $products->map(fn (Plan $plan): array => [
            'plan_name' => (string) $plan->product?->name,
            'plan_slug' => (string) $plan->slug,
            'max_locations' => $this->planMaxLocations($plan),
            'checkout_url' => route('checkout.subscription', ['planSlug' => $plan->slug]),
        ])->all();
    }

    private function planMaxLocations(Plan $plan): int
    {
        $productSlug = (string) $plan->product?->slug;
        $catalogMax = config('greplio-entitlements.bundles.'.$productSlug.'.limits.max_locations');
        if ($catalogMax !== null) {
            return (int) $catalogMax;
        }

        $raw = $plan->product?->metadata['max_locations'] ?? 0;
        if (is_string($raw) && in_array(strtolower($raw), ['unlimited', 'enterprise'], true)) {
            return 0;
        }

        return (int) $raw;
    }
}
