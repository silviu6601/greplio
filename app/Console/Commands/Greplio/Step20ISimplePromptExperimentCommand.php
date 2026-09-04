<?php

namespace App\Console\Commands\Greplio;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20GVisualPilotService;
use App\Services\Greplio\VisualSynthesis\GreplioStep20ISimplePromptExperimentService;
use App\Services\Greplio\VisualSynthesis\Step20IContactSheetRenderer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20I — simple prompt image experiment V1.
 *
 * Generates exactly ONE raw gpt-image-2 review candidate per existing post
 * (4372-4376). No posts are created, no copy changes, no attachments, no
 * scheduling changes and no publication.
 */
class Step20ISimplePromptExperimentCommand extends Command
{
    protected $signature = 'greplio:step20i-simple-prompt-experiment
                            {--post-ids=4372,4373,4374,4375,4376 : Existing Google post ids}
                            {--tenant-id=2 : Tenant scope for the experiment}
                            {--render-only : Rebuild contact sheets from the latest Step 20I manifest without AI calls}
                            {--dry-run : Plan prompts without AI calls or writes}';

    protected $description = 'Step 20I simple prompt image experiment V1 (internal, never publishes)';

    public function __construct(
        private readonly GreplioStep20ISimplePromptExperimentService $experimentService,
        private readonly Step20IContactSheetRenderer $contactSheetRenderer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('render-only')) {
            $sheets = $this->renderContactSheets();
            $this->line('SIMPLE_CONTACT_SHEET: '.$sheets['simple']);
            $this->line('FGI_COMPARISON_SHEET: '.$sheets['fgi']);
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
            $this->line('  post '.$row['post_id'].' | '.$row['location_name'].' | '.$row['status'].' | prompt_words='.data_get($row, 'word_counts.total_prompt_words', 'n/a').' | '.($row['reason'] ?? ''));
        }
        if (! $summary['dry_run'] && ($summary['counts']['generated'] ?? 0) > 0) {
            $sheets = $this->renderContactSheets();
            $this->line('SIMPLE_CONTACT_SHEET: '.$sheets['simple']);
            $this->line('FGI_COMPARISON_SHEET: '.$sheets['fgi']);
        }
        $this->info('GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    /**
     * @return array{simple: string, fgi: string}
     */
    private function renderContactSheets(): array
    {
        $manifestPath = storage_path('app/greplio/review/step20i/current/manifest.json');
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : [];
        $records = [];
        foreach ((array) ($manifest['records'] ?? []) as $record) {
            if (is_array($record)) {
                $records[(int) ($record['post_id'] ?? 0)] = $record;
            }
        }

        $simpleRows = [];
        $fgiRows = [];
        foreach ($records as $postId => $record) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            $locationName = (string) ($post?->location?->name ?? (string) ($record['location_name'] ?? ''));
            $simpleRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'image_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
            $metadata = is_array($post?->metadata) ? $post->metadata : [];
            $step20g = is_array($metadata[GreplioStep20GVisualPilotService::STEP] ?? null) ? $metadata[GreplioStep20GVisualPilotService::STEP] : [];
            $step20fEvidence = (string) ($step20g['previous_image_evidence_path'] ?? '');
            $fgiRows[] = [
                'post_id' => (int) $postId,
                'location' => $locationName,
                'step20f_path' => $step20fEvidence !== '' && ! str_starts_with($step20fEvidence, 'missing:')
                    ? storage_path('app/'.$step20fEvidence)
                    : null,
                'step20g_path' => filled($post?->generated_image_path) ? Storage::disk('public')->path((string) $post->generated_image_path) : null,
                'step20i_path' => storage_path('app/'.(string) ($record['current_image_path'] ?? '')),
            ];
        }

        $reviewDir = storage_path('app/greplio/review');
        $simple = $this->contactSheetRenderer->renderSimpleOnly($simpleRows, $reviewDir.'/step20i-simple-only-contact-sheet.png');
        $fgi = $this->contactSheetRenderer->renderFgiComparison($fgiRows, $reviewDir.'/step20i-fgi-comparison-contact-sheet.png');

        return ['simple' => $simple, 'fgi' => $fgi];
    }
}
