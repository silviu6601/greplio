<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\LocationSeoEventPostIdeaService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GenerateLocationSeoEventPostIdeasCommand extends Command
{
    protected $signature = 'greplio:generate-location-seo-event-post-ideas
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--location= : Optional location ID filter}
                            {--dry-run : Preview only, do not persist}
                            {--limit=12 : Max ideas to generate}
                            {--overwrite-safe : Overwrite existing draft ideas}
                            {--force : Overwrite all ideas including non-draft}';

    protected $description = 'Generate aggregated Brand Voice-aware post ideas from raw event opportunities';

    public function handle(LocationSeoEventPostIdeaService $service): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);

        if ($tenantId <= 0) {
            $this->error('A valid --tenant or --tenant-id is required.');

            return self::FAILURE;
        }

        $dryRun = $this->option('dry-run');
        $this->info($dryRun ? 'DRY RUN — no ideas will be persisted.' : 'Generating post ideas...');

        $result = $service->generateIdeas($tenantId, [
            'dry_run' => $dryRun,
            'overwrite_safe' => $this->option('overwrite-safe'),
            'force' => $this->option('force'),
            'limit' => (int) $this->option('limit'),
        ]);

        $stats = $result['stats'];
        $ideas = $result['ideas'];

        $this->info("Raw opportunities analyzed: {$stats['total_raw_opportunities']}");
        $this->info("Ideas generated: {$stats['total_ideas_generated']}");
        $this->info("Not suitable (hidden): {$stats['not_suitable_count']}");
        $this->info("Locations with ideas: {$stats['locations_with_ideas']}");

        $this->newLine();
        $this->info('Themes found:');
        foreach ($stats['themes_found'] as $theme => $count) {
            $this->line("  {$theme}: {$count} sources");
        }

        $this->newLine();
        $this->info('Generated post ideas:');
        $headers = ['#', 'Location', 'Theme', 'Title', 'Sources', 'Needs check'];
        $rows = [];
        foreach ($ideas as $i => $idea) {
            $rows[] = [
                $i + 1,
                $idea['location_name'] ?? '—',
                $idea['theme'] ?? '—',
                Str::limit($idea['title'] ?? '', 50),
                $idea['source_count'] ?? 0,
                ($idea['needs_source_check'] ?? false) ? 'YES' : 'no',
            ];
        }
        $this->table($headers, $rows);

        if ($dryRun) {
            $this->newLine();
            $this->warn('Dry run complete. No ideas were persisted. Run without --dry-run to save.');
        }

        return self::SUCCESS;
    }
}
