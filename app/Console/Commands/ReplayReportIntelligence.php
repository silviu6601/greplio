<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportService;
use Illuminate\Console\Command;

class ReplayReportIntelligence extends Command
{
    protected $signature = 'greplio:replay-intelligence {uuid : Stored report UUID}';

    protected $description = 'Re-run the deterministic and AI stages of a stored report from retained evidence, with no provider calls. Creates a new report row.';

    public function handle(ProspectReportService $service): int
    {
        $source = ProspectReport::query()->where('uuid', (string) $this->argument('uuid'))->first();

        if (! $source instanceof ProspectReport) {
            $this->error('Report not found.');

            return self::FAILURE;
        }

        $replay = $service->replayIntelligence($source);
        $this->info("Replayed {$source->uuid} -> {$replay->uuid} (id {$replay->id}, {$replay->analysis_status}, AI cost \${$replay->estimated_ai_cost_usd}).");

        return self::SUCCESS;
    }
}
