<?php

namespace App\Services\Greplio\Activation;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioActivationState;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\CustomerIssue;
use App\Models\ExternalLocationIdentity;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewGrowthAnalysis;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 41 — one deterministic workspace activation state.
 *
 * The state, the four activation steps, the first-value evidence, the first
 * actions and the responsible-person / notification readiness are all derived
 * from persisted product truth. Nothing is written on render, no provider or AI
 * call is made, and no completion is faked.
 *
 * Customer states: Add your locations → Start monitoring →
 * Greplio is checking your locations → Your first actions are ready →
 * You're up and running.
 */
final class GreplioActivationStateService
{
    public const MONITORING_NOT_CONFIGURED = 'not_configured';

    public const MONITORING_SYNCING = 'syncing';

    public const MONITORING_NEEDS_ATTENTION = 'needs_attention';

    public const MONITORING_MONITORED = 'monitored';

    /** Internal trust-record namespace for activation facts. */
    private const ACTION_TYPE = 'activation';

    /** @var array<string, mixed>|null */
    private ?array $memoized = null;

    private ?int $memoizedTenantId = null;

    private ?int $memoizedUserId = null;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly TenantPermissionService $permissions,
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function monitoringOptions(): array
    {
        return [
            self::MONITORING_MONITORED => __('Monitored'),
            self::MONITORING_SYNCING => __('Syncing'),
            self::MONITORING_NEEDS_ATTENTION => __('Needs attention'),
            self::MONITORING_NOT_CONFIGURED => __('Not configured'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stateFor(Tenant $tenant, User $user): array
    {
        if ($this->memoized !== null
            && $this->memoizedTenantId === (int) $tenant->id
            && $this->memoizedUserId === (int) $user->id) {
            return $this->memoized;
        }

        $state = $this->derive($tenant, $user);
        $this->memoized = $state;
        $this->memoizedTenantId = (int) $tenant->id;
        $this->memoizedUserId = (int) $user->id;

        return $state;
    }

    /**
     * The customer confirmed the workspace is up and running. Persists the
     * canonical activation marker plus the append-only activation facts.
     *
     * @return array<string, mixed>
     */
    public function completeActivation(Tenant $tenant, User $user): array
    {
        if (! $user->canAccessTenant($tenant)) {
            return $this->stateFor($tenant, $user);
        }

        $this->recordObservedMilestones($tenant);

        $state = $this->stateFor($tenant, $user);

        if (($state['can_confirm'] ?? false) === true && $tenant->activation_completed_at === null) {
            $tenant->forceFill(['activation_completed_at' => now()])->save();
            $this->trust->record(
                tenant: $tenant,
                actionType: self::ACTION_TYPE,
                eventType: GreplioTrustEventType::ACTIVATION_COMPLETED,
                actor: $user,
                sourceManager: 'Activation',
            );
        }

        $this->memoized = null;

        return $this->stateFor($tenant->refresh(), $user);
    }

    /**
     * Quick responsible-person setup. Writes through the canonical location
     * assignment model (and the tenant default owner) — never a parallel
     * responsibility store.
     *
     * @return array<string, mixed>
     */
    public function assignResponsiblePerson(Tenant $tenant, User $actor, int $memberId): array
    {
        if (! $this->permissions->tenantUserHasPermissionTo(
            $tenant,
            $actor,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        )) {
            return $this->stateFor($tenant, $actor);
        }

        $member = User::query()
            ->whereKey($memberId)
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->first();

        if ($member === null) {
            return $this->stateFor($tenant, $actor);
        }

        $locations = $this->accessibleLocations($tenant, $actor);

        foreach ($locations as $location) {
            LocationUserAssignment::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->update(['is_primary' => false]);

            LocationUserAssignment::query()->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'location_id' => $location->id,
                    'user_id' => $member->id,
                ],
                [
                    'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
                    'is_primary' => true,
                    'receives_alerts' => true,
                    'receives_tasks' => true,
                    'receives_reports' => true,
                ],
            );
        }

        $tenant->forceFill(['operations_default_owner_user_id' => $member->id])->save();

        $this->trust->record(
            tenant: $tenant,
            actionType: self::ACTION_TYPE,
            eventType: GreplioTrustEventType::ASSIGNED,
            actor: $actor,
            sourceManager: 'Activation',
            resourceType: 'user',
            resourceId: (int) $member->id,
        );

        $this->memoized = null;

        return $this->stateFor($tenant->refresh(), $actor);
    }

    /**
     * Quick notification setup. Reuses the canonical alert preference service
     * ("Use recommended defaults" on Team → Notifications) — no duplicate
     * preference storage and no delivery.
     *
     * @return array<string, mixed>
     */
    public function useRecommendedAlertDefaults(Tenant $tenant, User $actor): array
    {
        if (! $this->canManageNotificationPreferences($tenant, $actor)) {
            return $this->stateFor($tenant, $actor);
        }

        app(AlertNotificationPreferenceService::class)->createDefaultInAppPreferences($tenant, $actor);

        $this->trust->record(
            tenant: $tenant,
            actionType: self::ACTION_TYPE,
            eventType: GreplioTrustEventType::DECIDED,
            actor: $actor,
            sourceManager: 'Activation',
            resourceType: 'alert_notification_preferences',
        );

        $this->memoized = null;

        return $this->stateFor($tenant->refresh(), $actor);
    }

    /**
     * Persist the first-session product facts that are already observable in
     * persisted truth, using the real evidence timestamp. Idempotent: one
     * append-only record per tenant and fact. Never called during render.
     *
     * @return array<string, Carbon>
     */
    public function recordObservedMilestones(Tenant $tenant): array
    {
        $recorded = [];

        $firstLocation = Location::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($firstLocation !== null && $firstLocation->created_at !== null) {
            $at = Carbon::parse($firstLocation->created_at);
            $this->recordOnce($tenant, GreplioTrustEventType::LOCATION_ADDED, $at, (int) $firstLocation->id);
            $recorded['first_location_added'] = $at;
        }

        $firstIdentity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($firstIdentity !== null && $firstIdentity->created_at !== null) {
            $at = Carbon::parse($firstIdentity->created_at);
            $this->recordOnce($tenant, GreplioTrustEventType::INTEGRATION_CONFIGURED, $at, (int) $firstIdentity->location_id);
            $recorded['monitoring_started'] = $at;
        }

        $firstSync = ReviewSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ReviewSyncStatus::COMPLETED)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($firstSync !== null) {
            $at = Carbon::parse((string) ($firstSync->finished_at ?? $firstSync->created_at));
            $this->recordOnce($tenant, GreplioTrustEventType::OUTCOME_OBSERVED, $at, (int) $firstSync->location_id);
            $recorded['first_sync_completed'] = $at;
        }

        $evidence = $this->firstValueEvidence($tenant, $this->accessibleLocations($tenant, $this->tenantOwner($tenant)));

        if (($evidence['ready'] ?? false) && $evidence['at'] instanceof Carbon) {
            $this->recordOnce(
                $tenant,
                GreplioTrustEventType::VERIFIED,
                $evidence['at'],
                $evidence['location_id'] === null ? null : (int) $evidence['location_id'],
            );
            $recorded['first_value_ready'] = $evidence['at'];
        }

        return $recorded;
    }

