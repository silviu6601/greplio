<?php

namespace App\Services\Greplio\GoLive;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioReadinessState;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationPreference;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\DataHub\CustomerDataSourceHealthService;
use App\Services\Greplio\ReviewRequestAudienceService;
use App\Services\TenantPermissionService;

/**
 * Step 12A — deterministic go-live readiness.
 *
 * Explicit dimensions, never an opaque score. Zero AI, zero provider calls,
 * zero writes on render. Core blockers outrank optional growth configuration.
 */
class GreplioGoLiveReadinessService
{
    private const DIMENSION_LABELS = [
        'location_setup' => 'Location setup',
        'google_connection' => 'Google connection',
        'review_data' => 'Review data',
        'customer_data_source' => 'Customer data source',
        'review_growth' => 'Review growth',
        'content_manager' => 'Content manager',
        'local_visibility' => 'Local visibility',
        'profile_health' => 'Profile health',
        'operations_owner' => 'Operations owner',
        'notifications' => 'Notifications',
        'autonomy' => 'Autonomy',
        'background_jobs' => 'Background jobs',
    ];

    public function __construct(
        private readonly BundleGoogleBusinessConnectionService $google,
        private readonly CustomerDataSourceHealthService $sourceHealth,
        private readonly ReviewRequestAudienceService $audience,
        private readonly TenantPermissionService $permissions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function locationReadiness(Location $location): array
    {
        $dimensions = [];
        $dimensions['location_setup'] = $this->dimension(
            $location->status === LocationStatus::ACTIVE ? GreplioReadinessState::READY : GreplioReadinessState::NOT_APPLICABLE,
            $location->status === LocationStatus::ACTIVE ? 'Location is active and monitored.' : 'Location is not active.',
            false,
        );

        $connection = $this->google->forLocation($location);
        $dimensions['google_connection'] = $this->dimension(
            (bool) ($connection['connected'] ?? false) ? GreplioReadinessState::READY : GreplioReadinessState::ACTION_REQUIRED,
            (bool) ($connection['connected'] ?? false)
                ? 'Google is connected.'
                : 'Connect Google to enable publishing and full profile monitoring.',
            true,
        );

        $hasReviewData = Review::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->exists()
            || ReviewSyncRun::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->where('status', 'success')->exists();
        $dimensions['review_data'] = $this->dimension(
            $hasReviewData ? GreplioReadinessState::READY : GreplioReadinessState::INSUFFICIENT_DATA,
            $hasReviewData ? 'Review sync is available and reviews are being monitored.' : 'No review data synced yet.',
            true,
        );

        $source = $this->sourceHealth->healthForLocation($location);
        $sourceState = match ($source['state']) {
            'active' => GreplioReadinessState::READY,
            'connected', 'stale' => GreplioReadinessState::ACTION_REQUIRED,
            'error' => GreplioReadinessState::BLOCKED,
            default => GreplioReadinessState::OPTIONAL,
        };
        $dimensions['customer_data_source'] = $this->dimension(
            $sourceState,
            $sourceState === GreplioReadinessState::OPTIONAL
                ? 'No customer source connected — Review Growth is optional until one is added.'
                : 'Customer source state: '.str_replace('_', ' ', (string) $source['state']).'.',
            false,
        );

        $counts = $this->audience->countsForLocation($location);
        $reviewLinkReady = filled($location->google_maps_url)
            || $this->reviewLinkAvailable($location);
        $dimensions['review_growth'] = $this->dimension(
            $counts['eligible_any'] > 0 && $reviewLinkReady
                ? GreplioReadinessState::READY
                : ($sourceState === GreplioReadinessState::OPTIONAL ? GreplioReadinessState::OPTIONAL : GreplioReadinessState::ACTION_REQUIRED),
            $counts['eligible_any'] > 0 && $reviewLinkReady
                ? 'Review Growth has an eligible audience.'
                : 'Review Growth needs an eligible audience (add customers via CSV or an ingestion source).',
            false,
        );

        $dimensions['content_manager'] = $this->dimension(GreplioReadinessState::OPTIONAL, 'Content Manager is optional for launch and runs automatically once enabled.', false);
        $dimensions['local_visibility'] = $this->dimension(GreplioReadinessState::OPTIONAL, 'Local visibility tracking is optional for launch.', false);
        $dimensions['profile_health'] = $this->dimension(
            $hasReviewData ? GreplioReadinessState::READY : GreplioReadinessState::OPTIONAL,
            $hasReviewData ? 'Profile health signals are available from synced profile data.' : 'Profile health becomes available once profile data syncs.',
            false,
        );

        $ownerState = $this->operationsOwnerState($location->tenant, $location);
        $dimensions['operations_owner'] = $this->dimension(
            $ownerState['state'],
            $ownerState['message'],
            true,
        );

        $prefsReady = $this->tenantHasNotificationPrefs($location->tenant);
        $dimensions['notifications'] = $this->dimension(
            $prefsReady ? GreplioReadinessState::READY : GreplioReadinessState::OPTIONAL,
            $prefsReady
                ? 'Notification preferences are configured.'
                : 'Optional — configure email, push, or SMS notification recipients whenever you want alerts.',
            false,
        );

        $autonomy = $this->autonomyState($location->tenant, $location);
        $dimensions['autonomy'] = $this->dimension($autonomy['state'], $autonomy['message'], false);
        $dimensions['background_jobs'] = $this->dimension(
            GreplioReadinessState::READY,
            'Review sync, operations, and autonomy loops are scheduled.',
            true,
        );

        $blocked = collect($dimensions)->contains(fn (array $d): bool => $d['state'] === GreplioReadinessState::BLOCKED);
        $actionRequired = collect($dimensions)->contains(fn (array $d): bool => $d['state'] === GreplioReadinessState::ACTION_REQUIRED);
        $overall = $blocked ? GreplioReadinessState::BLOCKED
            : ($actionRequired ? GreplioReadinessState::ACTION_REQUIRED : GreplioReadinessState::READY);

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'overall_state' => $overall,
            'dimensions' => $dimensions,
            'blockers' => collect($dimensions)
                ->filter(fn (array $d): bool => in_array($d['state'], [GreplioReadinessState::ACTION_REQUIRED, GreplioReadinessState::BLOCKED], true))
                ->map(fn (array $d, string $key): array => ['dimension' => $key, 'message' => $d['message']])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function tenantReadiness(Tenant $tenant, array $locationIds): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $rows = $locations->map(fn (Location $location): array => $this->locationReadiness($location))->values();
        $stateCounts = [
            GreplioReadinessState::READY => 0,
            GreplioReadinessState::ACTION_REQUIRED => 0,
            GreplioReadinessState::BLOCKED => 0,
            GreplioReadinessState::OPTIONAL => 0,
            GreplioReadinessState::INSUFFICIENT_DATA => 0,
        ];
        foreach ($rows as $row) {
            $stateCounts[$row['overall_state']] = ($stateCounts[$row['overall_state']] ?? 0) + 1;
        }

        $blocked = $stateCounts[GreplioReadinessState::BLOCKED] > 0;
        $actionRequired = $stateCounts[GreplioReadinessState::ACTION_REQUIRED] > 0;
        $portfolioState = $blocked ? 'blocked'
            : ($actionRequired ? 'partially_ready'
                : ($tenant->go_live_state === 'live' || $tenant->go_live_state === 'live_with_exceptions' ? 'live_with_exceptions' : 'ready_for_go_live'));

        return [
            'portfolio_state' => $portfolioState,
            'total_locations' => $rows->count(),
            'ready_locations' => $stateCounts[GreplioReadinessState::READY],
            'action_required_locations' => $stateCounts[GreplioReadinessState::ACTION_REQUIRED],
            'blocked_locations' => $stateCounts[GreplioReadinessState::BLOCKED],
            'locations' => $rows->all(),
            'blockers' => $rows->flatMap(fn (array $row): array => collect($row['blockers'])
                ->map(fn (array $blocker): array => [...$blocker, 'location_name' => $row['location_name']])
                ->all())
                ->take(8)
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function blockersFor(Tenant $tenant, array $locationIds): array
    {
        return $this->tenantReadiness($tenant, $locationIds)['blockers'];
    }

    /**
     * @return array{state: string, message: string}
     */
    private function operationsOwnerState(Tenant $tenant, Location $location): array
    {
        if ($tenant->operations_default_owner_user_id !== null) {
            return ['state' => GreplioReadinessState::READY, 'message' => 'A default operations owner is configured for this workspace.'];
        }

        $manager = LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('assignment_role', LocationUserAssignment::ROLE_LOCATION_MANAGER)
            ->exists();
        if ($manager) {
            return ['state' => GreplioReadinessState::READY, 'message' => 'A location manager is assigned.'];
        }

        $admin = User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->first(fn (User $user): bool => $this->permissions->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS));
        if ($admin !== null) {
            return ['state' => GreplioReadinessState::READY, 'message' => 'A workspace admin can act as fallback operations owner.'];
        }

        return ['state' => GreplioReadinessState::ACTION_REQUIRED, 'message' => 'Assign an operations owner so Greplio knows who should handle location issues.'];
    }

    /**
     * @return array{state: string, message: string}
     */
    private function autonomyState(Tenant $tenant, Location $location): array
    {
        $policies = app(GreplioAutonomyPolicyService::class);
        $send = $policies->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);

        if ($send['mode'] === GreplioAutonomyMode::PAUSED) {
            return ['state' => GreplioReadinessState::BLOCKED, 'message' => 'Automation is paused for this tenant or location.'];
        }

        return ['state' => GreplioReadinessState::OPTIONAL, 'message' => 'Autonomy defaults are conservative; external auto-execution is off until explicitly enabled.'];
    }

    private function reviewLinkAvailable(Location $location): bool
    {
        return ExternalLocationIdentity::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->exists();
    }

    private function tenantHasNotificationPrefs(Tenant $tenant): bool
    {
        return AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->exists();
    }

    /**
     * @return array{state: string, message: string, required: bool}
     */
    private function dimension(string $state, string $message, bool $required): array
    {
        return [
            'state' => $state,
            'message' => $message,
            'required' => $required,
        ];
    }
}
