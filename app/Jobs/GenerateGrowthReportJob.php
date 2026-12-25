<?php

namespace App\Jobs;

use App\Models\ProspectReport;
use App\Services\GrowthReport\GrowthReportBuilder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A failure leaves the previous report page in place. */
class GenerateGrowthReportJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public int $timeout = 1500;

    public function __construct(public int $reportId) {}

    public function uniqueId(): string
    {
        return 'growth-report:'.$this->reportId;
    }

    public function handle(GrowthReportBuilder $builder): void
    {
        $report = ProspectReport::query()->find($this->reportId);

        if (config('growth_report.enabled') && $report instanceof ProspectReport && $report->isPubliclyAvailable()) {
            $builder->build($report);
        }
    }
}
