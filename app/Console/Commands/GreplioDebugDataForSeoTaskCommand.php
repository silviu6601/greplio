<?php

namespace App\Console\Commands;

use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:debug-dataforseo-task {--type= : reviews or business_profile} {--task-id= : DataForSEO task id} {--sync-run-id= : Optional local sync run id}')]
#[Description('Fetch a DataForSEO task result and print a safe summary.')]
class GreplioDebugDataForSeoTaskCommand extends Command
{
    public function handle(DataForSeoClient $client): int
    {
        if (! $this->debugCommandAllowed()) {
            $this->error('DataForSEO debug task calls are only allowed locally/testing or when GREPLIO_DATAFORSEO_DEBUG=true.');

            return self::FAILURE;
        }

        $type = (string) $this->option('type');
        $taskId = (string) $this->option('task-id');

        if (! in_array($type, ['reviews', 'business_profile'], true) || blank($taskId)) {
            $this->error('Provide --type=reviews|business_profile and --task-id.');

            return self::FAILURE;
        }

        try {
            $response = $type === 'reviews'
                ? $client->getGoogleReviewsTask($taskId)
                : $client->getGoogleMyBusinessInfoTask($taskId);
        } catch (DataForSeoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $firstResult = data_get($response, 'tasks.0.result.0');

        $this->table(['Field', 'Value'], [
            ['type', $type],
            ['sync_run_id', $this->option('sync-run-id') ?: '[not supplied]'],
            ['top_status_code', data_get($response, 'status_code')],
            ['top_status_message', data_get($response, 'status_message')],
            ['task_id', data_get($response, 'tasks.0.id') ?? $taskId],
            ['task_status_code', data_get($response, 'tasks.0.status_code')],
            ['task_status_message', data_get($response, 'tasks.0.status_message')],
            ['result_count', data_get($response, 'tasks.0.result_count') ?? count((array) data_get($response, 'tasks.0.result', []))],
            ['first_result_keys', is_array($firstResult) ? implode(',', array_keys($firstResult)) : '[none]'],
        ]);

        return self::SUCCESS;
    }

    private function debugCommandAllowed(): bool
    {
        return filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL)
            || in_array(config('app.env'), ['local', 'testing'], true);
    }
}
