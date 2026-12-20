<?php

namespace App\Console\Commands;

use App\Models\BusinessAction;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use Illuminate\Console\Command;

/**
 * Executes one approved profile change against the isolated simulated
 * provider state. It performs the same authorization, currency and read-back
 * checks as the production path, but writes no Google data.
 */
class ExecuteSimulatedProfileChange extends Command
{
    protected $signature = 'r3:execute-simulated
        {action : BusinessAction id of an approved change}';

    protected $description = 'Execute an approved profile change in the isolated simulation';

    public function handle(ProfileChangeExecutionService $execution): int
    {
        $action = BusinessAction::query()->findOrFail((int) $this->argument('action'));

        try {
            $executed = $execution->executeSimulated($action);
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(json_encode([
            'action_id' => $executed->getKey(),
            'registry_key' => $executed->registry_key,
            'status' => $executed->status,
            'execution_status' => $executed->execution_status,
            'verified_at' => $executed->verified_at?->toIso8601String(),
            'classification' => 'SIMULATED CONNECTED PROFILE',
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
