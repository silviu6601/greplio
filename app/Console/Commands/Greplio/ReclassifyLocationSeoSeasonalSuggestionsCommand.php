<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\LocationSeoSeasonalSuggestionReclassificationService;
use Illuminate\Console\Command;

class ReclassifyLocationSeoSeasonalSuggestionsCommand extends Command
{
    protected $signature = 'greplio:reclassify-location-seo-seasonal-suggestions
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--dry-run : Preview only}';

    protected $description = 'Reclassify seasonal suggestions based on business type suitability';

    public function handle(LocationSeoSeasonalSuggestionReclassificationService $svc): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);
        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }

        $dryRun = $this->option('dry-run');
        $stats = $svc->reclassify($tenantId, $dryRun);

        $this->info("Scanned: {$stats['scanned']} | Updated: {$stats['updated']} | Unchanged: {$stats['unchanged']} | Marked not_suitable: {$stats['marked_not_suitable']}");

        if ($dryRun) {
            $this->warn('Dry run — nothing persisted.');
        }

        return self::SUCCESS;
    }
}
