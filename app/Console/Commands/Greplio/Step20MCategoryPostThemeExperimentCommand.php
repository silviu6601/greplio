<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20MCategoryPostThemeExperimentService;
use App\Services\Greplio\VisualSynthesis\Step20MContactSheetRenderer;
use Illuminate\Console\Command;

/**
 * Step 20M — category + post theme photo experiment V1.
 *
 * Generates exactly ONE raw gpt-image-2 review candidate per existing post
 * (4372-4376) through POST -> CATEGORY_CONTEXT + POST_THEME -> gpt-image-2.
 * No posts are created, no copy changes, no attachments, no scheduling
 * changes and no publication.
 */
class Step20MCategoryPostThemeExperimentCommand extends Command
{
    protected $signature = 'greplio:step20m-category-post-theme-experiment
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Google post ids}
                            {--tenant-id=2 : Tenant scope for the experiment}
                            {--render-only : Rebuild contact sheets from the latest manifests without AI calls}
                            {--dry-run : Skip all AI calls and writes}';

    protected $description = 'Step 20M category + post theme photo experiment V1 (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20MCategoryPostThemeExperimentService $experimentService,
        private readonly Step20MContactSheetRenderer $contactSheetRenderer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('render-only')) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M_CONTACT_SHEET: '.$sheets['step20m']);
            $this->line('STEP20I_K_L_M_COMPARISON_SHEET: '.$sheets['comparison']);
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
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | category='.($record['category_context'] ?? 'n/a').' | theme='.($record['post_theme'] ?? 'n/a').' | '.(string) ($row['reason'] ?? ''));
        }
        if (! $summary['dry_run'] && ($summary['counts']['generated'] ?? 0) > 0) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M_CONTACT_SHEET: '.$sheets['step20m']);
            $this->line('STEP20I_K_L_M_COMPARISON_SHEET: '.$sheets['comparison']);
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    /**
     * @return array{step20m: string, comparison: string}
     */
    private function renderContactSheets(): array
    {
        $step20mRecords = $this->manifestRecords('greplio/review/step20m/current/manifest.json');
        $step20iRecords = $this->manifestRecords('greplio/review/step20i/current/manifest.json');
        $step20kRecords = $this->manifestRecords('greplio/review/step20k/current/manifest.json');
        $step20lRecords = $this->manifestRecords('greplio/review/step20l/current/manifest.json');
        $reviewDir = storage_path('app/greplio/review');
        $postIds = array_keys($step20mRecords);

        $mRows = [];
        $comparisonRows = [];
        foreach ($postIds as $postId) {
            $record = $step20mRecords[$postId];
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            $locationName = $post !== null
                ? (string) (Location::query()->find($post->location_id)?->name ?? '')
                : (string) ($record['location_name'] ?? '');
            $mRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'image_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
            $iRecord = $step20iRecords[$postId] ?? [];
            $kRecord = $step20kRecords[$postId] ?? [];
            $lRecord = $step20lRecords[$postId] ?? [];
            $comparisonRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'step20i_path' => filled($iRecord['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $iRecord['current_image_path'])
                    : null,
                'step20k_path' => filled($kRecord['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $kRecord['current_image_path'])
                    : null,
                'step20l_path' => filled($lRecord['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $lRecord['current_image_path'])
                    : null,
                'step20m_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
        }

        $step20m = $this->contactSheetRenderer->renderStep20mOnly($mRows, $reviewDir.'/step20m-only-contact-sheet.png');
        $comparison = $this->contactSheetRenderer->renderIklmComparison($comparisonRows, $reviewDir.'/step20i-k-l-m-comparison-contact-sheet.png');

        return ['step20m' => $step20m, 'comparison' => $comparison];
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
