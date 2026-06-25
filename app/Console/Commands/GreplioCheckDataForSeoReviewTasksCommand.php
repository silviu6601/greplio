<?php

namespace App\Console\Commands;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Signature('greplio:check-dataforseo-review-tasks {--tenant-id= : Restrict to one tenant id} {--location-id= : Restrict to one location id} {--limit=50 : Maximum sync runs to dispatch} {--min-age-minutes=1 : Minimum sync run age before dispatch}')]
#[Description('Dispatch Greplio review sync jobs for DataForSEO Google Reviews tasks that are ready.')]
class GreplioCheckDataForSeoReviewTasksCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DataForSeoClient $client, DataForSeoDiagnosticsLogger $diagnosticsLogger): int
    {
        try {
            $response = $client->getGoogleReviewsTasksReady();
            $readyTaskItems = $this->readyTaskItems($response);
            $readyTaskIds = $readyTaskItems->pluck('id')->all();
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($readyTaskIds === []) {
            $diagnosticsLogger->debug('dataforseo.reviews.tasks_ready.checked', [
                'endpoint' => '/v3/business_data/google/reviews/tasks_ready',
                'status_code' => data_get($response, 'status_code'),
                'status_message' => data_get($response, 'status_message'),
                'returned_task_ids_count' => 0,
                'local_candidate_count' => 0,
                'matched_task_ids_count' => 0,
                'matched_task_fingerprints' => [],
                'unmatched_task_ids_count' => 0,
                'unmatched_task_fingerprints' => [],
                'dispatched_jobs_count' => 0,
                'tenant_id' => $this->option('tenant-id'),
                'location_id' => $this->option('location-id'),
            ]);

            $this->info('No DataForSEO review tasks are ready.');

            return self::SUCCESS;
        }

        $dispatched = 0;
        $localDiagnostics = $this->localTaskDiagnostics($readyTaskIds);
        $tagDiagnostics = $this->tagTaskDiagnostics($readyTaskItems);

        $query = ReviewSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('status', ReviewSyncStatus::RUNNING)
            ->whereIn(DB::raw('LOWER(TRIM(raw_task_id))'), $readyTaskIds)
            ->whereNull('metadata->ready_dispatch_queued_at')
            ->where('started_at', '<=', now()->subMinutes($this->minAgeMinutes()))
            ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
            ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId))
            ->oldest('id')
            ->limit($this->limit());

        $matchedTaskIds = [];

        $query->get()->each(function (ReviewSyncRun $syncRun) use (&$dispatched, &$matchedTaskIds): void {
            $matchedTaskIds[] = $this->normalizeTaskId($syncRun->raw_task_id);
            $this->markReadyDispatchQueued($syncRun, 'dataforseo_tasks_ready');

            DataForSeoReviewSyncJob::dispatch(
                $syncRun->location_id,
                $syncRun->external_location_identity_id,
                [
                    'trigger' => 'dataforseo_tasks_ready',
                ],
                $syncRun->id,
            );

            $dispatched++;
        });

        $readyTaskItems
            ->reject(fn (array $item): bool => in_array($item['id'], $matchedTaskIds, true))
            ->each(function (array $item) use (&$dispatched, &$matchedTaskIds): void {
                $syncRunId = $this->syncRunIdFromTag($item['tag'] ?? null, 'review_sync_run');

                if ($syncRunId === null) {
                    return;
                }

                $syncRun = ReviewSyncRun::query()
                    ->whereKey($syncRunId)
                    ->where('provider_slug', 'dataforseo')
                    ->where('status', ReviewSyncStatus::RUNNING)
                    ->whereNull('metadata->ready_dispatch_queued_at')
                    ->where('started_at', '<=', now()->subMinutes($this->minAgeMinutes()))
                    ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
                    ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId))
                    ->first();

                if ($syncRun === null) {
                    return;
                }

                $this->markReadyDispatchQueued($syncRun, 'dataforseo_tasks_ready_tag_match', [
                    'raw_task_id_recovered_from_tag' => true,
                    'previous_raw_task_fingerprint' => filled($syncRun->raw_task_id) ? $this->taskFingerprint((string) $syncRun->raw_task_id) : null,
                ], $item['id']);

                $matchedTaskIds[] = $item['id'];

                DataForSeoReviewSyncJob::dispatch(
                    $syncRun->location_id,
                    $syncRun->external_location_identity_id,
                    [
                        'trigger' => 'dataforseo_tasks_ready_tag_match',
                    ],
                    $syncRun->id,
                );

                $dispatched++;
            });

        $matchedTaskIds = array_values(array_unique($matchedTaskIds));
        $unmatchedTaskIds = array_values(array_diff($readyTaskIds, $matchedTaskIds));
        $unmatchedDiagnostics = $this->unmatchedTaskDiagnostics($unmatchedTaskIds);

        $diagnosticsLogger->debug('dataforseo.reviews.tasks_ready.checked', [
            'endpoint' => '/v3/business_data/google/reviews/tasks_ready',
            'status_code' => data_get($response, 'status_code'),
            'status_message' => data_get($response, 'status_message'),
            'returned_task_ids_count' => count($readyTaskIds),
            'local_candidate_count' => $localDiagnostics['candidate_count'],
            'local_candidate_status_counts' => $localDiagnostics['status_counts'],
            'local_candidate_dispatchable_count' => $localDiagnostics['dispatchable_count'],
            'tag_candidate_count' => $tagDiagnostics['candidate_count'],
            'tag_candidate_status_counts' => $tagDiagnostics['status_counts'],
            'matched_task_ids_count' => count($matchedTaskIds),
            'matched_task_fingerprints' => $this->taskFingerprints($matchedTaskIds),
            'unmatched_task_ids_count' => count($unmatchedTaskIds),
            'unmatched_task_fingerprints' => $this->taskFingerprints($unmatchedTaskIds),
            'unmatched_reason_counts' => $unmatchedDiagnostics,
            'dispatched_jobs_count' => $dispatched,
            'tenant_id' => $this->option('tenant-id'),
            'location_id' => $this->option('location-id'),
        ]);

        $this->info("Dispatched {$dispatched} review sync job(s).");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $readyTaskIds
     * @return array{candidate_count: int, status_counts: array<string, int>, dispatchable_count: int}
     */
    private function localTaskDiagnostics(array $readyTaskIds): array
    {
        $candidateRuns = $this->scopedProviderRuns()
            ->whereIn(DB::raw('LOWER(TRIM(raw_task_id))'), $readyTaskIds)
            ->get(['status', 'started_at', 'metadata']);

        return [
            'candidate_count' => $candidateRuns->count(),
            'status_counts' => $candidateRuns->countBy('status')->all(),
            'dispatchable_count' => $candidateRuns
                ->filter(fn (ReviewSyncRun $syncRun): bool => $syncRun->status === ReviewSyncStatus::RUNNING
                    && $syncRun->started_at !== null
                    && $syncRun->started_at->lte(now()->subMinutes($this->minAgeMinutes()))
                    && blank(data_get($syncRun->metadata, 'ready_dispatch_queued_at')))
                ->count(),
        ];
    }

    /**
     * @param  Collection<int, array{id: string, tag: ?string}>  $readyTaskItems
     * @return array{candidate_count: int, status_counts: array<string, int>}
     */
    private function tagTaskDiagnostics(Collection $readyTaskItems): array
    {
        $syncRunIds = $readyTaskItems
            ->map(fn (array $item): ?int => $this->syncRunIdFromTag($item['tag'] ?? null, 'review_sync_run'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($syncRunIds === []) {
            return [
                'candidate_count' => 0,
                'status_counts' => [],
            ];
        }

        $candidateRuns = $this->scopedProviderRuns()
            ->whereKey($syncRunIds)
            ->get(['status', 'metadata']);

        return [
            'candidate_count' => $candidateRuns->count(),
            'status_counts' => $candidateRuns->countBy('status')->all(),
        ];
    }

    /**
     * @param  array<int, string>  $unmatchedTaskIds
     * @return array<string, int>
     */
    private function unmatchedTaskDiagnostics(array $unmatchedTaskIds): array
    {
        if ($unmatchedTaskIds === []) {
            return [];
        }

        $scopedRuns = $this->scopedProviderRuns()
            ->whereIn(DB::raw('LOWER(TRIM(raw_task_id))'), $unmatchedTaskIds)
            ->get(['status', 'raw_task_id', 'started_at', 'metadata']);

        $unscopedTaskIds = ReviewSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->whereIn(DB::raw('LOWER(TRIM(raw_task_id))'), $unmatchedTaskIds)
            ->pluck('raw_task_id')
            ->filter()
            ->map(fn (string $taskId): string => $this->normalizeTaskId($taskId))
            ->unique();

        return [
            'local_terminal' => $scopedRuns
                ->whereIn('status', [ReviewSyncStatus::COMPLETED, ReviewSyncStatus::FAILED])
                ->count(),
            'local_not_running' => $scopedRuns
                ->reject(fn (ReviewSyncRun $syncRun): bool => $syncRun->status === ReviewSyncStatus::RUNNING)
                ->count(),
            'local_too_young' => $scopedRuns
                ->filter(fn (ReviewSyncRun $syncRun): bool => $syncRun->status === ReviewSyncStatus::RUNNING
                    && $syncRun->started_at !== null
                    && $syncRun->started_at->gt(now()->subMinutes($this->minAgeMinutes())))
                ->count(),
            'local_already_dispatched' => $scopedRuns
                ->filter(fn (ReviewSyncRun $syncRun): bool => $syncRun->status === ReviewSyncStatus::RUNNING
                    && filled(data_get($syncRun->metadata, 'ready_dispatch_queued_at')))
                ->count(),
            'local_missing_started_at' => $scopedRuns
                ->filter(fn (ReviewSyncRun $syncRun): bool => $syncRun->status === ReviewSyncStatus::RUNNING
                    && $syncRun->started_at === null)
                ->count(),
            'out_of_scope' => max(0, $unscopedTaskIds->count() - $scopedRuns->pluck('raw_task_id')->filter()->map(fn (string $taskId): string => $this->normalizeTaskId($taskId))->unique()->count()),
            'untracked' => max(0, count($unmatchedTaskIds) - $unscopedTaskIds->count()),
        ];
    }

    private function scopedProviderRuns(): Builder
    {
        return ReviewSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
            ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId));
    }

    /**
     * @param  array<int, string>  $taskIds
     * @return array<int, string>
     */
    private function taskFingerprints(array $taskIds): array
    {
        return collect($taskIds)
            ->map(fn (string $taskId): string => $this->taskFingerprint($taskId))
            ->unique()
            ->take(25)
            ->values()
            ->all();
    }

    private function taskFingerprint(string $taskId): string
    {
        return substr(hash('sha256', $taskId), 0, 12);
    }

    /**
     * @return array<int, string>
     */
    private function readyTaskItems(array $response): Collection
    {
        $items = collect(data_get($response, 'tasks.0.result', []))
            ->merge(collect(data_get($response, 'tasks', []))->pluck('result')->flatten(1))
            ->filter(fn (mixed $item): bool => is_array($item));

        return $items
            ->map(fn (array $item): array => [
                'id' => $this->normalizeTaskId(data_get($item, 'id') ?? data_get($item, 'task_id')),
                'tag' => filled(data_get($item, 'tag')) ? (string) data_get($item, 'tag') : null,
            ])
            ->filter(fn (array $item): bool => filled($item['id']))
            ->unique('id')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function markReadyDispatchQueued(ReviewSyncRun $syncRun, string $trigger, array $metadata = [], mixed $taskId = null): void
    {
        $normalizedTaskId = $this->normalizeTaskId($taskId ?? $syncRun->raw_task_id);

        $syncRun->update([
            'raw_task_id' => $normalizedTaskId,
            'metadata' => array_merge($syncRun->metadata ?? [], $metadata, [
                'ready_dispatch_queued_at' => now()->toISOString(),
                'ready_dispatch_trigger' => $trigger,
                'ready_dispatch_task_fingerprint' => $this->taskFingerprint($normalizedTaskId),
            ]),
        ]);
    }

    private function normalizeTaskId(mixed $taskId): string
    {
        return strtolower(trim((string) $taskId));
    }

    private function syncRunIdFromTag(?string $tag, string $prefix): ?int
    {
        if ($tag === null || ! str_starts_with($tag, $prefix.':')) {
            return null;
        }

        $id = substr($tag, strlen($prefix) + 1);

        return ctype_digit($id) ? (int) $id : null;
    }

    private function limit(): int
    {
        return max(1, min(1000, (int) $this->option('limit')));
    }

    private function minAgeMinutes(): int
    {
        return max(0, (int) $this->option('min-age-minutes'));
    }
}
