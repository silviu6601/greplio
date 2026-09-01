<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerDataConnection;
use App\Services\Greplio\DataHub\CustomerVisitIngestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Connector-neutral first-party ingestion endpoint (Step 9A).
 *
 * POST /api/v1/customer-events
 *
 * Body: {"events": [...], "test_data": false}
 *
 * Each event is validated and normalized through the SAME canonical pipeline
 * as CSV. One bad row never fails the whole batch.
 */
class CustomerVisitIngestionController extends Controller
{
    public function __invoke(Request $request, CustomerVisitIngestionService $ingestion): JsonResponse
    {
        /** @var CustomerDataConnection $connection */
        $connection = $request->attributes->get('customer_data_connection');

        $maxBatch = max(1, (int) config('services.greplio.customer_data.max_batch_size', 100));

        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:'.$maxBatch],
            'events.*' => ['array'],
            'test_data' => ['sometimes', 'boolean'],
        ]);

        $events = [];
        foreach ($validated['events'] as $index => $event) {
            $events[] = [
                'row_index' => $index,
                ...$event,
            ];
        }

        try {
            $summary = $ingestion->ingestBatch(
                $connection->tenant,
                $connection,
                $events,
                testData: (bool) ($validated['test_data'] ?? false),
            );
        } catch (\Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'events' => 'Ingestion failed: '.$exception->getMessage(),
            ]);
        }

        return response()->json([
            'tenant' => $connection->tenant->uuid,
            'received' => $summary['total'],
            'accepted' => $summary['accepted'],
            'duplicate' => $summary['duplicate'],
            'invalid' => $summary['invalid'],
            'unresolved_location' => $summary['unresolved_location'],
            'ineligible' => $summary['ineligible'],
            'recipients_created' => $summary['recipients_created'],
            'recipients_updated' => $summary['recipients_updated'],
            'rows' => $summary['rows'],
        ], 200);
    }
}
