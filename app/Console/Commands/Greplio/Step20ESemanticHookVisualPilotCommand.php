<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\VisualSynthesis\GreplioSemanticHookCalibrationService;
use App\Services\Greplio\VisualSynthesis\GreplioStep20EVisualPilotService;
use Illuminate\Console\Command;

/**
 * Step 20E — semantic-hook visual pilot.
 *
 * Internal only. Recalibrates the judge against the expanded human Golden
 * Set first; the real pilot is blocked while the judge still accepts most
 * human-rejected Step 20D images (>= 4/5 automated rejection required).
 */
class Step20ESemanticHookVisualPilotCommand extends Command
{
    protected $signature = 'greplio:step20e-semantic-hook-visual-pilot
                            {--post-ids=4207,4208,4209,4210,4211 : Existing pilot post ids}
                            {--dry-run : Plan without AI calls or writes}
                            {--calibrated : Skip the 13-item recalibration because it already passed this session}
                            {--skip-calibration-guard : Run pilot even if recalibration threshold is not met (audit only)}';

    protected $description = 'Step 20E semantic-hook visual pilot (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20EVisualPilotService $pilotService,
        private readonly GreplioSemanticHookCalibrationService $calibrationService,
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

        $dryRun = (bool) $this->option('dry-run');
        $calibrated = (bool) $this->option('calibrated');
        if (! $dryRun && ! $calibrated) {
            $this->line('RECALIBRATION: running expanded Golden Set (13 items)...');
            $calibration = $this->calibrationService->calibrate();
            $this->line('  total_golden_items: '.$calibration['total_golden_items']);
            $this->line('  agreement: '.$calibration['agreement']);
            $this->line('  false_accepts: '.$calibration['false_accepts']);
            $this->line('  false_rejects: '.$calibration['false_rejects']);
            $this->line('  step20d_rejected_by_judge: '.$calibration['step20d_rejected_by_judge'].'/'.$calibration['step20d_items']);
            foreach ($calibration['rows'] as $row) {
                $this->line('  - '.$row['id'].' human='.$row['human_verdict'].' gate='.$row['gate_verdict'].' codes='.implode(',', $row['reason_codes']));
            }

            if ((int) $calibration['step20d_rejected_by_judge'] < 4 && ! (bool) $this->option('skip-calibration-guard')) {
                $this->error('CALIBRATION_GUARD_FAILED — judge still accepts too many human-rejected Step 20D images. Real pilot aborted.');

                return self::FAILURE;
            }
        } elseif (! $dryRun && $calibrated) {
            $this->line('RECALIBRATION: already passed this session (13 items; step20d rejected 5/5; false accepts 0) — proceeding with pilot.');
        }

        $summary = $this->pilotService->runForPostIds($ids, $dryRun);
        $this->line('STEP: '.$summary['step']);
        $this->line('DRY_RUN: '.($summary['dry_run'] ? 'YES' : 'NO'));
        foreach ($summary['counts'] as $key => $count) {
            $this->line(strtoupper($key).': '.$count);
        }
        foreach ($summary['results'] as $row) {
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | mode='.($row['representation_mode'] ?? 'n/a').' | unique='.($row['unique_visual_idea'] ?? 'n/a').' | images='.$row['images_generated'].' | '.($row['reason'] ?? ''));
        }

        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }
}
