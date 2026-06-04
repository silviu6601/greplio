<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DataForSeoReviewPingbackController extends Controller
{
    public function __invoke(Request $request, DataForSeoReviewPingbackUrlService $pingbackUrlService): JsonResponse
    {
        if (! $pingbackUrlService->tokenIsValid($request->string('token')->toString())) {
            return response()->json([
                'message' => 'Invalid pingback token.',
            ], 403);
        }

        $taskId = $this->taskId($request);

        if ($taskId === null) {
            return response()->json([
                'message' => 'Missing task id.',
            ], 422);
        }

        $syncRun = ReviewSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('raw_task_id', $taskId)
            ->latest('id')
            ->first();

        if ($syncRun === null) {
            Log::info('DataForSEO review pingback accepted for unknown task.', [
                'task_id' => $taskId,
            ]);

            return response()->json([
                'message' => 'Pingback accepted.',
            ], 202);
        }

        Log::info('DataForSEO review pingback accepted.', [
            'task_id' => $taskId,
            'review_sync_run_id' => $syncRun->id,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
        ]);

        DataForSeoReviewSyncJob::dispatch(
            $syncRun->location_id,
            $syncRun->external_location_identity_id,
            [
                'trigger' => 'dataforseo_pingback',
            ],
            $syncRun->id,
        );

        return response()->json([
            'message' => 'Pingback accepted.',
        ]);
    }

    private function taskId(Request $request): ?string
    {
        $taskId = $request->input('task_id')
            ?? $request->input('id')
            ?? data_get($request->all(), 'tasks.0.id')
            ?? data_get($request->all(), 'tasks.0.task_id');

        if (! is_string($taskId) && ! is_numeric($taskId)) {
            return null;
        }

        $taskId = trim((string) $taskId);

        return $taskId === '' ? null : $taskId;
    }
}
