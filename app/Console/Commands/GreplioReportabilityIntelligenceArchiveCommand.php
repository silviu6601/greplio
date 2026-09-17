<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportabilityForensicArchiveService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 27A — build the single downloadable forensic ZIP from the shadow store.
 * Read-only: 0 AI calls, no production mutation.
 */
#[Signature('greplio:reportability-intelligence:archive {--tenant-id=}')]
#[Description('Build the Reportability Intelligence forensic ZIP (read-only, 0 AI calls).')]
class GreplioReportabilityIntelligenceArchiveCommand extends Command
{
    public function handle(ReportabilityForensicArchiveService $archive): int
    {
        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId <= 0) {
            $this->error('--tenant-id is required.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        $result = $archive->build($tenant);
        $metrics = $result['metrics'];

        $this->table(['Key', 'Value'], [
            ['zip', $result['zip']],
            ['sha256', $result['sha256']],
            ['size (bytes)', (string) $result['size_bytes']],
            ['zip valid', $result['zip_valid'] ? 'yes' : 'no'],
            ['secret scan', $result['secret_scan']['result']],
            ['files scanned', (string) $result['secret_scan']['files_scanned']],
            ['prompt version', $result['prompt_version']],
            ['policy pack', (string) data_get($metrics, 'policy.version')],
            ['reviews analyzed', (string) $metrics['total_analyzed']],
            ['strong cases', (string) ($metrics['verdicts']['STRONG_CASE'] ?? 0)],
            ['report recommendations', (string) $metrics['report_recommendations']],
            ['current candidates rejected', (string) $metrics['current_candidates_rejected']],
        ]);

        return self::SUCCESS;
    }
}
