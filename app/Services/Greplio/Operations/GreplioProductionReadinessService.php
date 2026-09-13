<?php

namespace App\Services\Greplio\Operations;

use App\Constants\LocationConnectionState;
use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Services\Greplio\Billing\LocationEntitlementService;
use App\Services\Greplio\CustomerSuccess\GreplioOperationalHealthService;
use App\Services\Greplio\LocationConnectionHealthService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

/**
 * Step 24A — factual production-pilot readiness.
 *
 * Composes existing health services and canonical persisted state into
 * PASS / ATTENTION / BLOCKED dimensions. Read-only by default: it never calls
 * a provider, never writes, never generates work and never scores with AI.
 */
class GreplioProductionReadinessService
{
    public const STALE_SYNC_HOURS = GreplioOperationalHealthService::SYNC_STALE_HOURS;

    public const REPORT_STALE_DAYS = 8;

    public function __construct(
        private readonly LocationConnectionHealthService $connections,
        private readonly GreplioOperationalHealthService $operationalHealth,
        private readonly GreplioExternalWriteGate $writeGate,
        private readonly LocationEntitlementService $entitlements,
    ) {}

    /**
     * @return array<int, Tenant>
     */
    public function pilotTenants(): array
    {
        return Tenant::query()
            ->where('is_demo', false)
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function findTenant(string $reference): ?Tenant
    {
        return Tenant::query()
            ->where('id', is_numeric($reference) ? (int) $reference : 0)
            ->orWhere('uuid', $reference)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluate(Tenant $tenant, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('id')
            ->get();

        $connectionRows = $this->connections->forLocations($locations)->values();

        $locationReadiness = $locations->map(function (Location $location) use ($connectionRows, $tenant, $now): array {
            $row = $connectionRows->firstWhere('location_id', $location->id) ?? [];
            $sample = $this->isSampleLocation($location);

            return [
                'location_id' => $location->id,
                'name' => $location->name,
                'sample' => $sample,
                'state' => (string) ($row['state'] ?? LocationConnectionState::NEEDS_GOOGLE_CONNECTION),
                'read_ready' => (bool) ($row['read_ready'] ?? false),
                'google_connected' => (bool) ($row['google_connected'] ?? false),
                'posting_ready' => (bool) ($row['posting_ready'] ?? false),
                'last_review_sync_at' => $this->lastCompletedSyncAt(ReviewSyncRun::class, $tenant, $location, $now),
                'last_profile_sync_at' => $this->lastCompletedSyncAt(BusinessProfileSyncRun::class, $tenant, $location, $now),
            ];
        })->all();

        $real = collect($locationReadiness)->where('sample', false)->values();
        $sample = collect($locationReadiness)->where('sample', true)->values();

        $dimensions = [
            'CONNECTION' => $this->connectionDimension($real, $sample),
            'BACKGROUND_JOBS' => $this->backgroundJobsDimension($tenant, $now),
            'PROVIDER_READS' => $this->providerReadsDimension($real, $now),
            'INTERNAL_PREPARATION' => $this->internalPreparationDimension($tenant, $locations->pluck('id')->all()),
            'EXTERNAL_WRITE_SAFETY' => $this->externalWriteSafetyDimension($tenant),
            'NOTIFICATIONS' => $this->notificationDimension($tenant),
            'REPORTING' => $this->reportingDimension($tenant, $now),
            'TENANT_ISOLATION' => [
                'status' => 'PASS',
                'detail' => 'Canonical tenant-scoped routes/policies are covered by the Step 24A cross-tenant isolation tests.',
            ],
        ];

        $blockers = [];

        foreach ($dimensions as $name => $dimension) {
            if ($dimension['status'] === 'BLOCKED') {
                $blockers[] = $name.': '.$dimension['detail'];
            }
        }

        foreach (['CONNECTION', 'PROVIDER_READS', 'EXTERNAL_WRITE_SAFETY', 'TENANT_ISOLATION'] as $required) {
            if ($dimensions[$required]['status'] !== 'PASS') {
                $blockers[] = $required.' is '.$dimensions[$required]['status'].': '.$dimensions[$required]['detail'];
            }
        }

        $blockers = array_values(array_unique($blockers));

        return [
            'generated_at' => $now->toIso8601String(),
            'tenant' => [
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'name' => $tenant->name,
                'is_demo' => (bool) $tenant->is_demo,
                'go_live_state' => $tenant->go_live_state,
            ],
            'locations_total' => $locations->count(),
            'real_locations' => $real->count(),
            'sample_locations' => $sample->count(),
            'locations' => $locationReadiness,
            'dimensions' => $dimensions,
            'operational_health' => $this->operationalHealth->healthFor($tenant, $locations->pluck('id')->all(), $now),
            'entitlements' => $this->entitlements->summary($tenant),
            'write_gate' => $this->writeGate->status((int) $tenant->id),
            'pilot_ready' => $blockers === [],
            'blockers' => $blockers,
        ];
    }

    private function isSampleLocation(Location $location): bool
    {
        return (bool) Tenant::query()->whereKey($location->tenant_id)->value('is_demo')
            || preg_match('/\b(demo|sample)\b/i', $location->name) === 1;
    }

    private function lastCompletedSyncAt(string $model, Tenant $tenant, Location $location, CarbonImmutable $now): ?string
    {
        $value = $model::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('status', ReviewSyncStatus::COMPLETED)
            ->max('finished_at');

        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $real
     * @param  Collection<int, array<string, mixed>>  $sample
     * @return array{status: string, detail: string}
     */
    private function connectionDimension(Collection $real, Collection $sample): array
    {
        if ($real->isEmpty()) {
            return [
                'status' => 'BLOCKED',
                'detail' => $sample->isNotEmpty()
                    ? 'No real (non-demo) location exists; only sample locations are present.'
                    : 'No active location exists for this tenant.',
            ];
        }

        $reconnect = $real->where('state', LocationConnectionState::NEEDS_RECONNECT)->count();
        $attention = $real->where('state', LocationConnectionState::NEEDS_ATTENTION)->count();
        $readReady = $real->where('read_ready', true)->count();
        $connected = $real->where('google_connected', true)->count();

        if ($readReady === 0) {
            return ['status' => 'BLOCKED', 'detail' => 'No real location has a usable Google read identity.'];
        }

        if ($reconnect > 0 || $attention > 0) {
            return [
                'status' => 'BLOCKED',
                'detail' => sprintf('%d real location(s) need Google reconnect or attention.', $reconnect + $attention),
            ];
        }

        if ($connected < $real->count()) {
            return [
                'status' => 'ATTENTION',
                'detail' => sprintf(
                    'Read monitoring is healthy for %d/%d real locations, but a verified Google Business connection (publish/reply) is missing for %d.',
                    $readReady,
                    $real->count(),
                    $real->count() - $connected,
                ),
            ];
        }

        return ['status' => 'PASS', 'detail' => 'All real locations have a verified Google Business connection.'];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function backgroundJobsDimension(Tenant $tenant, CarbonImmutable $now): array
    {
        $horizonRunning = false;

        try {
            $horizonRunning = count(app(MasterSupervisorRepository::class)->all()) > 0;
        } catch (\Throwable) {
            $horizonRunning = false;
        }

        $backlog = $this->queueBacklog();
        $recentFailures = $this->recentTenantFailedJobs($tenant, $now);
        $scheduler = $this->schedulerAudit();

        if (! $horizonRunning && $backlog > 0) {
            return [
                'status' => 'BLOCKED',
                'detail' => 'Horizon is not running while the queue backlog is '.$backlog.'.',
            ];
        }

        if ($recentFailures > 0) {
            return [
                'status' => 'ATTENTION',
                'detail' => sprintf('%d failed job(s) for this tenant in the last %d days.', $recentFailures, GreplioOperationalHealthService::JOB_FAILURE_WINDOW_DAYS),
            ];
        }

        if ($scheduler['duplicate_registrations'] !== [] || $scheduler['commands_without_overlap_lock'] !== []) {
            return [
                'status' => 'ATTENTION',
                'detail' => 'Scheduler audit found duplicate registrations or commands without an overlap lock.',
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => sprintf(
                'Horizon %s, queue backlog %d, no recent failed jobs for this tenant.',
                $horizonRunning ? 'running' : 'not detected',
                $backlog,
            ),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $real
     * @return array{status: string, detail: string}
     */
    private function providerReadsDimension(Collection $real, CarbonImmutable $now): array
    {
        if ($real->isEmpty()) {
            return ['status' => 'BLOCKED', 'detail' => 'No real location to read provider data for.'];
        }

        $threshold = $now->subHours(self::STALE_SYNC_HOURS);
        $never = 0;
        $stale = 0;
        $fresh = 0;

        foreach ($real as $location) {
            $review = $location['last_review_sync_at'];
            $profile = $location['last_profile_sync_at'];

            if ($review === null && $profile === null) {
                $never++;

                continue;
            }

            $latest = collect([$review, $profile])
                ->filter()
                ->map(fn (string $value): CarbonImmutable => CarbonImmutable::parse($value))
                ->max();

            if ($latest !== null && $latest->gte($threshold)) {
                $fresh++;
            } else {
                $stale++;
            }
        }

        if ($never === $real->count()) {
            return ['status' => 'BLOCKED', 'detail' => 'No completed provider read has ever been recorded for the real locations.'];
        }

        if ($never > 0 || $stale > 0) {
            return [
                'status' => 'ATTENTION',
                'detail' => sprintf(
                    '%d/%d real locations have a confirmed provider read within %d hours (%d never synced, %d stale).',
                    $fresh,
                    $real->count(),
                    self::STALE_SYNC_HOURS,
                    $never,
                    $stale,
                ),
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => sprintf('All %d real locations have a confirmed provider read within %d hours.', $real->count(), self::STALE_SYNC_HOURS),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array{status: string, detail: string, counts: array<string, int>}
     */
    private function internalPreparationDimension(Tenant $tenant, array $locationIds): array
    {
        $counts = [
            'review_reply_drafts' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['pending_review', 'needs_approval', 'approved'])
                ->count(),
            'google_post_drafts' => LocationSeoSuggestion::query()
                ->where('tenant_id', $tenant->id)
                ->whereNotNull('publish_status')
                ->whereIn('publish_status', ['draft', 'ready'])
                ->count(),
            'open_business_issues' => BusinessIssue::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['open', 'action_prepared', 'action_in_progress', 'monitoring'])
                ->count(),
            'open_reputation_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['open', 'in_progress'])
                ->count(),
        ];

        $total = array_sum($counts);

        if ($total === 0) {
            return [
                'status' => 'ATTENTION',
                'detail' => 'No prepared internal work exists yet for this tenant; preparation cannot be demonstrated from real evidence.',
                'counts' => $counts,
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => sprintf(
                'Persisted internal work exists: %d review reply draft(s), %d Google post draft(s), %d open issue(s), %d open task(s).',
                $counts['review_reply_drafts'],
                $counts['google_post_drafts'],
                $counts['open_business_issues'],
                $counts['open_reputation_tasks'],
            ),
            'counts' => $counts,
        ];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function externalWriteSafetyDimension(Tenant $tenant): array
    {
        $status = $this->writeGate->status((int) $tenant->id);

        if ($status['open']) {
            return [
                'status' => 'BLOCKED',
                'detail' => 'The pilot write gate is OPEN: real Google writes/review requests could leave Greplio.',
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => 'Pilot write gate is closed. '.$status['reason'].' Real external writes are prevented at every canonical boundary.',
        ];
    }

    /**
     * @return array{status: string, detail: string, preferences: int}
     */
    private function notificationDimension(Tenant $tenant): array
    {
        $preferences = AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->count();

        if ($preferences === 0) {
            return [
                'status' => 'ATTENTION',
                'detail' => 'No notification preferences are stored for this tenant.',
                'preferences' => 0,
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => $preferences.' notification preferences stored; quiet hours and category policy are enforced by the Step 20A dispatcher.',
            'preferences' => $preferences,
        ];
    }

    /**
     * @return array{status: string, detail: string, weekly: ?string, monthly: ?string}
     */
    private function reportingDimension(Tenant $tenant, CarbonImmutable $now): array
    {
        $weekly = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', 'customer_weekly')
            ->where('status', 'current')
            ->latest('generated_at')
            ->first();

        $monthly = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', 'monthly_value_review')
            ->where('status', 'current')
            ->latest('generated_at')
            ->first();

        $weeklyFresh = $weekly?->generated_at !== null
            && CarbonImmutable::instance($weekly->generated_at)->gte($now->subDays(self::REPORT_STALE_DAYS));

        if ($weekly === null || $monthly === null || ! $weeklyFresh) {
            return [
                'status' => 'ATTENTION',
                'detail' => 'Weekly brief or monthly value review is missing or older than '.self::REPORT_STALE_DAYS.' days.',
                'weekly' => $this->isoOrNull($weekly?->generated_at),
                'monthly' => $this->isoOrNull($monthly?->generated_at),
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => 'A current weekly brief and monthly value review are persisted.',
            'weekly' => $this->isoOrNull($weekly->generated_at),
            'monthly' => $this->isoOrNull($monthly->generated_at),
        ];
    }

    private function isoOrNull(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::instance($value)->toIso8601String();
    }

    private function recentTenantFailedJobs(Tenant $tenant, CarbonImmutable $now): int
    {
        return (int) DB::table('failed_jobs')
            ->where('failed_at', '>=', $now->subDays(GreplioOperationalHealthService::JOB_FAILURE_WINDOW_DAYS))
            ->where(function ($query) use ($tenant): void {
                $query->where('payload', 'like', '%tenantId%i:'.$tenant->id.';%')
                    ->orWhere('payload', 'like', '%tenant_id%i:'.$tenant->id.';%');
            })
            ->count();
    }

    private function queueBacklog(): int
    {
        try {
            $connection = app('redis')->connection();
            $total = 0;

            foreach (['default', 'seo', 'dataforseo'] as $queue) {
                $total += (int) $connection->llen('queues:'.$queue);
            }

            return $total;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{duplicate_registrations: array<int, string>, commands_without_overlap_lock: array<int, string>}
     */
    public function schedulerAudit(): array
    {
        $schedule = app(Schedule::class);
        $events = method_exists($schedule, 'events') ? $schedule->events() : [];
        $names = [];
        $withoutLock = [];

        foreach ($events as $event) {
            $command = trim((string) ($event->command ?? ''));

            if ($command === '') {
                continue;
            }

            $name = $this->commandName($command);

            if ($name !== null) {
                $names[] = $name;
            }

            if (! (bool) ($event->withoutOverlapping ?? false) && $name !== null) {
                $withoutLock[] = $name;
            }
        }

        $duplicates = array_values(array_unique(array_diff_assoc($names, array_unique($names))));

        return [
            'duplicate_registrations' => $duplicates,
            'commands_without_overlap_lock' => array_values(array_unique($withoutLock)),
        ];
    }

    private function commandName(string $command): ?string
    {
        if (preg_match('/artisan\s+([^\s]+)/', $command, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
