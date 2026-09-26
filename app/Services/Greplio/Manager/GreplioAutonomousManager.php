<?php

namespace App\Services\Greplio\Manager;

use App\Constants\LocationStatus;
use App\Constants\ManagerAttentionState;
use App\Constants\ManagerComponentStatus;
use App\Constants\ManagerRunStatus;
use App\Models\Location;
use App\Models\ManagerRun;
use App\Models\ManagerRunComponent;
use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 42 — the single autonomous manager cadence.
 *
 * It does not absorb any domain logic. For every component it asks the due
 * contract whether any expensive work is genuinely warranted, then either
 * consumes the result the specialist manager already produced (when an existing
 * schedule owns that cadence) or delegates to that manager's canonical safe
 * preparation path. The run, the component evidence, the factual work log and
 * the digest are persisted as operational evidence.
 */
class GreplioAutonomousManager
{
    public const VERSION = 'step42:v1';

    private const LOCK_SECONDS = 900;

    private const RUNNING_STALE_MINUTES = 30;

    public function __construct(
        private readonly DashboardOrchestrationService $dashboard,
        private readonly GreplioManagerComponentCatalog $catalog,
        private readonly GreplioManagerWorkLog $workLog,
        private readonly GreplioManagerDigestService $digest,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function run(Tenant $tenant, bool $dryRun = false, string $trigger = 'manual', ?Carbon $now = null): array
    {
        $now = $now instanceof Carbon ? $now->copy() : Carbon::now();
        $locations = $this->activeLocations($tenant);

        if ($locations->isEmpty()) {
            return $this->summary($tenant, $trigger, $dryRun, null, 'INACTIVE_TENANT', $now, [], [], [
                'skipped_reason' => 'no_active_location',
            ]);
        }

        if ($dryRun) {
            return $this->dryRun($tenant, $trigger, $now, $locations);
        }

        if ($this->overlapping($tenant, $now)) {
            return $this->summary($tenant, $trigger, false, null, 'OVERLAP_SKIPPED', $now, [], [], [
                'skipped_reason' => 'overlapping_run',
            ]);
        }

        $lock = Cache::lock('greplio-manager-run:tenant:'.$tenant->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->summary($tenant, $trigger, false, null, 'OVERLAP_SKIPPED', $now, [], [], [
                'skipped_reason' => 'tenant_run_locked',
            ]);
        }

        try {
            return $this->execute($tenant, $trigger, $now, $locations);
        } finally {
            $lock->release();
        }
    }

    /**
     * Dry run: determine what is due, explain it, and prove that nothing is
     * written, no AI and no provider is called.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function dryRun(Tenant $tenant, string $trigger, Carbon $now, Collection $locations): array
    {
        $context = $this->context($tenant, $locations, true, $now);
        $rows = [];

        foreach ($this->catalog->components() as $component) {
            try {
                $decision = ($component->due)($context);
            } catch (Throwable) {
                $rows[] = [
                    'component' => $component->key,
                    'owner' => $component->owner,
                    'status' => ManagerComponentStatus::FAILED,
                    'due' => false,
                    'due_reason' => null,
                    'skip_reason' => 'due_check_failed',
                    'would_use_ai' => false,
                    'would_use_provider' => false,
                    'would_prepare' => [],
                    'human_attention_state' => $context->ownerState($component->owner),
                ];

                continue;
            }

            $rows[] = [
                'component' => $component->key,
                'owner' => $component->owner,
                'status' => $decision->due ? 'DUE' : ManagerComponentStatus::SKIPPED,
                'due' => $decision->due,
                'due_reason' => $decision->due ? $decision->reason : null,
                'skip_reason' => $decision->due ? null : $decision->skipReason,
                'would_use_ai' => $decision->wouldUseAi,
                'would_use_provider' => $decision->wouldUseProvider,
                'would_prepare' => $decision->wouldPrepare,
                'human_attention_state' => $context->ownerState($component->owner),
                'existing_schedule_owns' => $component->existingScheduleOwns,
            ];
        }

        $due = count(array_filter($rows, fn (array $row): bool => ($row['due'] ?? false) === true));

        return $this->summary($tenant, $trigger, true, null, ManagerRunStatus::COMPLETED, $now, $rows, [
            'needs_you' => array_values($context->brief['needs_you'] ?? []),
            'ready_for_you' => array_values($context->brief['ready_for_you'] ?? []),
        ], [
            'domain_writes' => 0,
            'ai_calls' => 0,
            'provider_calls' => 0,
            'notifications' => 0,
            'external_writes' => 0,
            'components_due' => $due,
            'components_skipped' => count($rows) - $due,
            'components_executed' => 0,
            'work_items_created' => 0,
        ]);
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function execute(Tenant $tenant, string $trigger, Carbon $now, Collection $locations): array
    {
        $startedAt = microtime(true);
        $context = $this->context($tenant, $locations, false, $now);

        $run = ManagerRun::query()->create([
            'tenant_id' => $tenant->id,
            'trigger' => $trigger,
            'status' => ManagerRunStatus::RUNNING,
            'started_at' => $now,
            'locations_considered' => $locations->count(),
            'version' => self::VERSION,
        ]);

        $rows = [];
        $counters = [
            'components_due' => 0,
            'components_executed' => 0,
            'components_skipped' => 0,
            'components_completed' => 0,
            'components_failed' => 0,
            'warnings_count' => 0,
            'ai_calls' => 0,
            'provider_calls' => 0,
            'safe_work_prepared' => 0,
            'work_items_created' => 0,
        ];
        $activityRows = [];

        foreach ($this->catalog->components() as $component) {
            $componentStarted = Carbon::now();
            $decision = null;

            try {
                $decision = ($component->due)($context);
            } catch (Throwable $exception) {
                $outcome = ManagerComponentOutcome::failed('due_check_failed', 'due_check_failed');
                $this->persistComponent($run, $component, $outcome, $componentStarted, null);
                $counters['components_executed']++;
                $counters['components_failed']++;
                $counters['warnings_count']++;
                $rows[] = $this->row($component, $outcome, $decision);
                $this->logFailure($tenant, $component->key, $exception);

                continue;
            }

            if ($decision->due) {
                $counters['components_due']++;
            }

            // A consume-only component may be observed while skipped: its run
            // callback is read-only by construction and only records evidence.
            if (! $decision->due && $component->existingScheduleOwns) {
                $observation = $this->safeOutcome($component, $context, $decision);
                $outcome = new ManagerComponentOutcome(
                    status: ManagerComponentStatus::SKIPPED,
                    skipReason: $decision->skipReason ?? 'not_due',
                    humanAttentionState: $observation->humanAttentionState
                        ?? $context->ownerState($component->owner)
                        ?? ManagerAttentionState::MONITORING,
                    prepared: $observation->prepared,
                    workLog: $observation->workLog,
                );
            } elseif (! $decision->due) {
                $outcome = ManagerComponentOutcome::skipped(
                    $decision->skipReason ?? 'not_due',
                    $context->ownerState($component->owner) ?? ManagerAttentionState::MONITORING,
                );
            } else {
                $outcome = $this->safeOutcome($component, $context, $decision);
            }

            $this->persistComponent($run, $component, $outcome, $componentStarted, $decision);

            if ($outcome->status === ManagerComponentStatus::SKIPPED) {
                $counters['components_skipped']++;
            } else {
                $counters['components_executed']++;
            }

            if ($outcome->status === ManagerComponentStatus::COMPLETED) {
                $counters['components_completed']++;
            }

            if (in_array($outcome->status, [ManagerComponentStatus::WARNING, ManagerComponentStatus::FAILED], true)) {
                $counters['warnings_count']++;
                if ($outcome->status === ManagerComponentStatus::FAILED) {
                    $counters['components_failed']++;
                }
            }

            $counters['ai_calls'] += $outcome->aiCalls;
            $counters['provider_calls'] += $outcome->providerCalls;
            $counters['work_items_created'] += $outcome->workItemsCreated;
            $counters['safe_work_prepared'] += $outcome->workItemsCreated;

            foreach ($outcome->workLog as $activity) {
                $activity['canonical_manager'] = $component->owner;
                $activityRows[] = $activity;
            }

            $rows[] = $this->row($component, $outcome, $decision);
        }

        $handled = $this->workLog->record($tenant, $run, $activityRows, $now);

        $digest = $this->digest->recordFor($tenant, $run, $context->brief, deliver: true);

        $status = $this->overallStatus($counters);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $run->forceFill([
            'status' => $status,
            'completed_at' => Carbon::now(),
            'components_due' => $counters['components_due'],
            'components_executed' => $counters['components_executed'],
            'components_skipped' => $counters['components_skipped'],
            'safe_work_prepared' => $counters['safe_work_prepared'],
            'needs_you_count' => count($context->brief['needs_you'] ?? []),
            'ready_for_you_count' => count($context->brief['ready_for_you'] ?? []),
            'handled_count' => $handled,
            'warnings_count' => $counters['warnings_count'],
            'ai_calls' => $counters['ai_calls'],
            'provider_calls' => $counters['provider_calls'],
            'duration_ms' => $durationMs,
            'metadata' => [
                'dry_run' => false,
                'digest_id' => $digest?->id,
                'components' => array_map(fn (array $row): string => (string) $row['component'], $rows),
            ],
        ])->save();

        Log::info('greplio.manager_run', [
            'tenant_id' => (int) $tenant->id,
            'run_id' => (int) $run->id,
            'trigger' => $trigger,
            'locations_checked' => $locations->count(),
            'components_due' => $counters['components_due'],
            'components_skipped' => $counters['components_skipped'],
            'components_completed' => $counters['components_completed'],
            'components_failed' => $counters['components_failed'],
            'work_items_created' => $counters['work_items_created'],
            'needs_you' => count($context->brief['needs_you'] ?? []),
            'ready_for_you' => count($context->brief['ready_for_you'] ?? []),
            'handled' => $handled,
            'ai_calls' => $counters['ai_calls'],
            'provider_calls' => $counters['provider_calls'],
            'warnings' => $counters['warnings_count'],
            'duration_ms' => $durationMs,
        ]);

        return array_merge(
            $this->summary($tenant, $trigger, false, $run->id, $status, $now, $rows, [
                'needs_you' => array_values($context->brief['needs_you'] ?? []),
                'ready_for_you' => array_values($context->brief['ready_for_you'] ?? []),
            ], [
                'handled_count' => $handled,
                'digest_id' => $digest?->id,
                'duration_ms' => $durationMs,
                'status' => $status,
                'external_writes' => 0,
            ]),
            $counters,
        );
    }

    private function safeOutcome(
        ManagerComponentDefinition $component,
        ManagerRunContext $context,
        ManagerDueDecision $decision,
    ): ManagerComponentOutcome {
        try {
            return ($component->run)($context);
        } catch (Throwable $exception) {
            $this->logFailure($context->tenant, $component->key, $exception);

            return ManagerComponentOutcome::warning(
                'component_execution_failed',
                $decision->reason,
                $context->ownerState($component->owner),
            );
        }
    }

    private function persistComponent(
        ManagerRun $run,
        ManagerComponentDefinition $component,
        ManagerComponentOutcome $outcome,
        Carbon $startedAt,
        ?ManagerDueDecision $decision,
    ): void {
        ManagerRunComponent::query()->create([
            'manager_run_id' => $run->id,
            'tenant_id' => $run->tenant_id,
            'component_key' => $component->key,
            'status' => $outcome->status,
            'due_reason' => $outcome->dueReason ?? ($decision?->due === true ? $decision->reason : null),
            'skip_reason' => $outcome->skipReason,
            'started_at' => $startedAt,
            'completed_at' => Carbon::now(),
            'ai_calls' => $outcome->aiCalls,
            'provider_calls' => $outcome->providerCalls,
            'work_items_created' => $outcome->workItemsCreated,
            'human_attention_state' => $outcome->humanAttentionState,
            'error_code' => $outcome->errorCode,
            'dedupe_key' => 'manager-run:'.$run->id.':'.$component->key,
        ]);
    }

    /**
     * @param  array<string, int>  $counters
     */
    private function overallStatus(array $counters): string
    {
        if ($counters['components_failed'] > 0 && $counters['components_failed'] === $counters['components_executed']) {
            return ManagerRunStatus::FAILED;
        }

        return $counters['warnings_count'] > 0
            ? ManagerRunStatus::COMPLETED_WITH_WARNINGS
            : ManagerRunStatus::COMPLETED;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $attention
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function summary(
        Tenant $tenant,
        string $trigger,
        bool $dryRun,
        ?int $runId,
        string $status,
        Carbon $now,
        array $rows,
        array $attention,
        array $extra,
    ): array {
        return [
            'tenant_id' => (int) $tenant->id,
            'tenant_uuid' => (string) $tenant->uuid,
            'run_id' => $runId,
            'trigger' => $trigger,
            'dry_run' => $dryRun,
            'status' => $status,
            'started_at' => $now->toIso8601String(),
            'locations_considered' => $this->activeLocations($tenant)->count(),
            'components' => $rows,
            'needs_you' => $attention['needs_you'] ?? [],
            'ready_for_you' => $attention['ready_for_you'] ?? [],
        ] + $extra;
    }

    private function row(ManagerComponentDefinition $component, ManagerComponentOutcome $outcome, ?ManagerDueDecision $decision): array
    {
        return [
            'component' => $component->key,
            'owner' => $component->owner,
            'status' => $outcome->status,
            'due' => $decision?->due ?? false,
            'due_reason' => $outcome->dueReason ?? ($decision?->due === true ? $decision->reason : null),
            'skip_reason' => $outcome->skipReason,
            'would_use_ai' => $decision?->wouldUseAi ?? false,
            'would_use_provider' => $decision?->wouldUseProvider ?? false,
            'would_prepare' => $decision?->wouldPrepare ?? [],
            'prepared' => $outcome->prepared,
            'human_attention_state' => $outcome->humanAttentionState,
            'error_code' => $outcome->errorCode,
            'existing_schedule_owns' => $component->existingScheduleOwns,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function context(Tenant $tenant, Collection $locations, bool $dryRun, Carbon $now): ManagerRunContext
    {
        return new ManagerRunContext(
            tenant: $tenant,
            locations: $locations,
            dryRun: $dryRun,
            now: $now,
            brief: $this->dashboard->brief($tenant, null, null, 7),
        );
    }

    /**
     * @return Collection<int, Location>
     */
    private function activeLocations(Tenant $tenant): Collection
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();
    }

    private function overlapping(Tenant $tenant, Carbon $now): bool
    {
        return ManagerRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ManagerRunStatus::RUNNING)
            ->where('started_at', '>=', $now->copy()->subMinutes(self::RUNNING_STALE_MINUTES))
            ->exists();
    }

    private function logFailure(Tenant $tenant, string $componentKey, Throwable $exception): void
    {
        // Customer UI never sees provider/internal wording; only the safe class
        // name is recorded here for operators.
        Log::warning('greplio.manager_run.component_failed', [
            'tenant_id' => (int) $tenant->id,
            'component' => $componentKey,
            'exception' => $exception::class,
        ]);
    }
}
