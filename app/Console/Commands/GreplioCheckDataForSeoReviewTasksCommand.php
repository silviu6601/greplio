<?php

namespace App\Console\Commands;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('greplio:check-dataforseo-review-tasks {--tenant-id= : Restrict to one tenant id} {--location-id= : Restrict to one location id} {--limit=50 : Maximum sync runs to dispatch} {--min-age-minutes=1 : Minimum sync run age before dispatch}')]
#[Description('Dispatch Greplio review sync jobs for DataForSEO Google Reviews tasks that are ready.')]
class GreplioCheckDataForSeoReviewTasksCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DataForSeoClient $client): int
    {
        try {
            $readyTaskIds = $this->readyTaskIds($client->getGoogleReviewsTasksReady());
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($readyTaskIds === []) {
            $this->info('No DataForSEO review tasks are ready.');

            return self::SUCCESS;
        }

        $dispatched = 0;

        $query = ReviewSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('status', ReviewSyncStatus::RUNNING)
            ->whereIn('raw_task_id', $readyTaskIds)
            ->where('started_at', '<=', now()->subMinutes($this->minAgeMinutes()))
            ->when($this->option('tenant-id'), fn (Builder $query, mixed $tenantId): Builder => $query->where('tenant_id', $tenantId))
            ->when($this->option('location-id'), fn (Builder $query, mixed $locationId): Builder => $query->where('location_id', $locationId))
            ->oldest('id')
            ->limit($this->limit());

        $query->get()->each(function (ReviewSyncRun $syncRun) use (&$dispatched): void {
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

        $this->info("Dispatched {$dispatched} review sync job(s).");

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function readyTaskIds(array $response): array
    {
        $items = collect(data_get($response, 'tasks.0.result', []))
            ->merge(collect(data_get($response, 'tasks', []))->pluck('result')->flatten(1))
            ->filter(fn (mixed $item): bool => is_array($item));

        return $items
            ->map(fn (array $item): mixed => data_get($item, 'id') ?? data_get($item, 'task_id'))
            ->filter(fn (mixed $taskId): bool => is_string($taskId) || is_numeric($taskId))
            ->map(fn (mixed $taskId): string => trim((string) $taskId))
            ->filter()
            ->unique()
            ->values()
            ->all();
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
