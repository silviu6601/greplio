<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20LSanitizedFullMeaningExperimentService;
use App\Services\Greplio\VisualSynthesis\Step20LContactSheetRenderer;
use Illuminate\Console\Command;

/**
 * Step 20L — sanitized full-meaning image experiment V1.
 *
 * Generates exactly ONE raw gpt-image-2 review candidate per existing post
 * (4372-4376) through FULL POST -> SANITIZED VISUAL MEANING -> gpt-image-2.
 * No posts are created, no copy changes, no attachments, no scheduling
 * changes and no publication.
 */
class Step20LSanitizedFullMeaningExperimentCommand extends Command
{
    protected $signature = 'greplio:step20l-sanitized-full-meaning-experiment
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Google post ids}
                            {--tenant-id=2 : Tenant scope for the experiment}
                            {--render-only : Rebuild contact sheets from the latest manifests without AI calls}
                            {--dry-run : Skip all AI calls and writes}';

    protected $description = 'Step 20L sanitized full-meaning image experiment V1 (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20LSanitizedFullMeaningExperimentService $experimentService,
        private readonly Step20LContactSheetRenderer $contactSheetRenderer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('render-only')) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20L_CONTACT_SHEET: '.$sheets['step20l']);
            $this->line('STEP20I_K_L_COMPARISON_SHEET: '.$sheets['comparison']);
            $this->info('GOOGLE_PUBLICATIONS: 0');

            return self::SUCCESS;
        }

        $ids = array_values(array_filter(array_map(
            fn (string $id): ?int => ctype_digit($id) ? (int) $id : null,
            explode(',', (string) $this->option('post-ids')),
        )));
        if ($ids === []) {
            $this->error('No valid post ids provided.');

            return self::FAILURE;
        }

        $tenantId = ctype_digit((string) $this->option('tenant-id')) ? (int) $this->option('tenant-id') : null;
        $summary = $this->experimentService->runForPostIds($ids, (bool) $this->option('dry-run'), $tenantId);
        $this->line('STEP: '.$summary['step']);
        $this->line('PROMPT_VERSION: '.$summary['prompt_version']);
        $this->line('DRY_RUN: '.($summary['dry_run'] ? 'YES' : 'NO'));
        $this->line('RUN_KEY: '.$summary['run_key']);
        foreach ($summary['counts'] as $key => $count) {
            $this->line(strtoupper($key).': '.$count);
        }
        foreach ($summary['results'] as $row) {
            $record = is_array($row['record'] ?? null) ? $row['record'] : [];
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | meaning='.($record['sanitized_visual_meaning'] ?? 'n/a').' | '.(string) ($row['reason'] ?? ''));
        }
        if (! $summary['dry_run'] && ($summary['counts']['generated'] ?? 0) > 0) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20L_CONTACT_SHEET: '.$sheets['step20l']);
            $this->line('STEP20I_K_L_COMPARISON_SHEET: '.$sheets['comparison']);
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    /**
     * @return array{step20l: string, comparison: string}
     */
    private function renderContactSheets(): array
    {
        $step20lRecords = $this->manifestRecords('greplio/review/step20l/current/manifest.json');
        $step20iRecords = $this->manifestRecords('greplio/review/step20i/current/manifest.json');
        $step20kRecords = $this->manifestRecords('greplio/review/step20k/current/manifest.json');
        $reviewDir = storage_path('app/greplio/review');
        $postIds = array_keys($step20lRecords);

        $lRows = [];
        $comparisonRows = [];
        foreach ($postIds as $postId) {
            $record = $step20lRecords[$postId];
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            $locationName = $post !== null
                ? (string) (Location::query()->find($post->location_id)?->name ?? '')
                : (string) ($record['location_name'] ?? '');
            $lRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'image_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
            $iRecord = $step20iRecords[$postId] ?? [];
            $kRecord = $step20kRecords[$postId] ?? [];
            $comparisonRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'step20i_path' => filled($iRecord['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $iRecord['current_image_path'])
                    : null,
                'step20k_path' => filled($kRecord['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $kRecord['current_image_path'])
                    : null,
                'step20l_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
        }

        $step20l = $this->contactSheetRenderer->renderStep20lOnly($lRows, $reviewDir.'/step20l-only-contact-sheet.png');
        $comparison = $this->contactSheetRenderer->renderIklComparison($comparisonRows, $reviewDir.'/step20i-k-l-comparison-contact-sheet.png');

        return ['step20l' => $step20l, 'comparison' => $comparison];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function manifestRecords(string $path): array
    {
        $fullPath = storage_path('app/'.$path);
        if (! is_file($fullPath)) {
            return [];
        }
        $payload = json_decode((string) file_get_contents($fullPath), true);
        $records = [];
        foreach ((array) ($payload['records'] ?? []) as $record) {
            if (is_array($record)) {
                $records[(int) ($record['post_id'] ?? 0)] = $record;
            }
        }

        return $records;
    }
}
