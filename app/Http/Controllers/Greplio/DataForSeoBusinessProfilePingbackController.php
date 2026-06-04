<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DataForSeoBusinessProfilePingbackController extends Controller
{
    public function __invoke(Request $request, DataForSeoBusinessProfilePingbackUrlService $pingbackUrlService): JsonResponse
    {
        if (! $pingbackUrlService->tokenIsValid($request->query('token'))) {
            return response()->json([
                'message' => 'Invalid pingback token.',
            ], 403);
        }

        $taskId = $this->taskId($request);

        if ($taskId === null) {
            return response()->json([
                'message' => 'Missing DataForSEO task id.',
            ], 422);
        }

        $syncRun = BusinessProfileSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('raw_task_id', $taskId)
            ->first();

        if ($syncRun === null) {
            Log::info('DataForSEO business profile pingback received for unknown task.', [
                'task_id' => $taskId,
            ]);

            return response()->json([
                'message' => 'Pingback accepted.',
            ], 202);
        }

        Log::info('DataForSEO business profile pingback accepted.', [
            'task_id' => $taskId,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
            'business_profile_sync_run_id' => $syncRun->id,
        ]);

        DataForSeoBusinessProfileSyncJob::dispatch(
            $syncRun->location_id,
            $syncRun->external_location_identity_id,
            [
                'trigger' => 'dataforseo_business_profile_pingback',
            ],
            $syncRun->id,
        );

        return response()->json([
            'message' => 'Pingback accepted.',
        ]);
    }

    private function taskId(Request $request): ?string
    {
        $taskId = $request->query('id')
            ?? $request->query('task_id')
            ?? $request->input('id')
            ?? $request->input('task_id')
            ?? data_get($request->input('tasks'), '0.id')
            ?? data_get($request->input('tasks'), '0.task_id');

        return filled($taskId) ? (string) $taskId : null;
    }
}
