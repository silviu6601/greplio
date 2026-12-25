<?php

namespace App\Jobs;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class BuildProspectReportJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public int $timeout = 1500;

    public function __construct(public int $reportId) {}

    public function uniqueId(): string
    {
        return 'prospect-report:'.$this->reportId;
    }

    public function handle(ProspectReportService $reports): void
    {
        $report = ProspectReport::query()->find($this->reportId);

        if ($report instanceof ProspectReport) {
            $authorizationMode = (string) data_get($report->source_metadata, 'authorization_mode', 'public');

            if ($authorizationMode === 'internal_validation') {
                $reports->buildInternalValidation($report);
            } else {
                $reports->build($report);
            }

            if (config('growth_report.enabled') && $report->fresh()?->isPubliclyAvailable()) {
                GenerateGrowthReportJob::dispatch($report->getKey())->onQueue('ai');
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        ProspectReport::query()
            ->whereKey($this->reportId)
            ->where('status', 'queued')
            ->update([
                'status' => 'failed',
                'analysis_status' => 'failed',
                'error_code' => 'job_failed',
                'error_message' => mb_substr((string) $exception?->getMessage(), 0, 1000),
                'updated_at' => now(),
            ]);
    }
}
