<?php

namespace App\Console\Commands;

use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:debug-dataforseo-ready {--type= : reviews or business_profile}')]
#[Description('Fetch DataForSEO tasks_ready and print safe local match diagnostics.')]
class GreplioDebugDataForSeoReadyCommand extends Command
{
    public function handle(DataForSeoClient $client): int
    {
        if (! $this->debugCommandAllowed()) {
            $this->error('DataForSEO debug ready calls are only allowed locally/testing or when GREPLIO_DATAFORSEO_DEBUG=true.');

            return self::FAILURE;
        }

        $type = (string) $this->option('type');

        if (! in_array($type, ['reviews', 'business_profile'], true)) {
            $this->error('Provide --type=reviews|business_profile.');

            return self::FAILURE;
        }

        try {
            $response = $type === 'reviews'
                ? $client->getGoogleReviewsTasksReady()
                : $client->getGoogleMyBusinessInfoTasksReady();
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $taskIds = $this->readyTaskIds($response);
        $matchedTaskIds = $this->matchedTaskIds($type, $taskIds);

        $this->table(['Field', 'Value'], [
            ['type', $type],
            ['top_status_code', data_get($response, 'status_code')],
            ['top_status_message', data_get($response, 'status_message')],
            ['returned_task_ids', implode(',', $taskIds)],
            ['matched_running_task_ids', implode(',', $matchedTaskIds)],
            ['unmatched_task_ids', implode(',', array_values(array_diff($taskIds, $matchedTaskIds)))],
        ]);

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

    /**
     * @param  array<int, string>  $taskIds
     * @return array<int, string>
     */
    private function matchedTaskIds(string $type, array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $query = $type === 'reviews'
            ? ReviewSyncRun::query()
            : BusinessProfileSyncRun::query();

        return $query
            ->where('provider_slug', 'dataforseo')
            ->where('status', ReviewSyncStatus::RUNNING)
            ->whereIn('raw_task_id', $taskIds)
            ->pluck('raw_task_id')
            ->map(fn (mixed $taskId): string => (string) $taskId)
            ->all();
    }

    private function debugCommandAllowed(): bool
    {
        return filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL)
            || in_array(config('app.env'), ['local', 'testing'], true);
    }
}
