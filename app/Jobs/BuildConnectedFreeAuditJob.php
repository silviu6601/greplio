<?php

namespace App\Jobs;

use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\Prospects\ConnectedFreeAuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class BuildConnectedFreeAuditJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $backoff = 5;

    public int $timeout = 1500;

    public int $uniqueFor = 1800;

    public function __construct(public int $reportId) {}

    public function uniqueId(): string
    {
        return 'connected-audit-report:'.$this->reportId;
    }

    public function handle(ConnectedFreeAuditService $service): void
    {
        $report = ProspectReport::query()->findOrFail($this->reportId);
        abort_if($report->audit_mode !== 'connected' || $report->connection_id === null, 404, 'This report is not a connected audit.');
        $service->buildReport($report);
    }

    public function failed(?\Throwable $exception): void
    {
        $report = ProspectReport::query()->find($this->reportId);

        if ($report instanceof ProspectReport) {
            $report->forceFill([
                'status' => 'failed',
                'analysis_status' => 'failed',
                'error_code' => 'job_failed',
                'error_message' => $exception === null ? null : mb_substr($exception->getMessage(), 0, 500),
            ])->save();
        }

        $connection = $report?->connection;

        if ($connection instanceof FreeAuditConnection) {
            $connection->forceFill([
                'status' => 'failed',
                'last_error' => $exception === null ? null : mb_substr($exception->getMessage(), 0, 500),
            ])->save();
        }
    }
}
