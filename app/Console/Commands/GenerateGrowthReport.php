<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\GrowthReport\GrowthReportBuilder;
use Illuminate\Console\Command;

class GenerateGrowthReport extends Command
{
    protected $signature = 'growth-report:generate {report : Prospect report id} {--render : Render the stored snapshot only}';

    protected $description = 'Build the Business Growth Report of one completed prospect report.';

    public function handle(GrowthReportBuilder $builder): int
    {
        $report = ProspectReport::query()->findOrFail($this->argument('report'));
        $this->option('render') ? $builder->render($report) : $builder->build($report);
        $this->info("Built the growth report of prospect report {$report->id}.");

        return self::SUCCESS;
    }
}
