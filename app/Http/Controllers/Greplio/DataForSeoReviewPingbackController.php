<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataForSeoReviewPingbackController extends Controller
{
    public function __invoke(
        Request $request,
        DataForSeoReviewPingbackUrlService $pingbackUrlService,
        DataForSeoDiagnosticsLogger $diagnosticsLogger,
    ): JsonResponse {
        $taskId = $this->taskId($request);
        $tokenValid = $pingbackUrlService->tokenIsValid($request->string('token')->toString());

        $diagnosticsLogger->debug('dataforseo.reviews.pingback.received', $this->requestContext($request) + [
            'task_id' => $taskId,
            'token_valid' => $tokenValid,
        ]);

        if (! $tokenValid) {
            $diagnosticsLogger->warning('dataforseo.reviews.pingback.invalid_token', $this->requestContext($request) + [
                'task_id' => $taskId,
                'token_valid' => false,
            ]);

            return response()->json([
                'message' => 'Invalid pingback token.',
            ], 403);
        }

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
            $diagnosticsLogger->warning('dataforseo.reviews.pingback.unknown_task', $this->requestContext($request) + [
                'task_id' => $taskId,
                'token_valid' => true,
                'matched_sync_run_id' => null,
                'dispatched_job' => false,
            ]);

            return response()->json([
                'message' => 'Pingback accepted.',
            ], 202);
        }

        $diagnosticsLogger->debug('dataforseo.reviews.pingback.matched', $this->requestContext($request) + [
            'task_id' => $taskId,
            'sync_run_id' => $syncRun->id,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
            'token_valid' => true,
            'matched_sync_run_id' => $syncRun->id,
            'dispatched_job' => true,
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

    /**
     * @return array<string, mixed>
     */
    private function requestContext(Request $request): array
    {
        return [
            'request_method' => $request->method(),
            'remote_ip' => $request->ip(),
            'cloudflare_connecting_ip' => $request->headers->get('CF-Connecting-IP'),
        ];
    }
}
