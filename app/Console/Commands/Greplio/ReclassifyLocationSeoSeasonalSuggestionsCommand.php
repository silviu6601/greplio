<?php

namespace App\Console\Commands\Greplio;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSeasonalSuitabilityService;
use Illuminate\Console\Command;

class ReclassifyLocationSeoSeasonalSuggestionsCommand extends Command
{
    protected $signature = 'greplio:reclassify-location-seo-seasonal-suggestions
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--dry-run : Preview only}';

    protected $description = 'Reclassify seasonal suggestions based on business type suitability';

    public function handle(LocationSeoSeasonalSuitabilityService $svc): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);
        $dryRun = $this->option('dry-run');

        $query = LocationSeoSuggestion::query()->where('suggestion_type', 'seasonal_content');
        if ($tenantId > 0) {
            $query->where('tenant_id', $tenantId);
        }

        $suggestions = $query->get();
        $changed = 0;
        $alreadyFlagged = 0;
        $suitable = 0;

        foreach ($suggestions as $s) {
            $result = $svc->evaluate($s);
            $flags = $s->content_quality_flags ?? [];

            if ($result['status'] === LocationSeoSeasonalSuitabilityService::NOT_SUITABLE) {
                if (! in_array('not_suitable_for_bar_pub', $flags)) {
                    $flags[] = 'not_suitable_for_bar_pub';
                    $flags[] = 'seasonal_mismatch';
                    if (! $dryRun) {
                        $s->update(['content_quality_flags' => $flags]);
                    }
                    $changed++;
                    $this->line("  NOT_SUITABLE: {$s->title} — {$result['reason']}");
                } else {
                    $alreadyFlagged++;
                }
            } else {
                $suitable++;
            }
        }

        $this->info("Total: {$suggestions->count()} | Changed: {$changed} | Already flagged: {$alreadyFlagged} | Suitable: {$suitable}");

        if ($dryRun) {
            $this->warn('Dry run — nothing persisted.');
        }

        return self::SUCCESS;
    }
}
