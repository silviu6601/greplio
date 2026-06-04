<?php

namespace App\Console\Commands;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

#[Signature('greplio:check-dataforseo-business-profile-tasks {--tenant-id= : Restrict to one tenant id} {--location-id= : Restrict to one location id} {--limit=50 : Maximum sync runs to dispatch} {--min-age-minutes=1 : Minimum sync run age before dispatch}')]
#[Description('Dispatch Greplio business profile sync jobs for DataForSEO Google My Business Info tasks that are ready.')]
class GreplioCheckDataForSeoBusinessProfileTasksCommand extends Command
{
    public function handle(DataForSeoClient $client, DataForSeoDiagnosticsLogger $diagnosticsLogger): int
    {
        try {
            $response = $client->getGoogleMyBusinessInfoTasksReady();
            $readyTaskItems = $this->readyTaskItems($response);
            $readyTaskIds = $readyTaskItems->pluck('id')->all();
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($readyTaskIds === []) {
            $diagnosticsLogger->debug('dataforseo.business_profile.tasks_ready.checked', [
                'endpoint' => '/v3/business_data/google/my_business_info/tasks_ready',
                'status_code' => data_get($response, 'status_code'),
                'status_message' => data_get($response, 'status_message'),
                'returned_task_ids_count' => 0,
                'matched_task_ids' => [],
                'unmatched_task_ids' => [],
                'dispatched_jobs_count' => 0,
                'tenant_id' => $this->option('tenant-id'),
                'location_id' => $this->option('location-id'),
            ]);

            $this->info('No DataForSEO business profile tasks are ready.');

            return self::SUCCESS;
        }

        $dispatched = 0;

        $query = BusinessProfileSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('status', ReviewSyncStatus::RUNNING)
            ->whereIn('raw_task_id', $readyTaskIds)
            ->where('started_at', '<=', now()->subMinutes($this->minAgeMinutes()))
            ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
            ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId))
            ->oldest('id')
            ->limit($this->limit());

        $matchedTaskIds = [];

        $query->get()->each(function (BusinessProfileSyncRun $syncRun) use (&$dispatched, &$matchedTaskIds): void {
            $matchedTaskIds[] = (string) $syncRun->raw_task_id;

            DataForSeoBusinessProfileSyncJob::dispatch(
                $syncRun->location_id,
                $syncRun->external_location_identity_id,
                [
                    'trigger' => 'dataforseo_business_profile_tasks_ready',
                ],
                $syncRun->id,
            );

            $dispatched++;
        });

        $readyTaskItems
            ->reject(fn (array $item): bool => in_array($item['id'], $matchedTaskIds, true))
            ->each(function (array $item) use (&$dispatched, &$matchedTaskIds): void {
                $syncRunId = $this->syncRunIdFromTag($item['tag'] ?? null, 'business_profile_sync_run');

                if ($syncRunId === null) {
                    return;
                }

                $syncRun = BusinessProfileSyncRun::query()
                    ->whereKey($syncRunId)
                    ->where('provider_slug', 'dataforseo')
                    ->where('status', ReviewSyncStatus::RUNNING)
                    ->where('started_at', '<=', now()->subMinutes($this->minAgeMinutes()))
                    ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
                    ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId))
                    ->first();

                if ($syncRun === null) {
                    return;
                }

                $syncRun->update([
                    'raw_task_id' => $item['id'],
                    'metadata' => array_merge($syncRun->metadata ?? [], [
                        'raw_task_id_recovered_from_tag' => true,
                        'previous_raw_task_id' => $syncRun->raw_task_id,
                    ]),
                ]);

                $matchedTaskIds[] = $item['id'];

                DataForSeoBusinessProfileSyncJob::dispatch(
                    $syncRun->location_id,
                    $syncRun->external_location_identity_id,
                    [
                        'trigger' => 'dataforseo_business_profile_tasks_ready_tag_match',
                    ],
                    $syncRun->id,
                );

                $dispatched++;
            });

        $diagnosticsLogger->debug('dataforseo.business_profile.tasks_ready.checked', [
            'endpoint' => '/v3/business_data/google/my_business_info/tasks_ready',
            'status_code' => data_get($response, 'status_code'),
            'status_message' => data_get($response, 'status_message'),
            'returned_task_ids_count' => count($readyTaskIds),
            'matched_task_ids' => array_values(array_unique($matchedTaskIds)),
            'unmatched_task_ids' => array_values(array_diff($readyTaskIds, $matchedTaskIds)),
            'dispatched_jobs_count' => $dispatched,
            'tenant_id' => $this->option('tenant-id'),
            'location_id' => $this->option('location-id'),
        ]);

        $this->info("Dispatched {$dispatched} business profile sync job(s).");

        return self::SUCCESS;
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
                'id' => trim((string) (data_get($item, 'id') ?? data_get($item, 'task_id'))),
                'tag' => filled(data_get($item, 'tag')) ? (string) data_get($item, 'tag') : null,
            ])
            ->filter(fn (array $item): bool => $item['id'] !== '')
            ->unique('id')
            ->values();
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
