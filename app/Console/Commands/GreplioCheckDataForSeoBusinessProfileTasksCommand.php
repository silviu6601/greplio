<?php

namespace App\Console\Commands;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('greplio:check-dataforseo-business-profile-tasks {--tenant-id= : Restrict to one tenant id} {--location-id= : Restrict to one location id} {--limit=50 : Maximum sync runs to dispatch} {--min-age-minutes=1 : Minimum sync run age before dispatch}')]
#[Description('Dispatch Greplio business profile sync jobs for DataForSEO Google My Business Info tasks that are ready.')]
class GreplioCheckDataForSeoBusinessProfileTasksCommand extends Command
{
    public function handle(DataForSeoClient $client): int
    {
        try {
            $readyTaskIds = $this->readyTaskIds($client->getGoogleMyBusinessInfoTasksReady());
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($readyTaskIds === []) {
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

        $query->get()->each(function (BusinessProfileSyncRun $syncRun) use (&$dispatched): void {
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

        $this->info("Dispatched {$dispatched} business profile sync job(s).");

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
