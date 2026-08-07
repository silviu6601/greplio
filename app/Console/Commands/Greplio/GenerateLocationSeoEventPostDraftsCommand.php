<?php

namespace App\Console\Commands\Greplio;

use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventPostDraftService;
use Illuminate\Console\Command;

class GenerateLocationSeoEventPostDraftsCommand extends Command
{
    protected $signature = 'greplio:generate-location-seo-event-post-drafts
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--dry-run : Preview only}
                            {--overwrite-safe : Overwrite existing drafts}
                            {--limit= : Max opportunities to process}';

    protected $description = 'Generate simple Brand Voice-aware SEO post drafts for event opportunities';

    public function handle(LocationSeoEventPostDraftService $service): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }

        $dryRun = $this->option('dry-run');
        $this->info($dryRun ? 'DRY RUN' : 'Generating drafts...');

        $opps = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->with(['location', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting'])
            ->when($this->option('limit'), fn ($q, $lim) => $q->limit((int) $lim))
            ->get();

        $stats = [
            'total' => $opps->count(),
            'good_fit' => 0,
            'verify_first' => 0,
            'not_suitable' => 0,
            'outdated' => 0,
            'drafts_generated' => 0,
        ];

        foreach ($opps as $opp) {
            $result = $service->evaluate($opp, $opp->location, $opp->tenant);
            $stats[$result['applicability']]++;

            if ($result['draft_status'] !== LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE) {
                $stats['drafts_generated']++;
                if (! $dryRun) {
                    $service->persist($tenantId, $opp, $result);
                }
            }
        }

        $this->info("Total: {$stats['total']} | Good fit: {$stats['good_fit']} | Verify: {$stats['verify_first']} | Not suitable: {$stats['not_suitable']} | Outdated: {$stats['outdated']} | Drafts: {$stats['drafts_generated']}");

        if ($dryRun) {
            $this->warn('Dry run — nothing persisted.');
        }

        return self::SUCCESS;
    }
}
