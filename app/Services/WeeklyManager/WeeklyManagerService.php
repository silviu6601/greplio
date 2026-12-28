<?php

namespace App\Services\WeeklyManager;

use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Models\WeeklyManagerCycle;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ProfileGuard\ProfileGuardService;
use App\Services\ReviewManager\ReviewCenterService;
use App\Services\ReviewManager\ReviewIngestionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * One bounded weekly orchestration for a managed location.
 *
 * The cycle orchestrates due eligible operations through the existing domain
 * services, keeps each operation's identity, eligibility, result and cost, and
 * never invents activity. Provider reads run only when explicitly enabled and
 * due, each in its own failure boundary, so one provider outage never blocks
 * unrelated safe work. A quiet week is only reported when there is enough data
 * to support the claim.
 */
class WeeklyManagerService
{
    /**
     * Execution statuses that represent work genuinely verified on Google.
     */
    private const VERIFIED_EXTERNAL = ['applied_verified'];

    /**
     * Execution statuses that represent isolated simulation only.
     */
    private const VERIFIED_SIMULATED = ['applied_verified_simulated'];

    /**
     * Execution statuses that were submitted but not independently verified.
     */
    private const SUBMITTED_PENDING = ['submitted_awaiting_google_review'];

    public function run(Location $location, string $trigger = 'manual'): WeeklyManagerCycle
    {
        $now = Carbon::now();
        $weekStart = $now->copy()->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();
        $periodKey = $now->format('o-W');
        $lock = Cache::lock("weekly-manager:{$location->getKey()}:{$periodKey}:{$trigger}", 30);

        if (! $lock->get()) {
            $existing = $this->existingCycle($location, $periodKey, $trigger);

            if ($existing instanceof WeeklyManagerCycle) {
                return $existing;
            }

            throw new \RuntimeException('The weekly manager cycle for this location is already running.');
        }

        try {
            $existing = $this->existingCycle($location, $periodKey, $trigger);

            if ($existing instanceof WeeklyManagerCycle) {
                // Running again in the same week renews no provider operation; intelligence is
                // re-prioritized so owner answers and retried collections show.
                return $this->withIntelligence($location, $existing);
            }

            $providerOperations = $this->runProviderOperations($location);

            $cycle = DB::transaction(function () use ($location, $trigger, $now, $weekStart, $weekEnd, $periodKey, $providerOperations): WeeklyManagerCycle {
                $steps = [];
                $startedAt = microtime(true);
                $review = app(ReviewCenterService::class)->overview($location);
                $steps[] = $this->step('reviews_processed', $review, null);

                $topics = app(ContentManagerService::class)->topics($location);
                $steps[] = $this->step('content_topics_reviewed', ['available' => $topics->count()], null);

                $guard = $location->profileGuardScans()->latest('finished_at')->first();
                $profileSnapshot = $location->profileSnapshots()
                    ->where('provider', 'bundle_social')
                    ->whereIn('status', ['completed', 'partial'])
                    ->latest('captured_at')
                    ->first();
                $guardAttention = $this->guardAttention($guard);
                $steps[] = $this->step('profile_guard_reviewed', $guardAttention, null);

                $awaitingApproval = $location->businessActions()
                    ->whereIn('status', ['awaiting_approval', 'approved'])
                    ->count();
                $steps[] = $this->step('owner_decisions_reviewed', ['awaiting_approval' => $awaitingApproval], null);

                $periodCounts = $this->periodActionCounts($location, $weekStart);
                $steps[] = $this->step('period_work_counted', $periodCounts, null);

                $attention = [];

                if ($awaitingApproval > 0) {
                    $attention[] = $awaitingApproval.' profile decision(s) need your attention.';
                }

                foreach ($guardAttention['attention'] as $message) {
                    $attention[] = $message;
                }

                if ((int) ($review['unanswered'] ?? 0) > 0) {
                    $attention[] = (int) $review['unanswered'].' unanswered review(s) need a human reply decision.';
                }

                if ((int) ($review['needs_attention'] ?? 0) > 0) {
                    $attention[] = (int) $review['needs_attention'].' review(s) need careful attention.';
                }

                $incompleteData = $profileSnapshot === null
                    && $guard === null
                    && (int) ($review['total_imported'] ?? 0) === 0;

                if ($guard === null && $profileSnapshot === null) {
                    $attention[] = 'I have not read your connected Google profile yet, so I cannot confirm that it is healthy.';
                } elseif ($guard instanceof ProfileGuardScan && $guard->status === 'failed') {
                    $attention[] = 'The latest profile check could not complete, so I cannot confirm the profile is unchanged.';
                }

                $summary = [
                    'period_start' => $weekStart->toIso8601String(),
                    'period_end' => $weekEnd->toIso8601String(),
                    'reviews' => [
                        'total_imported' => (int) ($review['total_imported'] ?? 0),
                        'unanswered' => (int) ($review['unanswered'] ?? 0),
                        'needs_attention' => (int) ($review['needs_attention'] ?? 0),
                        'awaiting_approval' => (int) ($review['awaiting_approval'] ?? 0),
                    ],
                    'content_topics' => $topics->count(),
                    'profile_guard_risk' => $guard?->risk_level,
                    'unresolved_guard_findings' => $guardAttention['unresolved'],
                    'awaiting_approval' => $awaitingApproval,
                    'completed_actions_this_week' => $periodCounts['verified_external'],
                    'verified_external_this_week' => $periodCounts['verified_external'],
                    'verified_simulated_this_week' => $periodCounts['verified_simulated'],
                    'submitted_pending_this_week' => $periodCounts['submitted_pending'],
                    'attention' => array_values(array_unique($attention)),
                    'quiet' => $attention === [] && ! $incompleteData,
                    'incomplete_data' => $incompleteData,
                ];

                $steps[] = $this->step('next_actions_prepared', [
                    'attention_count' => count($summary['attention']),
                    'quiet' => $summary['quiet'],
                ], null);

                $activity = [
                    'trigger' => $trigger,
                    'period_key' => $periodKey,
                    'provider_calls' => collect($providerOperations)->sum(fn (array $operation): int => (int) ($operation['provider_calls'] ?? 0)),
                    'cost_usd' => round(collect($providerOperations)->sum(fn (array $operation): float => (float) ($operation['cost_usd'] ?? 0.0)), 6),
                    'cost_basis' => 'provider_reported_or_zero',
                    'steps' => $steps,
                    'operations' => $providerOperations,
                    'duration_seconds' => round(microtime(true) - $startedAt, 3),
                ];

                try {
                    return $location->weeklyManagerCycles()->create([
                        'uuid' => (string) Str::uuid(),
                        'tenant_id' => $location->tenant_id,
                        'location_id' => $location->getKey(),
                        'status' => 'completed',
                        'trigger' => $trigger,
                        'period_key' => $periodKey,
                        'summary' => $summary,
                        'activity' => $activity,
                        'started_at' => $now,
                        'finished_at' => $now,
                    ]);
                } catch (Throwable $exception) {
                    $existing = $this->existingCycle($location, $periodKey, $trigger);

                    if ($existing instanceof WeeklyManagerCycle) {
                        return $existing;
                    }

                    throw $exception;
                }
            });

            return $this->withIntelligence($location, $cycle);
        } finally {
            $lock->release();
        }
    }

