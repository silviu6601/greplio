<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\VisualSynthesis\GreplioStep20DVisualPilotService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualCalibrationService;
use Illuminate\Console\Command;

/**
 * Step 20D — truth-constrained visual synthesis pilot.
 *
 * Internal only. Runs the V1 pipeline against the five existing pilot drafts
 * (4207-4211), never creates posts, never publishes, and preserves previous
 * images as durable review evidence.
 */
class Step20DTruthConstrainedVisualPilotCommand extends Command
{
    protected $signature = 'greplio:step20d-truth-constrained-visual-pilot
                            {--post-ids=4207,4208,4209,4210,4211 : Existing pilot post ids}
                            {--dry-run : Plan concepts and eligibility without AI calls or writes}
                            {--calibrate : Run Golden Set pixel calibration before the pilot}';

    protected $description = 'Step 20D truth-constrained visual synthesis V1 pilot (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20DVisualPilotService $pilotService,
        private readonly GreplioVisualCalibrationService $calibrationService,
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

        if ((bool) $this->option('calibrate') && ! (bool) $this->option('dry-run')) {
            $this->line('CALIBRATION: running Golden Set pixel calibration...');
            $calibration = $this->calibrationService->calibrateWithPixels();
            $this->line('  golden_items: '.$calibration['golden_items']);
            $this->line('  agreement: '.$calibration['human_evaluator_agreement']);
            $this->line('  false_accepts: '.$calibration['false_accepts']);
            $this->line('  false_rejects: '.$calibration['false_rejects']);
            foreach ($calibration['rows'] as $row) {
                $this->line('  - '.$row['id'].' human='.$row['human_verdict'].' gate='.$row['gate_verdict'].' codes='.implode(',', $row['reason_codes']));
            }
        }

        $summary = $this->pilotService->runForPostIds($ids, (bool) $this->option('dry-run'));
        $this->line('STEP: '.$summary['step']);
        $this->line('DRY_RUN: '.($summary['dry_run'] ? 'YES' : 'NO'));
        foreach ($summary['counts'] as $key => $count) {
            $this->line(strtoupper($key).': '.$count);
        }
        foreach ($summary['results'] as $row) {
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | images='.$row['images_generated'].' | attempts='.$row['attempts'].' | '.($row['reason'] ?? ''));
        }

        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }
}
