<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20M3ThemeFirstExperimentService;
use App\Services\Greplio\VisualSynthesis\Step20M3ContactSheetRenderer;
use Illuminate\Console\Command;

/**
 * Step 20M.3 — theme-first photographic hierarchy final refinement.
 *
 * Same Step 20M.2 architecture (POST -> CATEGORY_CONTEXT + PRIMARY_POST_THEME
 * + consumer-side principle -> gpt-image-2), with the image prompt changed
 * so the theme drives the MAIN SUBJECT/ACTION and the category is only
 * subtle secondary context. By default the approved Step 20M.2 themes are
 * reused from the current Step 20M.2 manifest (no new text extraction);
 * --theme-source=extract exercises the normal theme service path.
 */
class Step20M3ThemeFirstExperimentCommand extends Command
{
    protected $signature = 'greplio:step20m3-theme-first-experiment
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Google post ids}
                            {--tenant-id=2 : Tenant scope for the experiment}
                            {--theme-source=m2 : Theme source (m2 = reuse approved Step 20M.2 themes, extract = run primary_post_theme)}
                            {--render-only : Rebuild contact sheets from the latest manifests without AI calls}
                            {--dry-run : Skip all AI calls and writes}';

    protected $description = 'Step 20M.3 theme-first photographic hierarchy V1 (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20M3ThemeFirstExperimentService $experimentService,
        private readonly Step20M3ContactSheetRenderer $contactSheetRenderer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('render-only')) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M3_CONTACT_SHEET: '.$sheets['step20m3']);
            $this->line('STEP20M2_VS_STEP20M3_COMPARISON_SHEET: '.$sheets['comparison']);
            $this->info('GOOGLE_PUBLICATIONS: 0');

            return self::SUCCESS;
        }

        $ids = $this->postIds();
        if ($ids === []) {
            $this->error('No valid post ids provided.');

            return self::FAILURE;
        }
        $tenantId = ctype_digit((string) $this->option('tenant-id')) ? (int) $this->option('tenant-id') : null;
        $themes = $this->option('theme-source') === 'm2' ? $this->m2Themes() : [];
        if ($this->option('theme-source') === 'm2' && $themes === []) {
            $this->warn('No Step 20M.2 manifest themes found; falling back to theme extraction.');
        }

        $summary = $this->experimentService->runForPostIds($ids, (bool) $this->option('dry-run'), $tenantId, $themes);
        $this->line('STEP: '.$summary['step']);
        $this->line('PROMPT_VERSION: '.$summary['prompt_version']);
        $this->line('THEME_SOURCE: '.$this->option('theme-source'));
        $this->line('DRY_RUN: '.($summary['dry_run'] ? 'YES' : 'NO'));
        $this->line('RUN_KEY: '.$summary['run_key']);
        foreach ($summary['counts'] as $key => $count) {
            $this->line(strtoupper($key).': '.$count);
        }
        foreach ($summary['results'] as $row) {
            $record = is_array($row['record'] ?? null) ? $row['record'] : [];
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | category='.($record['category_context'] ?? 'n/a').' | primary_theme='.($record['primary_post_theme'] ?? 'n/a').' | '.(string) ($row['reason'] ?? ''));
        }
        if (! $summary['dry_run'] && ($summary['counts']['generated'] ?? 0) > 0) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M3_CONTACT_SHEET: '.$sheets['step20m3']);
            $this->line('STEP20M2_VS_STEP20M3_COMPARISON_SHEET: '.$sheets['comparison']);
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function m2Themes(): array
    {
        $records = $this->manifestRecords('greplio/review/step20m2/current/manifest.json');
        $themes = [];
        foreach ($records as $postId => $record) {
            $themes[$postId] = [
                'task' => (string) ($record['theme_task'] ?? 'primary_post_theme'),
                'provider' => (string) ($record['theme_provider'] ?? 'deepseek'),
                'model' => (string) ($record['theme_model'] ?? 'deepseek-v4-flash'),
                'theme' => (string) ($record['primary_post_theme'] ?? ''),
                'calls' => (int) ($record['theme_calls'] ?? 0),
            ];
        }

        return $themes;
    }

    /**
     * @return array{step20m3: string, comparison: string}
     */
    private function renderContactSheets(): array
    {
        $step20m3Records = $this->manifestRecords('greplio/review/step20m3/current/manifest.json');
        $step20m2Records = $this->manifestRecords('greplio/review/step20m2/current/manifest.json');
        $reviewDir = storage_path('app/greplio/review');
        $postIds = array_keys($step20m3Records);

        $m3Rows = [];
        $comparisonRows = [];
        foreach ($postIds as $postId) {
            $record = $step20m3Records[$postId];
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            $locationName = $post !== null
                ? (string) (Location::query()->find($post->location_id)?->name ?? '')
                : (string) ($record['location_name'] ?? '');
            $m3Rows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'image_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
            $m2Record = $step20m2Records[$postId] ?? [];
            $comparisonRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'step20m2_path' => filled($m2Record['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $m2Record['current_image_path'])
                    : null,
                'step20m3_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
        }

        $step20m3 = $this->contactSheetRenderer->renderStep20m3Only($m3Rows, $reviewDir.'/step20m3-only-contact-sheet.png');
        $comparison = $this->contactSheetRenderer->renderM2vsM3Comparison($comparisonRows, $reviewDir.'/step20m2-vs-step20m3-comparison-contact-sheet.png');

        return ['step20m3' => $step20m3, 'comparison' => $comparison];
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

    /**
     * @return array<int, int>
     */
    private function postIds(): array
    {
        return array_values(array_filter(array_map(
            fn (string $id): ?int => ctype_digit($id) ? (int) $id : null,
            explode(',', (string) $this->option('post-ids')),
        )));
    }
}
