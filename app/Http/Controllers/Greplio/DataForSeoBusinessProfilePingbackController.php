<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataForSeoBusinessProfilePingbackController extends Controller
{
    public function __invoke(
        Request $request,
        DataForSeoBusinessProfilePingbackUrlService $pingbackUrlService,
        DataForSeoDiagnosticsLogger $diagnosticsLogger,
    ): JsonResponse {
        $taskId = $this->taskId($request);
        $tokenValid = $pingbackUrlService->tokenIsValid($request->query('token'));

        $diagnosticsLogger->debug('dataforseo.business_profile.pingback.received', $this->requestContext($request) + [
            'task_id' => $taskId,
            'token_valid' => $tokenValid,
        ]);

        if (! $tokenValid) {
            $diagnosticsLogger->warning('dataforseo.business_profile.pingback.invalid_token', $this->requestContext($request) + [
                'task_id' => $taskId,
                'token_valid' => false,
            ]);

            return response()->json([
                'message' => 'Invalid pingback token.',
            ], 403);
        }

        if ($taskId === null) {
            return response()->json([
                'message' => 'Missing DataForSEO task id.',
            ], 422);
        }

        $syncRun = BusinessProfileSyncRun::query()
            ->where('provider_slug', 'dataforseo')
            ->where('raw_task_id', $taskId)
            ->latest('id')
            ->first();

        if ($syncRun === null) {
            $diagnosticsLogger->warning('dataforseo.business_profile.pingback.unknown_task', $this->requestContext($request) + [
                'task_id' => $taskId,
                'token_valid' => true,
                'matched_sync_run_id' => null,
                'dispatched_job' => false,
            ]);

            return response()->json([
                'message' => 'Pingback accepted.',
            ], 202);
        }

        $diagnosticsLogger->debug('dataforseo.business_profile.pingback.matched', $this->requestContext($request) + [
            'task_id' => $taskId,
            'sync_run_id' => $syncRun->id,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
            'token_valid' => true,
            'matched_sync_run_id' => $syncRun->id,
            'dispatched_job' => true,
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