    /**
     * Step 41 §21 — controlled time-to-value timings from persisted truth.
     *
     * @return array<string, ?int> seconds since tenant creation; null when not reached
     */
    public function timingsFor(Tenant $tenant): array
    {
        /** @var Carbon $createdAt */
        $createdAt = Carbon::parse($tenant->created_at);

        return [
            'time_to_first_location' => $this->secondsBetween($createdAt, $this->earliestAt(
                (string) Location::query()->where('tenant_id', $tenant->id)->min('created_at')
            )),
            'time_to_monitoring_start' => $this->secondsBetween($createdAt, $this->earliestAt(
                (string) ExternalLocationIdentity::query()->where('tenant_id', $tenant->id)->min('created_at')
            )),
            'time_to_first_sync' => $this->secondsBetween($createdAt, $this->earliestAt(
                (string) ReviewSyncRun::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('status', ReviewSyncStatus::COMPLETED)
                    ->min('finished_at')
            )),
            'time_to_first_value' => $this->secondsBetween($createdAt, $this->firstValueAt($tenant) ?? $this->firstValueAtFromTruth($tenant)),
        ];
    }

    /**
     * Read-only variant used by timings: the earliest real first-value
     * evidence, without writing anything.
     */
    private function firstValueAtFromTruth(Tenant $tenant): ?Carbon
    {
        $evidence = $this->firstValueEvidence($tenant, $this->accessibleLocations($tenant, $this->tenantOwner($tenant)));

        return $evidence['at'] instanceof Carbon ? $evidence['at'] : null;
    }

