<?php

namespace App\Console\Commands\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioPostCategoryContextService;
use App\Services\Greplio\VisualSynthesis\GreplioPrimaryPostThemeGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20M2PrimaryThemeExperimentService;
use App\Services\Greplio\VisualSynthesis\Step20M2ContactSheetRenderer;
use Illuminate\Console\Command;

/**
 * Step 20M.2 — primary post theme final refinement.
 *
 * Same Step 20M.1 architecture (POST -> CATEGORY_CONTEXT + POST_THEME +
 * consumer-side principle -> gpt-image-2), with the theme task narrowed to
 * ONE PRIMARY_POST_THEME. --themes-only reports the five new themes without
 * any image calls. The full run generates exactly ONE raw gpt-image-2 review
 * candidate per existing post (4372-4376). No posts are created, no copy
 * changes, no attachments, no scheduling changes and no publication.
 */
class Step20M2PrimaryThemeExperimentCommand extends Command
{
    protected $signature = 'greplio:step20m2-primary-theme-experiment
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Google post ids}
                            {--tenant-id=2 : Tenant scope for the experiment}
                            {--themes-only : Extract and report PRIMARY_POST_THEME per post without image calls}
                            {--render-only : Rebuild contact sheets from the latest manifests without AI calls}
                            {--dry-run : Skip all AI calls and writes}';

    protected $description = 'Step 20M.2 primary post theme refinement V1 (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20M2PrimaryThemeExperimentService $experimentService,
        private readonly GreplioPostCategoryContextService $categoryContextService,
        private readonly GreplioPrimaryPostThemeGenerator $themeGenerator,
        private readonly Step20M2ContactSheetRenderer $contactSheetRenderer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('themes-only')) {
            return $this->themesOnly();
        }

        if ($this->option('render-only')) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M2_CONTACT_SHEET: '.$sheets['step20m2']);
            $this->line('STEP20M1_VS_STEP20M2_COMPARISON_SHEET: '.$sheets['comparison']);
            $this->info('GOOGLE_PUBLICATIONS: 0');

            return self::SUCCESS;
        }

        $ids = $this->postIds();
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
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | category='.($record['category_context'] ?? 'n/a').' | primary_theme='.($record['primary_post_theme'] ?? 'n/a').' | '.(string) ($row['reason'] ?? ''));
        }
        if (! $summary['dry_run'] && ($summary['counts']['generated'] ?? 0) > 0) {
            $sheets = $this->renderContactSheets();
            $this->line('STEP20M2_CONTACT_SHEET: '.$sheets['step20m2']);
            $this->line('STEP20M1_VS_STEP20M2_COMPARISON_SHEET: '.$sheets['comparison']);
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    private function themesOnly(): int
    {
        $ids = $this->postIds();
        if ($ids === []) {
            $this->error('No valid post ids provided.');

            return self::FAILURE;
        }
        $tenantId = ctype_digit((string) $this->option('tenant-id')) ? (int) $this->option('tenant-id') : null;
        $oldThemes = $this->manifestThemes('greplio/review/step20m1/current/manifest.json');
        $this->line('PRIMARY_POST_THEME_EXTRACTION (no image calls)');
        $okCount = 0;
        $callCount = 0;
        foreach ($ids as $postId) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            if ($post === null) {
                $this->line('  post '.$postId.' | skipped | post_not_found');

                continue;
            }
            if ($tenantId !== null && (int) $post->tenant_id !== $tenantId) {
                $this->line('  post '.$postId.' | skipped | cross_tenant_skipped');

                continue;
            }
            /** @var Location|null $location */
            $location = $post->location;
            $category = '';
            $categoryContext = '';
            if ($location !== null) {
                $snapshot = BusinessProfileSnapshot::query()
                    ->where('location_id', $location->id)
                    ->latest('id')
                    ->first();
                $category = trim((string) ($snapshot?->primary_category ?? ''));
                if ($category !== '') {
                    $categoryContext = $this->categoryContextService->normalize($category);
                }
            }
            $theme = $this->themeGenerator->generate(
                trim((string) $post->suggested_post_text),
                $this->protectedTokens($location),
                $categoryContext !== '' ? $this->categoryTokens($categoryContext) : [],
            );
            $callCount += (int) ($theme['calls'] ?? 0);
            if (($theme['ok'] ?? false) === true && is_string($theme['theme'] ?? null)) {
                $okCount++;
                $this->line('  post '.$postId.' | '.($location?->name ?? '').' | old='.($oldThemes[$postId] ?? 'n/a').' | primary='.$theme['theme'].' | calls='.$theme['calls'].' | correction='.($theme['correction_used'] ? 'YES' : 'NO'));
            } else {
                $this->line('  post '.$postId.' | '.($location?->name ?? '').' | FAILED | '.(string) ($theme['reason'] ?? 'theme_failed'));
            }
        }
        $this->line('THEMES_OK: '.$okCount.'/'.count($ids));
        $this->line('REAL_THEME_TEXT_CALLS: '.$callCount);
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return $okCount === count($ids) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{step20m2: string, comparison: string}
     */
    private function renderContactSheets(): array
    {
        $step20m2Records = $this->manifestRecords('greplio/review/step20m2/current/manifest.json');
        $step20m1Records = $this->manifestRecords('greplio/review/step20m1/current/manifest.json');
        $reviewDir = storage_path('app/greplio/review');
        $postIds = array_keys($step20m2Records);

        $m2Rows = [];
        $comparisonRows = [];
        foreach ($postIds as $postId) {
            $record = $step20m2Records[$postId];
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            $locationName = $post !== null
                ? (string) (Location::query()->find($post->location_id)?->name ?? '')
                : (string) ($record['location_name'] ?? '');
            $m2Rows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'image_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
            $m1Record = $step20m1Records[$postId] ?? [];
            $comparisonRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'step20m1_path' => filled($m1Record['current_image_path'] ?? null)
                    ? storage_path('app/'.(string) $m1Record['current_image_path'])
                    : null,
                'step20m2_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
        }

        $step20m2 = $this->contactSheetRenderer->renderStep20m2Only($m2Rows, $reviewDir.'/step20m2-only-contact-sheet.png');
        $comparison = $this->contactSheetRenderer->renderM1vsM2Comparison($comparisonRows, $reviewDir.'/step20m1-vs-step20m2-comparison-contact-sheet.png');

        return ['step20m2' => $step20m2, 'comparison' => $comparison];
    }

    /**
     * @return array<int, string>
     */
    private function manifestThemes(string $path): array
    {
        $records = $this->manifestRecords($path);
        $themes = [];
        foreach ($records as $postId => $record) {
            $themes[$postId] = (string) ($record['post_theme'] ?? '');
        }

        return $themes;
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

    /**
     * @return array<int, string>
     */
    private function protectedTokens(?Location $location): array
    {
        if ($location === null) {
            return [];
        }

        return array_values(array_filter([
            (string) ($location->name ?? ''),
            (string) ($location->city ?? ''),
            (string) ($location->region ?? ''),
            (string) ($location->state ?? ''),
            (string) ($location->formatted_address ?? ''),
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function categoryTokens(string $categoryContext): array
    {
        $lower = mb_strtolower($categoryContext);
        $tokens = array_values(array_filter([$categoryContext, $lower]));
        foreach (['hospitality / nightlife', 'nightlife', 'hospitality', 'restaurant', 'lounge', 'dental wellness', 'oral care'] as $word) {
            if (str_contains($lower, $word)) {
                $tokens[] = $word;
            }
        }

        return array_values(array_unique(array_filter($tokens)));
    }
}
