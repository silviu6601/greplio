<?php

namespace App\Services\Greplio\Activation;

use App\Constants\GreplioActivationStage;
use App\Constants\GreplioGoLiveState;
use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\SetupGoLive;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationInitialSetupSyncRun;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Collection;

/**
 * Step 21A — canonical customer activation journey.
 *
 * The journey is DERIVED from persisted product truth on every call; nothing
 * is written on render and no fake percentage is produced. Each completed
 * checkpoint is backed by a real record (location, verified Google binding,
 * sync run, synced reviews/profile, prepared draft) and the stage surfaces
 * exactly ONE primary CTA for the customer.
 */
final class GreplioActivationJourneyService
{
    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly BundleGoogleBusinessConnectionService $google,
        private readonly TenantPermissionService $permissions,
        private readonly GreplioGoLiveReadinessService $readiness,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function journeyFor(Tenant $tenant, User $user): array
    {
        if (! $user->canAccessTenant($tenant)) {
            return $this->emptyJourney($tenant, $user);
        }

        if ((bool) $tenant->is_demo) {
            return $this->demoJourney($tenant, $user);
        }

        $locations = $this->activeLocations($tenant, $user);
        $connected = $locations->first(fn (Location $location): bool => $this->isConnected($location));
        $syncEvidence = $locations->first(fn (Location $location): bool => $this->hasSyncEvidence($location));
        $syncRunning = $connected !== null && $this->hasRecentSyncRun($connected);
        $findings = $this->findingsCount($tenant, $locations->pluck('id')->all());
        $prepared = $this->preparedActionsCount($tenant, $locations->pluck('id')->all());

        $liveState = (string) ($tenant->go_live_state ?? GreplioGoLiveState::NOT_STARTED);
        $isLive = in_array($liveState, [GreplioGoLiveState::LIVE, GreplioGoLiveState::LIVE_WITH_EXCEPTIONS], true);
        $ready = $connected !== null && $locations->isNotEmpty() && $this->isReadyForGoLive($tenant, $user, $isLive);

        $facts = [
            'account_ready' => true,
            'business_created' => $locations->isNotEmpty(),
            'google_connected' => $connected !== null,
            'initial_sync_complete' => $syncEvidence !== null,
            'real_findings_available' => $findings > 0,
            'first_action_prepared' => $prepared > 0,
            'ready_to_go_live' => $ready,
            'live' => $isLive,
        ];

        $stage = $this->resolveStage($facts, $syncRunning);
        $completed = $this->completedStages($facts, $stage);
        $primary = $this->primaryCta($tenant, $user, $stage, $locations->first());

        return [
            'available' => true,
            'is_demo' => false,
            'is_complete' => $stage === GreplioActivationStage::LIVE,
            'stage' => $stage,
            'stage_label' => GreplioActivationStage::label($stage),
            'sync_state' => $syncEvidence !== null ? 'complete' : ($syncRunning ? 'running' : ($connected !== null ? 'queued' : 'none')),
            'findings_count' => $findings,
            'prepared_actions_count' => $prepared,
            'completed' => $completed,
            'primary_cta' => $primary,
            'notifications_configured' => $this->notificationsConfigured($tenant),
            'notifications_optional' => true,
            'next_copy' => $this->nextCopy($stage),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyJourney(Tenant $tenant, User $user): array
    {
        return [
            'available' => false,
            'is_demo' => false,
            'is_complete' => false,
            'stage' => null,
            'stage_label' => null,
            'completed' => [],
            'primary_cta' => null,
            'notifications_optional' => true,
            'next_copy' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function demoJourney(Tenant $tenant, User $user): array
    {
        $realTenant = $user->tenants()->where('is_demo', false)->first()
            ?? $user->tenants()->whereKeyNot($tenant->id)->first();

        return [
            'available' => true,
            'is_demo' => true,
            'is_complete' => true,
            'stage' => GreplioActivationStage::DEMO_EXPLORATION,
            'stage_label' => GreplioActivationStage::label(GreplioActivationStage::DEMO_EXPLORATION),
            'sync_state' => 'complete',
            'findings_count' => $this->findingsCount($tenant, Location::query()->where('tenant_id', $tenant->id)->pluck('id')->all()),
            'prepared_actions_count' => $this->preparedActionsCount($tenant, Location::query()->where('tenant_id', $tenant->id)->pluck('id')->all()),
            'completed' => [],
            'primary_cta' => $realTenant !== null ? [
                'key' => 'set_up_real_business',
                'label' => __('Set up my real business'),
                'url' => Dashboard::getUrl([], true, 'dashboard', tenant: $realTenant),
                'description' => __('This workspace contains sample data only.'),
            ] : [
                'key' => 'create_real_business',
                'label' => __('Start with my business'),
                'url' => LocationResource::getUrl('create', [], true, 'dashboard', tenant: $tenant),
                'description' => __('This workspace contains sample data only.'),
            ],
            'notifications_configured' => $this->notificationsConfigured($tenant),
            'notifications_optional' => true,
            'next_copy' => __('Sample data only — external actions are blocked.'),
        ];
    }

    /**
     * @return Collection<int, Location>
     */
    private function activeLocations(Tenant $tenant, User $user): Collection
    {
        $ids = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $ids)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('id')
            ->get();
    }

    private function isConnected(Location $location): bool
    {
        return (bool) ($this->google->forLocation($location)['connected'] ?? false);
    }

    private function hasSyncEvidence(Location $location): bool
    {
        $tenantId = (int) $location->tenant_id;

        return ReviewSyncRun::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $location->id)
            ->whereIn('status', ['success', 'completed'])
            ->exists()
            || BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenantId)
                ->where('location_id', $location->id)
                ->exists();
    }

    private function hasRecentSyncRun(Location $location): bool
    {
        return LocationInitialSetupSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', 'dispatched')
            ->where('created_at', '>=', now()->subMinutes(45))
            ->exists();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function findingsCount(Tenant $tenant, array $locationIds): int
    {
        if ($locationIds === []) {
            return 0;
        }

        $criticalUnanswered = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('is_answered', false)
            ->where(function ($query): void {
                $query->where('rating', '<=', 2)
                    ->orWhere('is_risky', true);
            })
            ->count();

        $openAlerts = ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', ['open', 'new'])
            ->count();

        return $criticalUnanswered + $openAlerts;
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function preparedActionsCount(Tenant $tenant, array $locationIds): int
    {
        if ($locationIds === []) {
            return 0;
        }

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::DRAFT, ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->count();

        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('publish_status', ['draft', 'ready'])
            ->count();

        return $drafts + $posts;
    }

    /**
     * @param  array<string, bool>  $facts
     */
    private function resolveStage(array $facts, bool $syncRunning): string
    {
        if ($facts['live']) {
            return GreplioActivationStage::LIVE;
        }
        if ($facts['ready_to_go_live']) {
            return GreplioActivationStage::READY_TO_GO_LIVE;
        }
        if ($facts['first_action_prepared']) {
            return GreplioActivationStage::FIRST_ACTION_PREPARED;
        }
        if ($facts['real_findings_available']) {
            return GreplioActivationStage::REAL_FINDINGS_AVAILABLE;
        }
        if ($facts['initial_sync_complete']) {
            return GreplioActivationStage::INITIAL_SYNC_COMPLETE;
        }
        if ($facts['google_connected']) {
            return $syncRunning ? GreplioActivationStage::INITIAL_SYNC_RUNNING : GreplioActivationStage::GOOGLE_CONNECTED;
        }
        if ($facts['business_created']) {
            return GreplioActivationStage::GOOGLE_CONNECTION_PENDING;
        }

        return GreplioActivationStage::ACCOUNT_READY;
    }

    /**
     * @param  array<string, bool>  $facts
     * @return array<int, array{key: string, label: string, evidence: string}>
     */
    private function completedStages(array $facts, string $stage): array
    {
        $labels = [
            'account_ready' => [__('Account ready'), __('SaaSykit account and workspace are active.')],
            'business_created' => [__('Business created'), __('At least one location is added.')],
            'google_connected' => [__('Google connected'), __('A verified Google Business connection exists.')],
            'initial_sync_complete' => [__('Initial sync complete'), __('Google profile and review data have synced.')],
            'real_findings_available' => [__('Real findings available'), __('Greplio found reputation or profile signals in your data.')],
            'first_action_prepared' => [__('First action prepared'), __('A draft reply or prepared Google post is ready for your review.')],
            'ready_to_go_live' => [__('Ready to go live'), __('Core monitoring prerequisites are met.')],
            'live' => [__('Live'), __('Greplio activation is complete.')],
        ];
        $order = ['account_ready', 'business_created', 'google_connected', 'initial_sync_complete', 'real_findings_available', 'first_action_prepared', 'ready_to_go_live', 'live'];
        $out = [];
        foreach ($order as $key) {
            if (! ($facts[$key] ?? false)) {
                break;
            }
            $out[] = [
                'key' => $key,
                'label' => $labels[$key][0],
                'evidence' => $labels[$key][1],
            ];
        }
        if (($facts['live'] ?? false) && ! in_array('live', array_column($out, 'key'), true)) {
            $out[] = ['key' => 'ready_to_go_live', 'label' => $labels['ready_to_go_live'][0], 'evidence' => $labels['ready_to_go_live'][1]];
            $out[] = ['key' => 'live', 'label' => $labels['live'][0], 'evidence' => $labels['live'][1]];
        }

        return $out;
    }

    /**
     * @return array{key: string, label: string, url: ?string, description: string}|null
     */
    private function primaryCta(Tenant $tenant, User $user, string $stage, ?Location $firstLocation): ?array
    {
        return match ($stage) {
            GreplioActivationStage::ACCOUNT_READY => [
                'key' => 'add_business',
                'label' => __('Add your business'),
                'url' => $this->can($tenant, $user, TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS)
                    ? LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant)
                    : null,
                'description' => __('Add the business location Greplio should monitor.'),
            ],
            GreplioActivationStage::GOOGLE_CONNECTION_PENDING => [
                'key' => 'connect_google',
                'label' => __('Connect Google'),
                'url' => $firstLocation !== null && $this->can($tenant, $user, TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES)
                    ? LocationResource::getUrl('connect-google', ['record' => $firstLocation], true, 'dashboard', tenant: $tenant)
                    : LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                'description' => __('After you connect Google, Greplio will sync your profile and reviews, look for reputation and profile problems, and prepare your first useful action.'),
            ],
            GreplioActivationStage::GOOGLE_CONNECTED, GreplioActivationStage::INITIAL_SYNC_RUNNING => [
                'key' => 'view_sync',
                'label' => $stage === GreplioActivationStage::INITIAL_SYNC_RUNNING ? __('See sync status') : __('Start your first sync'),
                'url' => LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                'description' => __('Greplio is syncing your Google profile and reviews in the background. No browser wait is needed.'),
            ],
            GreplioActivationStage::INITIAL_SYNC_COMPLETE => [
                'key' => 'findings',
                'label' => __('Check for findings'),
                'url' => Overview::getUrl([], true, 'dashboard', tenant: $tenant),
                'description' => __('Greplio is looking for reputation and profile issues in your synced data.'),
            ],
            GreplioActivationStage::REAL_FINDINGS_AVAILABLE => [
                'key' => 'first_finding',
                'label' => __('Review your first finding'),
                'url' => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                'description' => __('A real reputation or profile finding is ready for your review.'),
            ],
            GreplioActivationStage::FIRST_ACTION_PREPARED => [
                'key' => 'first_action',
                'label' => __('Review your prepared action'),
                'url' => ReviewReplyDraftResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                'description' => __('Greplio prepared a draft action for your approval. Nothing is published automatically.'),
            ],
            GreplioActivationStage::READY_TO_GO_LIVE => [
                'key' => 'go_live',
                'label' => __('Go Live'),
                'url' => SetupGoLive::getUrl([], true, 'dashboard', tenant: $tenant),
                'description' => __('Your core setup is complete. Go Live makes Greplio operational — it does not auto-publish anything.'),
            ],
            default => null,
        };
    }

    private function nextCopy(string $stage): string
    {
        return match ($stage) {
            GreplioActivationStage::ACCOUNT_READY => __('Add your business, then connect Google.'),
            GreplioActivationStage::GOOGLE_CONNECTION_PENDING => __('Connect Google, then Greplio will sync your profile and reviews, look for reputation and profile problems, and prepare your first useful action.'),
            GreplioActivationStage::GOOGLE_CONNECTED, GreplioActivationStage::INITIAL_SYNC_RUNNING => __('Greplio is checking your Google profile and reviews in the background.'),
            GreplioActivationStage::INITIAL_SYNC_COMPLETE => __('Greplio is looking for reputation and profile opportunities in your data.'),
            GreplioActivationStage::REAL_FINDINGS_AVAILABLE => __('Review the finding, then Greplio will prepare a safe first action.'),
            GreplioActivationStage::FIRST_ACTION_PREPARED => __('Approve or edit the prepared action, then go live when you are ready.'),
            GreplioActivationStage::READY_TO_GO_LIVE => __('Go Live makes Greplio operational. You stay in control of every external action.'),
            default => __('Greplio is operational.'),
        };
    }

    private function isReadyForGoLive(Tenant $tenant, User $user, bool $isLive): bool
    {
        if ($isLive) {
            return true;
        }
        $ids = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
        $readiness = $this->readiness->tenantReadiness($tenant, $ids);

        return in_array($readiness['portfolio_state'], ['ready_for_go_live', 'live_with_exceptions'], true);
    }

    private function notificationsConfigured(Tenant $tenant): bool
    {
        return AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function can(Tenant $tenant, User $user, string $permission): bool
    {
        return $this->permissions->tenantUserHasPermissionTo($tenant, $user, $permission);
    }
}