    private function earliestAt(string $value): ?Carbon
    {
        return $value === '' ? null : Carbon::parse($value);
    }

    private function firstValueAt(Tenant $tenant): ?Carbon
    {
        $record = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('action_type', self::ACTION_TYPE)
            ->where('event_type', GreplioTrustEventType::VERIFIED)
            ->orderBy('occurred_at')
            ->first();

        return $record?->occurred_at === null ? null : Carbon::parse($record->occurred_at);
    }

    private function secondsBetween(Carbon $from, ?Carbon $to): ?int
    {
        if ($to === null || $to->lessThan($from)) {
            return null;
        }

        return (int) $from->diffInSeconds($to);
    }

    private function recordOnce(Tenant $tenant, string $eventType, Carbon $occurredAt, ?int $locationId): void
    {
        $exists = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('action_type', self::ACTION_TYPE)
            ->where('event_type', $eventType)
            ->exists();

        if ($exists) {
            return;
        }

        $this->trust->record(
            tenant: $tenant,
            actionType: self::ACTION_TYPE,
            eventType: $eventType,
            locationId: $locationId,
            sourceManager: 'Activation',
            occurredAt: $occurredAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function derive(Tenant $tenant, User $user): array
    {
        $active = $this->accessibleLocations($tenant, $user);

        if (($tenant->is_demo ?? false) || ! $user->canAccessTenant($tenant) || $active->isEmpty()) {
            return $this->emptyActivationState($tenant, $active, $user);
        }

        $monitoring = $active
            ->map(fn (Location $location): array => $this->monitoringFor($location))
            ->all();

        $monitoredCount = count(array_filter(
            $monitoring,
            fn (array $row): bool => $row['state'] !== self::MONITORING_NOT_CONFIGURED,
        ));

        $evidence = $this->firstValueEvidence($tenant, $active);
        $responsible = $this->responsiblePerson($tenant, $active);
        $notifications = $this->notificationReach($tenant, $user);

        $state = match (true) {
            $monitoredCount === 0 => GreplioActivationState::LOCATIONS_NEED_MONITORING,
            ! ($evidence['ready'] ?? false) => GreplioActivationState::SYNCING,
            ! $responsible['resolved'] => GreplioActivationState::READY_FOR_FIRST_VALUE,
            $this->activationConfirmed($tenant) => GreplioActivationState::ACTIVE,
            default => GreplioActivationState::READY_FOR_FIRST_VALUE,
        };

        $steps = $this->steps($tenant, $user, $active, $state, $evidence, $responsible);
        $canAddLocation = $this->permissions->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        );

        $firstActions = in_array($state, [GreplioActivationState::READY_FOR_FIRST_VALUE, GreplioActivationState::ACTIVE], true)
            ? $this->firstActions($tenant, $user)
            : [];

        return [
            'available' => true,
            'is_demo' => false,
            'state' => $state,
            'label' => GreplioActivationState::label($state),
            'is_active' => GreplioActivationState::isActive($state),
            'locations_count' => $active->count(),
            'monitored_count' => $monitoredCount,
            'monitoring' => $this->monitoringRows($active, $monitoring),
            'sync' => $this->syncSummary($active, $monitoring),
            'first_value_ready' => (bool) ($evidence['ready'] ?? false),
            'first_value' => $evidence,
            'first_actions' => $firstActions,
            'first_actions_url' => $this->firstActionsUrl($tenant),
            'responsible_person' => $responsible,
            'notifications' => $notifications,
            'steps' => $steps,
            'completed_steps' => count(array_filter($steps, fn (array $step): bool => $step['completed'])),
            'total_steps' => count($steps),
            'continue_url' => $this->continueUrl($tenant, $steps),
            'can_add_location' => $canAddLocation,
            'can_confirm' => (bool) ($evidence['ready'] ?? false) && $responsible['resolved'],
            'activation_confirmed' => $this->activationConfirmed($tenant),
        ];
    }

    /**
     * @param  Collection<int, Location>  $active
     * @return array<string, mixed>
     */
    private function emptyActivationState(Tenant $tenant, Collection $active, User $user): array
    {
        $responsible = ['resolved' => (bool) ($tenant->is_demo ?? false), 'name' => null, 'source' => 'none', 'options' => []];
        $steps = $this->steps($tenant, $user, $active, GreplioActivationState::NO_LOCATIONS, $this->noEvidence(), $responsible);

        return [
            'available' => true,
            'is_demo' => (bool) ($tenant->is_demo ?? false),
            'state' => GreplioActivationState::NO_LOCATIONS,
            'label' => GreplioActivationState::label(GreplioActivationState::NO_LOCATIONS),
            'is_active' => false,
            'locations_count' => $active->count(),
            'monitored_count' => 0,
            'monitoring' => [],
            'sync' => [
                'state' => 'idle',
                'message' => __('Add your first location to start monitoring.'),
                'needs_attention' => [],
                'retrying' => false,
            ],
            'first_value_ready' => false,
            'first_value' => $this->noEvidence(),
            'first_actions' => [],
            'first_actions_url' => $this->firstActionsUrl($tenant),
            'responsible_person' => $responsible,
            'notifications' => $this->notificationReach($tenant, $user),
            'steps' => $steps,
            'completed_steps' => count(array_filter($steps, fn (array $step): bool => $step['completed'])),
            'total_steps' => count($steps),
            'continue_url' => $this->continueUrl($tenant, $steps),
            'can_add_location' => $this->permissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            ),
            'can_confirm' => false,
            'activation_confirmed' => false,
        ];
    }

