<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\GrowthReport\GrowthReportBuilder;
use App\Services\GrowthReport\GrowthReportCollector;
use Illuminate\Console\Command;

class GenerateGrowthReport extends Command
{
    protected $signature = 'growth-report:generate {report : Prospect report id} {--render : Render the stored snapshot only} {--reassess : Apply current rules to held evidence without buying search data} {--resume : Complete held evidence, buying only what is missing} {--estimate : Show what collecting would cost at most, and buy nothing}';

    protected $description = 'Build the Business Growth Report of one completed prospect report.';

    public function handle(GrowthReportBuilder $builder): int
    {
        $report = ProspectReport::query()->findOrFail($this->argument('report'));
        if ($this->option('estimate')) {
            $estimate = app(GrowthReportCollector::class)->estimate($report);
            $this->table(array_keys($estimate), [array_values($estimate)]);

            return self::SUCCESS;
        }
        match (true) {
            (bool) $this->option('render') => $builder->render($report),
            (bool) $this->option('reassess') => $builder->reassess($report),
            default => $builder->build($report, (bool) $this->option('resume')),
        };
        $this->info("Built the growth report of prospect report {$report->id}.");

        return self::SUCCESS;
    }
}
