<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportService;
use Illuminate\Console\Command;

class RefreshReportEvidence extends Command
{
    protected $signature = 'greplio:refresh-evidence {uuid : Stored report UUID} {--reuse= : Earlier refresh UUID whose paid scan and review task are reused} {--keep-reviews : Keep the retained review texts} {--keyword= : Scan this accepted term instead of the first candidate}';

    protected $description = 'Paid: refresh keyword research, one geographic scan and, unless kept, review texts for a stored report. Creates a new report row.';

    public function handle(ProspectReportService $service): int
    {
        $source = ProspectReport::query()->where('uuid', (string) $this->argument('uuid'))->first();

        if (! $source instanceof ProspectReport) {
            $this->error('Report not found.');

            return self::FAILURE;
        }

        $reuse = $this->option('reuse') ? ProspectReport::query()->where('uuid', (string) $this->option('reuse'))->firstOrFail() : null;
        $report = $service->refreshSelectedEvidence($source, $reuse, (bool) $this->option('keep-reviews'), $this->option('keyword') ?: null);
        $this->info("Refreshed {$source->uuid} -> {$report->uuid} (id {$report->id}, {$report->analysis_status}).");
        $this->line((string) json_encode(data_get($report->source_metadata, 'evidence_refresh'), JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