    /**
     * Adds recurring growth intelligence in its own failure boundary.
     */
    private function withIntelligence(Location $location, WeeklyManagerCycle $cycle): WeeklyManagerCycle
    {
        $previous = $location->weeklyManagerCycles()
            ->whereKeyNot($cycle->getKey())
            ->whereNotNull('summary->intelligence')
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (WeeklyManagerCycle $other): array => (array) $other->summary['intelligence'])
            ->sortByDesc(fn (array $section): string => (string) ($section['observation']['observed_at'] ?? ''))
            ->first();
        $summary = (array) $cycle->summary;

        try {
            $section = app(ContinuousIntelligenceService::class)->run($location, $previous, $summary['intelligence'] ?? null);
        } catch (Throwable $exception) {
            report($exception);
            $summary['intelligence_error'] = 'The growth check could not complete. It will be tried again.';
            $cycle->update(['summary' => $summary]);

            return $cycle;
        }

        if ($section === null) {
            return $cycle;
        }

        unset($summary['intelligence_error']);
        $cycle->update(['summary' => [...$summary, 'intelligence' => $section]]);

        return $cycle;
    }

    /**
     * Executes due provider-backed operations outside the database transaction
     * so a slow or failing provider call cannot hold locks or block the
     * retained-state summary. Every operation is independently isolated.
     *
     * @return array<int, array<string, mixed>>
     */
    private function runProviderOperations(Location $location): array
    {
        $operations = [];
        $operations[] = $this->reviewRefreshOperation($location);
        $operations[] = $this->guardRefreshOperation($location);

        return array_values(array_filter($operations));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reviewRefreshOperation(Location $location): ?array
    {
        $latestImport = $location->businessReviewImports()->latest('created_at')->first();
        $due = $latestImport === null || $latestImport->created_at->lt(now()->subHours(12));

        if (! $due) {
            return null;
        }

        return $this->providerOperation(
            'reviews_refreshed',
            fn (): array => ['imported' => app(ReviewIngestionService::class)->refresh($location)],
            "Review synchronization for {$location->name}",
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function guardRefreshOperation(Location $location): ?array
    {
        $latest = $location->profileGuardScans()->latest('finished_at')->first();
        $due = $latest === null || $latest->finished_at === null || $latest->finished_at->lt(now()->subHours(12));

        if (! $due) {
            return null;
        }

        return $this->providerOperation(
            'profile_guard_checked',
            function () use ($location): array {
                $scan = app(ProfileGuardService::class)->request($location, 'weekly');

                return [
                    'scan_id' => app(ProfileGuardService::class)->run($scan)->getKey(),
                ];
            },
            "Profile Guard check for {$location->name}",
        );
    }

    /**
     * @param  \Closure(): array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function providerOperation(string $key, \Closure $operation, string $label): array
    {
        $enabled = (bool) config('weekly_manager.provider_refresh_enabled', false);
        $startedAt = Carbon::now();

        if (! $enabled) {
            return [
                'key' => $key,
                'label' => $label,
                'status' => 'deferred',
                'eligibility' => 'due',
                'started_at' => $startedAt->toIso8601String(),
                'finished_at' => null,
                'provider_calls' => 0,
                'cost_usd' => 0.0,
                'reason' => 'Provider refresh is disabled for this environment.',
                'retryable' => true,
            ];
        }

        try {
            $result = $operation();

            return [
                'key' => $key,
                'label' => $label,
                'status' => 'completed',
                'eligibility' => 'due',
                'started_at' => $startedAt->toIso8601String(),
                'finished_at' => Carbon::now()->toIso8601String(),
                'provider_calls' => 1,
                'cost_usd' => 0.0,
                'result' => $result,
                'retryable' => false,
            ];
        } catch (Throwable $exception) {
            return [
                'key' => $key,
                'label' => $label,
                'status' => 'failed',
                'eligibility' => 'due',
                'started_at' => $startedAt->toIso8601String(),
                'finished_at' => Carbon::now()->toIso8601String(),
                'provider_calls' => 1,
                'cost_usd' => 0.0,
                'reason' => $exception->getMessage(),
                'retryable' => true,
            ];
        }
    }

    private function existingCycle(Location $location, string $periodKey, string $trigger): ?WeeklyManagerCycle
    {
        return $location->weeklyManagerCycles()
            ->where('period_key', $periodKey)
            ->where('trigger', $trigger)
            ->latest('finished_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function step(string $key, array $result, ?string $reason): array
    {
        return [
            'key' => $key,
            'status' => 'completed',
            'started_at' => Carbon::now()->toIso8601String(),
            'finished_at' => Carbon::now()->toIso8601String(),
            'result' => $result,
            'reason' => $reason,
        ];
    }

    /**
     * @return array{unresolved: int, attention: array<int, string>}
     */
    private function guardAttention(?ProfileGuardScan $guard): array
    {
        if (! $guard instanceof ProfileGuardScan) {
            return ['unresolved' => 0, 'attention' => []];
        }

        $resolutions = (array) ($guard->resolutions ?? []);
        $attention = [];
        $unresolved = 0;

        foreach ((array) ($guard->findings ?? []) as $finding) {
            if (! is_array($finding)) {
                continue;
            }

            $type = (string) ($finding['type'] ?? '');
            $severity = (string) ($finding['severity'] ?? 'low');
            $requiresInput = (bool) ($finding['requires_customer_input'] ?? false);
            $resolution = $resolutions[$type] ?? null;
            $resolved = is_array($resolution) && ($resolution['status'] ?? null) === 'resolved';

            if ($resolved || ! $requiresInput || ! in_array($severity, ['medium', 'high'], true)) {
                continue;
            }

            $unresolved++;

            if ($severity === 'high') {
                $attention[] = 'Profile Guard found a high-priority change to review.';
            } elseif ($unresolved === 1) {
                $attention[] = 'Profile Guard found an actionable profile item to review.';
            }
        }

        return ['unresolved' => $unresolved, 'attention' => $attention];
    }

    /**
     * @return array{verified_external: int, verified_simulated: int, submitted_pending: int}
     */
    private function periodActionCounts(Location $location, Carbon $weekStart): array
    {
        $counts = ['verified_external' => 0, 'verified_simulated' => 0, 'submitted_pending' => 0];
        $actions = $location->businessActions()
            ->where(function ($query) use ($weekStart): void {
                $query->where('verified_at', '>=', $weekStart)
                    ->orWhere('executed_at', '>=', $weekStart)
                    ->orWhere('authorized_at', '>=', $weekStart);
            })
            ->get(['execution_status']);

        foreach ($actions as $action) {
            if (in_array($action->execution_status, self::VERIFIED_EXTERNAL, true)) {
                $counts['verified_external']++;
            } elseif (in_array($action->execution_status, self::VERIFIED_SIMULATED, true)) {
                $counts['verified_simulated']++;
            } elseif (in_array($action->execution_status, self::SUBMITTED_PENDING, true)) {
                $counts['submitted_pending']++;
            }
        }

        return $counts;
    }
}
