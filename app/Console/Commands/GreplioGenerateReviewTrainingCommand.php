<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Services\Greplio\ReviewGrowth\ReviewTrainingService;
use Illuminate\Console\Command;

class GreplioGenerateReviewTrainingCommand extends Command
{
    protected $signature = 'greplio:generate-review-training {--tenant= : Tenant id} {--location= : Single location id} {--force : Regenerate even when the fingerprint is fresh} {--limit=5 : Maximum locations}';

    protected $description = 'Generate (off render) the bounded Review Training modules for the active locations.';

    public function handle(ReviewTrainingService $training): int
    {
        $query = Location::query()->orderBy('id');

        if ($this->option('tenant') !== null) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if ($this->option('location') !== null) {
            $query->whereKey((int) $this->option('location'));
        }

        $locations = $query->limit((int) $this->option('limit'))->get();
        $rows = [];
        $generated = 0;
        $cached = 0;

        foreach ($locations as $location) {
            $before = $location->reviewTraining()->first();
            $module = $training->generate($location, (bool) $this->option('force'));
            $cached += $before !== null && $before->source_fingerprint === $module->source_fingerprint && $before->generated_at?->equalTo($module->generated_at) ? 1 : 0;
            $generated += $cached === 0 ? 1 : 0;

            $rows[] = [
                'location' => $location->name,
                'language' => $module->language,
                'status' => $module->compliance_status,
                'provider' => $module->ai_provider ?? '—',
                'model' => $module->ai_model ?? '—',
                'generated_at' => $module->generated_at?->toDateTimeString() ?? '—',
            ];
        }

        $this->table(['Location', 'Language', 'Compliance', 'Provider', 'Model', 'Generated'], $rows);
        $this->info(sprintf('locations=%d generated_or_refreshed=%d cached=%d', $locations->count(), $generated, $cached));

        return self::SUCCESS;
    }
}
