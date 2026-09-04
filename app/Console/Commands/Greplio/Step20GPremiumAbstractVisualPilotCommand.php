<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\VisualSynthesis\GreplioStep20GVisualPilotService;
use Illuminate\Console\Command;

/**
 * Step 20G — premium abstract/branded-editorial image pilot.
 *
 * Reuses the existing Step 20F posts/copy (4372-4376). No new posts; no
 * publication. Step 20F finals are preserved as evidence.
 */
class Step20GPremiumAbstractVisualPilotCommand extends Command
{
    protected $signature = 'greplio:step20g-premium-abstract-visual-pilot
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Step 20F post ids}
                            {--dry-run : Plan without AI calls or writes}
                            {--max-attempts=2 : Max gpt-image-2 generations per post (1-2)}';

    protected $description = 'Step 20G premium abstract / branded-editorial image pilot (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20GVisualPilotService $pilotService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $ids = array_values(array_filter(array_map(
            fn (string $id): ?int => ctype_digit($id) ? (int) $id : null,
            explode(',', (string) $this->option('post-ids')),
        )));
        if ($ids === []) {
            $this->error('No valid post ids provided.');

            return self::FAILURE;
        }
        $maxAttempts = max(1, min(2, (int) $this->option('max-attempts')));
        $summary = $this->pilotService->runForPostIds($ids, (bool) $this->option('dry-run'), $maxAttempts);
        $this->line('STEP: '.$summary['step']);
        $this->line('DRY_RUN: '.($summary['dry_run'] ? 'YES' : 'NO'));
        foreach ($summary['counts'] as $key => $count) {
            $this->line(strtoupper($key).': '.$count);
        }
        foreach ($summary['results'] as $row) {
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | motif='.($row['motif_family'] ?? 'n/a').' | bg='.($row['background'] ?? 'n/a').' | final='.($row['final_image'] ?? 'n/a').' | '.($row['reason'] ?? ''));
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }
}