    /**
     * @return array{ready: bool, at: ?Carbon, location_id: ?int, location_name: ?string, signals: array<int, string>}
     */
    private function noEvidence(): array
    {
        return ['ready' => false, 'at' => null, 'location_id' => null, 'location_name' => null, 'signals' => []];
    }

    /**
     * @return Collection<int, Location>
     */
    private function accessibleLocations(Tenant $tenant, ?User $user): Collection
    {
        if ($user === null || ! $user->canAccessTenant($tenant)) {
            return collect();
        }

        $ids = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $ids)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get()
            ->map(function (Location $location) use ($tenant): Location {
                $location->setRelation('tenant', $tenant);

                return $location;
            });
    }

    private function tenantOwner(Tenant $tenant): ?User
    {
        return User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->first(fn (User $user): bool => $this->permissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            ));
    }

    /**
     * @return array<string, mixed>
     */
    private function monitoringFor(Location $location): array
    {
        $hasIdentity = ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->exists();

        $snapshotAt = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->max('created_at');

        $lastRun = ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->first();

        $hasSuccess = ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', ReviewSyncStatus::COMPLETED)
            ->exists();

        $state = match (true) {
            ! $hasIdentity && ! $hasSuccess && $snapshotAt === null => self::MONITORING_NOT_CONFIGURED,
            $lastRun?->status === ReviewSyncStatus::FAILED && ! $hasSuccess => self::MONITORING_NEEDS_ATTENTION,
            $hasSuccess || $snapshotAt !== null => self::MONITORING_MONITORED,
            default => self::MONITORING_SYNCING,
        };

        $message = match ($state) {
            self::MONITORING_MONITORED => __('Greplio is monitoring this location.'),
            self::MONITORING_SYNCING => __('Greplio is checking this location now.'),
            self::MONITORING_NEEDS_ATTENTION => __('Greplio could not finish checking this location. It will retry automatically.'),
            default => __('Monitoring has not started for this location yet.'),
        };

        $lastEvidence = $lastRun?->finished_at ?? $snapshotAt;

        return [
            'state' => $state,
            'label' => self::monitoringOptions()[$state],
            'message' => $message,
            'action_label' => $state === self::MONITORING_NOT_CONFIGURED ? __('Start monitoring') : __('Open location'),
            'action_url' => LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant),
            'last_evidence_at' => $lastEvidence === null ? null : (string) Carbon::parse($lastEvidence)->diffForHumans(),
        ];
    }

    /**
     * @param  Collection<int, Location>  $active
     * @param  array<int, array<string, mixed>>  $monitoring
     * @return array<int, array<string, mixed>>
     */
    private function monitoringRows(Collection $active, array $monitoring): array
    {
        $rows = [];

        foreach ($active->values() as $index => $location) {
            $rows[] = [
                'location_name' => (string) $location->name,
                'location_url' => LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $location->tenant),
            ] + ($monitoring[$index] ?? []);
        }

        return $rows;
    }

    /**
     * @param  Collection<int, Location>  $active
     * @param  array<int, array<string, mixed>>  $monitoring
     * @return array{state: string, message: string, needs_attention: array<int, array<string, string>>, retrying: bool}
     */
    private function syncSummary(Collection $active, array $monitoring): array
    {
        $needsAttention = [];
        $syncing = 0;
        $monitored = 0;

        foreach ($active->values() as $index => $location) {
            $row = $monitoring[$index] ?? [];
            $locationState = $row['state'] ?? null;

            if ($locationState === self::MONITORING_NEEDS_ATTENTION) {
                $needsAttention[] = [
                    'location_name' => (string) $location->name,
                    'message' => (string) ($row['message'] ?? ''),
                    'action_label' => __('Open location'),
                    'action_url' => (string) ($row['action_url'] ?? ''),
                ];

                continue;
            }

            if ($locationState === self::MONITORING_SYNCING) {
                $syncing++;

                continue;
            }

            if ($locationState === self::MONITORING_MONITORED) {
                $monitored++;
            }
        }

        $state = match (true) {
            $needsAttention !== [] => 'needs_attention',
            $syncing > 0 => 'running',
            $monitored > 0 => 'complete',
            default => 'idle',
        };

        $message = match ($state) {
            'needs_attention' => __('Greplio could not finish checking every location. It will retry automatically — nothing else is needed from you right now.'),
            'running' => __('Greplio is checking your business profile, reviews, profile health and local visibility in the background. You can safely leave this page.'),
            'complete' => __('Monitoring is on. Greplio is looking for your first useful findings.'),
            default => __('Add your first location to start monitoring.'),
        };

        return [
            'state' => $state,
            'message' => $message,
            'needs_attention' => $needsAttention,
            'retrying' => $needsAttention !== [],
        ];
    }

    /**
     * FIRST VALUE contract — the smallest defensible rule.
     *
     * A location has produced first value when at least one real, usable result
     * already exists for it: imported reviews, profile facts, an actionable
     * profile problem, a grouped customer issue, a review-growth opportunity or
     * a content opportunity. A location record alone is never enough.
     *
     * @param  Collection<int, Location>  $active
     * @return array{ready: bool, at: ?Carbon, location_id: ?int, location_name: ?string, signals: array<int, string>}
     */
    private function firstValueEvidence(Tenant $tenant, Collection $active): array
    {
        if ($active->isEmpty()) {
            return $this->noEvidence();
        }

        $locationIds = $active->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $tenantId = (int) $tenant->id;

        $signals = [
            'reviews' => __('new Google reviews were imported'),
            'profile' => __('Google profile facts are available'),
            'profile_issue' => __('a profile problem was found'),
            'customer_issue' => __('a customer issue was grouped'),
            'growth_opportunity' => __('a review-growth opportunity is ready'),
            'content_opportunity' => __('a content opportunity is ready'),
        ];

        $aggregate = [
            'reviews' => Review::class,
            'profile' => BusinessProfileSnapshot::class,
            'profile_issue' => GoogleProfileHealthIssue::class,
            'customer_issue' => CustomerIssue::class,
            'growth_opportunity' => ReviewGrowthAnalysis::class,
            'content_opportunity' => ContentIdea::class,
        ];

        $bySignal = [];

        foreach ($aggregate as $key => $model) {
            $bySignal[$key] = $model::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->selectRaw('location_id, count(*) as total, max(created_at) as latest')
                ->groupBy('location_id')
                ->get()
                ->keyBy('location_id');
        }

        $best = null;
        $bestSignals = [];
        $bestAt = null;

        foreach ($active as $location) {
            $id = (int) $location->id;
            $found = [];
            $at = null;

            foreach ($aggregate as $key => $model) {
                $row = $bySignal[$key]->get($id);

                if ($row === null) {
                    continue;
                }

                $total = (int) $row->getAttribute('total');
                $latestRaw = $row->getAttribute('latest');

                if ($total < 1 || $latestRaw === null) {
                    continue;
                }

                $found[] = $signals[$key];
                $latest = Carbon::parse((string) $latestRaw);

                if ($at === null || $latest->lessThan($at)) {
                    $at = $latest;
                }
            }

            if ($found !== [] && $at !== null && ($bestAt === null || $at->lessThan($bestAt))) {
                $best = $location;
                $bestSignals = $found;
                $bestAt = $at;
            }
        }

        return [
            'ready' => $best !== null,
            'at' => $bestAt,
            'location_id' => $best === null ? null : (int) $best->id,
            'location_name' => $best === null ? null : (string) $best->name,
            'signals' => $bestSignals,
        ];
    }

    /**
     * @param  Collection<int, Location>  $active
     * @return array{resolved: bool, name: ?string, source: string, options: array<int, array<string, mixed>>}
     */
    private function responsiblePerson(Tenant $tenant, Collection $active): array
    {
        $options = User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->orderBy('name')
            ->get()
            ->map(fn (User $member): array => [
                'id' => (int) $member->id,
                'name' => (string) $member->name,
                'email' => (string) $member->email,
            ])
            ->values()
            ->all();

        $assignedUserId = $active->isEmpty() ? null : LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $active->pluck('id')->all())
            ->orderByDesc('is_primary')
            ->value('user_id');

        if ($assignedUserId !== null) {
            $name = User::query()->whereKey((int) $assignedUserId)->value('name');

            return ['resolved' => true, 'name' => $name === null ? null : (string) $name, 'source' => 'assigned', 'options' => $options];
        }

        $defaultOwner = $tenant->operations_default_owner_user_id === null
            ? null
            : User::query()->find($tenant->operations_default_owner_user_id);

        if ($defaultOwner !== null) {
            return ['resolved' => true, 'name' => (string) $defaultOwner->name, 'source' => 'default_owner', 'options' => $options];
        }

        if (count($options) === 1) {
            return ['resolved' => true, 'name' => (string) $options[0]['name'], 'source' => 'single_owner', 'options' => $options];
        }

        return ['resolved' => false, 'name' => null, 'source' => 'none', 'options' => $options];
    }

    /**
     * @return array{confirmed: bool, channels: array<int, string>, url: string, can_manage: bool}
     */
    private function notificationReach(Tenant $tenant, User $user): array
    {
        $channelLabels = AlertNotificationChannel::options();

        $channels = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('enabled', true)
            ->distinct()
            ->pluck('channel')
            ->map(fn ($channel): string => (string) ($channelLabels[(string) $channel] ?? $channel))
            ->values()
            ->all();

        return [
            'confirmed' => AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->exists(),
            'channels' => $channels,
            'url' => AlertNotificationPreferenceResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'can_manage' => $this->canManageNotificationPreferences($tenant, $user),
        ];
    }

    /**
     * The canonical rule used by AlertNotificationPreferenceResource, bound to
     * an explicit tenant + member so activation never depends on the Filament
     * request state.
     */
    private function canManageNotificationPreferences(Tenant $tenant, User $user): bool
    {
        if (! $user->canAccessTenant($tenant)) {
            return false;
        }

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->permissions->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        return $this->permissions->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    /**
     * @param  Collection<int, Location>  $active
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $responsible
     * @return array<int, array<string, mixed>>
     */
    private function steps(Tenant $tenant, User $user, Collection $active, string $state, array $evidence, array $responsible): array
    {
        $firstLocation = $active->first();
        $canCreate = $this->permissions->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS);

        $steps = [
            [
                'key' => 'locations',
                'label' => __('Add your locations'),
                'description' => __('Add the business locations Greplio should monitor.'),
                'completed' => $active->isNotEmpty(),
                'action_label' => __('Add location'),
                'action_url' => $canCreate
                    ? LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant)
                    : null,
                'current' => false,
            ],
            [
                'key' => 'monitoring',
                'label' => __('Start monitoring'),
                'description' => __('Turn on Google monitoring for each location so Greplio can read its real profile and reviews.'),
                'completed' => $active->isNotEmpty() && $state !== GreplioActivationState::LOCATIONS_NEED_MONITORING,
                'action_label' => __('Start monitoring'),
                'action_url' => LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                'current' => false,
            ],
            [
                'key' => 'responsible',
                'label' => __('Choose who should get alerts'),
                'description' => $responsible['resolved']
                    ? __('Greplio knows who should handle this workspace.')
                    : __('Pick the person who should receive important alerts and tasks.'),
                'completed' => (bool) $responsible['resolved'],
                'action_label' => __('Review locations'),
                'action_url' => $firstLocation === null
                    ? LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant)
                    : LocationResource::getUrl('view', ['record' => $firstLocation], true, 'dashboard', tenant: $tenant),
                'current' => false,
            ],
            [
                'key' => 'first_value',
                'label' => __('Review your first actions'),
                'description' => $evidence['ready']
                    ? __('Greplio has real findings for you to review.')
                    : __('Greplio will show your first actions here as soon as your data arrives.'),
                'completed' => (bool) $evidence['ready'],
                'action_label' => __('Review first actions'),
                'action_url' => $this->firstActionsUrl($tenant),
                'current' => false,
            ],
        ];

        $currentSet = false;
        foreach ($steps as $index => $step) {
            $steps[$index]['current'] = ! $step['completed'] && ! $currentSet;
            $currentSet = $currentSet || $steps[$index]['current'];
        }

        return $steps;
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     */
    private function continueUrl(Tenant $tenant, array $steps): string
    {
        foreach ($steps as $step) {
            if ($step['completed'] === false && is_string($step['action_url'] ?? null)) {
                return $step['action_url'];
            }
        }

        return LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
    }

    private function firstActionsUrl(Tenant $tenant): string
    {
        return CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant);
    }

    /**
     * First actions come from the canonical Dashboard orchestration contract —
     * the same managers that own the mature home briefing. Never a second,
     * onboarding-only list of jobs.
     *
     * @return array<int, array<string, string>>
     */
    private function firstActions(Tenant $tenant, User $user): array
    {
        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $items = ($brief['needs_you'] ?? []) !== [] ? $brief['needs_you'] : ($brief['ready_for_you'] ?? []);

        return collect($items)
            ->take(3)
            ->map(fn (array $item): array => [
                'key' => (string) ($item['source_id'] ?? ''),
                'title' => (string) ($item['title'] ?? ''),
                'reason' => (string) ($item['reason'] ?? ''),
                'location_name' => (string) ($item['location_name'] ?? ''),
                'owner' => (string) ($item['canonical_owner'] ?? ''),
                'cta_label' => (string) ($item['cta_label'] ?? __('Open')),
                'cta_url' => (string) ($item['cta_url'] ?? ''),
            ])
            ->values()
            ->all();
    }

    private function activationConfirmed(Tenant $tenant): bool
    {
        if ($tenant->activation_completed_at !== null) {
            return true;
        }

        return in_array((string) $tenant->go_live_state, [
            GreplioGoLiveState::LIVE,
            GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
        ], true);
    }
}
