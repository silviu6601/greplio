<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 27B — materialize the canonical Reportable Reviews rows from the
 * validated Step 27A.1 corpus. Read-only for the AI provider: 0 paid calls,
 * the stored canonical analyses decide.
 */
#[Signature('greplio:reportable-reviews:materialize {--tenant-id=} {--location-id=}')]
#[Description('Project the canonical reportability analyses onto the production Reportable Reviews rows (0 AI calls).')]
class GreplioMaterializeReportableReviewsCommand extends Command
{
    public function handle(ReportableReviewCaseService $cases): int
    {
        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId > 0 && Tenant::query()->find($tenantId) === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        $locationId = (int) $this->option('location-id');
        $tenants = $tenantId > 0
            ? Tenant::query()->whereKey($tenantId)->pluck('id')
            : Tenant::query()->pluck('id');

        $totals = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($tenants as $id) {
            $result = $cases->materializeTenant((int) $id, $locationId > 0 ? $locationId : null);

            $totals = [
                'created' => $totals['created'] + $result['created'],
                'updated' => $totals['updated'] + $result['updated'],
                'skipped' => $totals['skipped'] + $result['skipped'],
            ];
        }

        $this->table(['Key', 'Value'], [
            ['rows created', (string) $totals['created']],
            ['rows updated', (string) $totals['updated']],
            ['rows skipped', (string) $totals['skipped']],
            ['canonical engine enabled', $cases->enabled() ? 'yes' : 'no'],
            ['policy pack', $cases->policyPackSummary()['version']],
        ]);

        return self::SUCCESS;
    }
}
