<?php

namespace App\Services\Greplio\Activation;

use App\Constants\GreplioReadinessState;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Collection;

/**
 * Step 24H.1 — customer-facing activation read model.
 *
 * Presentation only: it normalizes the existing go-live readiness dimensions
 * and existing responsibility records into the natural first-time flow
 * (Add location → Connect Google → Responsible person → QR (recommended) →
 * Go live). No new schema, no writes, no provider calls, no AI.
 */
class LocationActivationSummaryService
{
    public const STATUS_READY = 'ready';

    public const STATUS_NEEDS_SETUP = 'needs_setup';

    public const STATUS_WAITING_FOR_DATA = 'waiting_for_data';

    public const STATUS_CONNECTION_ISSUE = 'connection_issue';

    public const STATUS_PAUSED = 'paused';

    /** @var array<int, array{status: string, label: string, color: string, responsible: string, next_label: ?string, next_url: ?string}> */
    private array $memoizedRows = [];

    /** @var array<int, bool> */
    private array $memoizedTenants = [];

    public function __construct(
        private readonly GreplioGoLiveReadinessService $readiness,
        private readonly TenantPermissionService $permissions,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_READY => __('Ready'),
            self::STATUS_NEEDS_SETUP => __('Needs setup'),
            self::STATUS_WAITING_FOR_DATA => __('Waiting for data'),
            self::STATUS_CONNECTION_ISSUE => __('Connection issue'),
            self::STATUS_PAUSED => __('Paused'),
        ];
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            self::STATUS_READY => 'success',
            self::STATUS_NEEDS_SETUP => 'warning',
            self::STATUS_WAITING_FOR_DATA => 'info',
            self::STATUS_CONNECTION_ISSUE => 'danger',
            self::STATUS_PAUSED => 'gray',
            default => 'gray',
        };
    }

    /**
     * Full activation summary for one location (location detail + dashboard).
     *
     * @return array{status: string, label: string, color: string, reasons: array<int, string>, required: array<int, array<string, mixed>>, recommended: array<int, array<string, mixed>>, optional: array<int, array<string, mixed>>, next_action: ?array<string, string>, responsible_people: array<int, array{name: string, email: string, primary: bool}>, has_qr_asset: bool, google_connected: bool}
     */
    public function forLocation(Location $location): array
    {
        $readiness = $this->readiness->locationReadiness($location);
        $dimensions = $readiness['dimensions'] ?? [];

        $connected = ($dimensions['google_connection']['state'] ?? null) === GreplioReadinessState::READY;
        $monitoring = ($dimensions['review_data']['state'] ?? null) === GreplioReadinessState::READY;
        $ownerReady = ($dimensions['operations_owner']['state'] ?? null) === GreplioReadinessState::READY;
        $active = $location->status === LocationStatus::ACTIVE;
        $hasQrAsset = $this->hasQrAsset($location);

        $reasons = [];
        if (! $active) {
            $reasons[] = __('This location is paused.');
        }
        if (! $connected) {
            $reasons[] = __('Connect Google');
        }
        if (! $ownerReady) {
            $reasons[] = __('Responsible person missing');
        }
        if (! $monitoring && $active) {
            $reasons[] = __('Waiting for the first review data');
        }

        $status = $this->resolveStatus($active, $dimensions);

        $required = [
            $this->step(
                'location',
                __('Location added'),
                $active,
                __('This location exists in Greplio.'),
                __('Review location'),
                LocationResource::getUrl('index', [], true, 'dashboard', tenant: $location->tenant),
            ),
            $this->step(
                'monitoring',
                __('Monitoring'),
                $monitoring,
                $monitoring
                    ? __('Greplio is monitoring reviews and profile data for this location.')
                    : __('Greplio is starting monitoring. Reviews and profile data appear after the first sync.'),
                __('Open location'),
                LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant),
            ),
            $this->step(
                'google_connection',
                __('Connect Google'),
                $connected,
                $connected
                    ? __('Google is connected. Greplio can publish approved replies and posts.')
                    : __('Connect Google so Greplio can publish approved replies and posts.'),
                __('Connect Google'),
                LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $location->tenant),
            ),
            $this->step(
                'responsible_person',
                __('Responsible person'),
                $ownerReady,
                $ownerReady
                    ? __('Greplio knows who should handle important work for this location.')
                    : __('Choose who should receive important work for this location.'),
                __('Choose responsible person'),
                LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant),
            ),
        ];

        $recommended = [];
        if (! $hasQrAsset) {
            $recommended[] = $this->step(
                'qr_review_asset',
                __('Create a QR review sign'),
                false,
                __('Recommended — the simplest way to earn more genuine reviews. Not required to go live.'),
                __('Create QR review sign'),
                $this->qrCreateUrl($location),
            );
        }

        $optional = [
            $this->step(
                'review_requests',
                __('Review requests'),
                false,
                __('Optional — prepare email or SMS invitations once you are ready.'),
                __('Open Review Requests'),
                ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $location->tenant),
            ),
            $this->step(
                'notifications',
                __('Notification recipients'),
                false,
                __('Optional — choose who receives alerts and reports.'),
                __('Open Notifications'),
                AlertNotificationPreferenceResource::getUrl('index', [], true, 'dashboard', tenant: $location->tenant),
            ),
        ];

        $nextAction = null;
        foreach ($required as $step) {
            if ($step['done'] === false) {
                $nextAction = ['label' => (string) $step['action_label'], 'url' => (string) $step['action_url']];
                break;
            }
        }
        if ($nextAction === null && $recommended !== []) {
            $nextAction = ['label' => (string) $recommended[0]['action_label'], 'url' => (string) $recommended[0]['action_url']];
        }

        return [
            'status' => $status,
            'label' => self::statusOptions()[$status],
            'color' => self::statusColor($status),
            'reasons' => $reasons,
            'required' => $required,
            'recommended' => $recommended,
            'optional' => $optional,
            'next_action' => $nextAction,
            'responsible_people' => $this->responsiblePeopleForDisplay($location),
            'has_qr_asset' => $hasQrAsset,
            'google_connected' => $connected,
        ];
    }

    public function hasQrAsset(Location $location): bool
    {
        return ReviewRequestAsset::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->exists();
    }

    /**
     * Assign (or update) the responsible person for a location using the
     * existing location assignment model. Tenant/location scoped; returns
     * false when the person or location is outside the tenant.
     *
     * @param  array{is_primary?: bool, receives_alerts?: bool, receives_tasks?: bool, receives_reports?: bool}  $options
     */
    public function assignResponsiblePerson(Tenant $tenant, Location $location, int $userId, array $options = []): bool
    {
        if ((int) $location->tenant_id !== (int) $tenant->id) {
            return false;
        }

        $belongsToTenant = User::query()
            ->whereKey($userId)
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->exists();

        if ($userId <= 0 || ! $belongsToTenant) {
            return false;
        }

        $isPrimary = (bool) ($options['is_primary'] ?? false);

        if ($isPrimary) {
            LocationUserAssignment::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->update(['is_primary' => false]);
        }

        LocationUserAssignment::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'user_id' => $userId,
            ],
            [
                'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
                'is_primary' => $isPrimary,
                'receives_alerts' => (bool) ($options['receives_alerts'] ?? false),
                'receives_tasks' => (bool) ($options['receives_tasks'] ?? false),
                'receives_reports' => (bool) ($options['receives_reports'] ?? false),
            ],
        );

        return true;
    }

    /**
     * Memoized per-tenant lookup for table columns: the tenant's locations are
     * summarized once per request, then each row is a free array lookup.
     *
     * @return array{status: string, label: string, color: string, responsible: string, next_label: ?string, next_url: ?string}
     */
    public function statusFor(Location $location): array
    {
        $tenantId = (int) $location->tenant_id;

        if (! isset($this->memoizedTenants[$tenantId])) {
            $locations = Location::query()
                ->where('tenant_id', $tenantId)
                ->limit(200)
                ->get();

            $this->memoizedRows = $this->lightweightForLocations($locations) + $this->memoizedRows;
            $this->memoizedTenants[$tenantId] = true;
        }

        return $this->memoizedRows[(int) $location->id] ?? [
            'status' => self::STATUS_NEEDS_SETUP,
            'label' => self::statusOptions()[self::STATUS_NEEDS_SETUP],
            'color' => self::statusColor(self::STATUS_NEEDS_SETUP),
            'responsible' => __('Not set'),
            'next_label' => __('Open location'),
            'next_url' => null,
        ];
    }

    /**
     * Lightweight, batched status for the Locations table (avoids per-row
     * heavy readiness work).
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array{status: string, label: string, color: string, responsible: string, next_label: ?string, next_url: ?string}>
     */
    public function lightweightForLocations(Collection $locations): array
    {
        $locationIds = $locations->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $tenantId = (int) ($locations->first()?->tenant_id ?? 0);

        $assignments = LocationUserAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->with('user')
            ->get()
            ->groupBy('location_id');

        $qrCounts = ReviewRequestAsset::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->pluck('total', 'location_id');

        $connected = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('provider_slug', 'google')
            ->pluck('location_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $reviewCounts = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->pluck('total', 'location_id');

        $tenant = $locations->first()?->tenant;
        $fallbackOwner = $tenant === null ? null : $this->fallbackOwner($tenant);
        $hasFallbackOwner = $fallbackOwner !== null;

        $rows = [];
        foreach ($locations as $location) {
            $id = (int) $location->id;
            $active = $location->status === LocationStatus::ACTIVE;
            $hasResponsible = ($assignments[$id] ?? collect())->isNotEmpty()
                || $hasFallbackOwner;
            $hasReviews = (int) ($reviewCounts[$id] ?? 0) > 0;
            $hasQr = (int) ($qrCounts[$id] ?? 0) > 0;
            $isConnected = in_array($id, $connected, true);

            $status = match (true) {
                ! $active => self::STATUS_PAUSED,
                ! $isConnected => self::STATUS_NEEDS_SETUP,
                ! $hasResponsible => self::STATUS_NEEDS_SETUP,
                ! $hasReviews => self::STATUS_WAITING_FOR_DATA,
                default => self::STATUS_READY,
            };

            $nextLabel = null;
            $nextUrl = null;
            if (! $active) {
                $nextLabel = __('Location is paused');
            } elseif (! $isConnected) {
                $nextLabel = __('Connect Google');
                $nextUrl = LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $location->tenant);
            } elseif (! $hasResponsible) {
                $nextLabel = __('Choose responsible person');
                $nextUrl = LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant);
            } elseif (! $hasReviews) {
                $nextLabel = __('Waiting for first sync');
            } elseif (! $hasQr) {
                $nextLabel = __('Create a QR review sign');
                $nextUrl = $this->qrCreateUrl($location);
            } else {
                $nextLabel = __('Go live');
                $nextUrl = LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant);
            }

            $rows[$id] = [
                'status' => $status,
                'label' => self::statusOptions()[$status],
                'color' => self::statusColor($status),
                'responsible' => ($assignments[$id] ?? collect())->isNotEmpty()
                    ? $this->responsibleLabel($assignments[$id] ?? collect())
                    : ($fallbackOwner?->name ?? __('Not set')),
                'next_label' => $nextLabel,
                'next_url' => $nextUrl,
            ];
        }

        return $rows;
    }

    /**
     * @return Collection<int, User>
     */
    public function responsiblePeople(Location $location): Collection
    {
        $assigned = LocationUserAssignment::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->with('user')
            ->get()
            ->sortByDesc('is_primary')
            ->pluck('user')
            ->filter()
            ->unique('id')
            ->values();

        if ($assigned->isNotEmpty()) {
            return $assigned;
        }

        $fallback = $this->fallbackOwner($location->tenant);

        return $fallback === null ? collect() : collect([$fallback]);
    }

    /**
     * @return array<int, array{name: string, email: string, primary: bool}>
     */
    private function responsiblePeopleForDisplay(Location $location): array
    {
        $primaryId = LocationUserAssignment::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('is_primary', true)
            ->value('user_id');

        return $this->responsiblePeople($location)
            ->map(fn (User $user): array => [
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'primary' => $primaryId !== null && (int) $primaryId === (int) $user->id,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, LocationUserAssignment>  $assignments
     */
    private function responsibleLabel(Collection $assignments): string
    {
        $userIds = $assignments->pluck('user_id')->filter()->unique()->values();

        if ($userIds->isEmpty()) {
            return __('Not set');
        }

        $knownNames = User::query()
            ->whereIn('id', $userIds->all())
            ->pluck('name', 'id');

        $names = $assignments
            ->sortByDesc(fn (LocationUserAssignment $assignment): bool => (bool) $assignment->is_primary)
            ->map(fn (LocationUserAssignment $assignment): ?string => $knownNames[(int) $assignment->user_id] ?? null)
            ->filter()
            ->unique()
            ->values();

        if ($names->isEmpty()) {
            return __('Not set');
        }

        if ($names->count() === 1) {
            return (string) $names->first();
        }

        return (string) $names->first().' '.__('+:count more', ['count' => $names->count() - 1]);
    }

    private function fallbackOwner(Tenant $tenant): ?User
    {
        if ($tenant->operations_default_owner_user_id !== null) {
            $owner = User::query()->find($tenant->operations_default_owner_user_id);
            if ($owner !== null) {
                return $owner;
            }
        }

        return User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->first(fn (User $user): bool => $this->permissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            ));
    }

    /**
     * @param  array<string, array{state: string, message: string, required: bool}>  $dimensions
     */
    private function resolveStatus(bool $active, array $dimensions): string
    {
        if (! $active) {
            return self::STATUS_PAUSED;
        }

        $googleState = $dimensions['google_connection']['state'] ?? null;
        if ($googleState === GreplioReadinessState::BLOCKED) {
            return self::STATUS_CONNECTION_ISSUE;
        }
        if ($googleState !== GreplioReadinessState::READY) {
            return self::STATUS_NEEDS_SETUP;
        }

        if (($dimensions['operations_owner']['state'] ?? null) === GreplioReadinessState::ACTION_REQUIRED) {
            return self::STATUS_NEEDS_SETUP;
        }

        if (($dimensions['review_data']['state'] ?? null) === GreplioReadinessState::INSUFFICIENT_DATA) {
            return self::STATUS_WAITING_FOR_DATA;
        }

        return self::STATUS_READY;
    }

    /**
     * @return array{key: string, label: string, done: bool, message: string, action_label: string, action_url: string}
     */
    private function step(string $key, string $label, bool $done, string $message, string $actionLabel, string $actionUrl): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'done' => $done,
            'message' => $message,
            'action_label' => $actionLabel,
            'action_url' => $actionUrl,
        ];
    }

    private function qrCreateUrl(Location $location): string
    {
        return ReviewRequestAssetResource::getUrl('create', ['location_id' => $location->id], true, 'dashboard', tenant: $location->tenant);
    }
}
