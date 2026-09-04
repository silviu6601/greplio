<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20I — simple prompt image experiment V1.
 *
 * Small bounded experiment path: exact Google Post text -> simple wrapper
 * prompt -> ONE gpt-image-2 call per post -> review candidate stored with
 * provenance. Nothing is attached to the post, no retry/judge/planner runs,
 * and no post row or publication state is touched.
 */
final class GreplioStep20ISimplePromptExperimentService
{
    public const STEP = 'step20i_simple_prompt_experiment_v1';

    public const MARKER = 'STEP20I_SIMPLE_PROMPT_EXPERIMENT';

    public const PROMPT_VERSION = 'STEP20I_SIMPLE_V1';

    private const REVIEW_DIR = 'greplio/review/step20i';

    public function __construct(
        private readonly GreplioSimpleGooglePostImagePromptCompiler $compiler,
        private readonly GooglePostImageGenerator $generator,
    ) {}

    /**
     * @param  array<int, int>  $postIds
     * @return array<string, mixed>
     */
    public function runForPostIds(array $postIds, bool $dryRun = false, ?int $tenantId = null): array
    {
        $runKey = 'run-'.now()->format('Ymd-His');
        $results = [];
        $records = [];
        $counts = ['generated' => 0, 'planned' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => 0];

        foreach ($postIds as $postId) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            if ($post === null) {
                $counts['skipped']++;
                $results[] = $this->postResult($postId, 'skipped', null, 'post_not_found');

                continue;
            }
            if ($tenantId !== null && (int) $post->tenant_id !== $tenantId) {
                $counts['skipped']++;
                $results[] = $this->postResult($post, 'skipped', null, 'cross_tenant_skipped');

                continue;
            }

            /** @var Location|null $location */
            $location = $post->location;
            if ($location === null || (int) $location->tenant_id !== (int) $post->tenant_id) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', null, 'location_tenant_mismatch');

                continue;
            }

            $postText = trim((string) $post->suggested_post_text);
            if ($postText === '') {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', null, 'empty_post_text');

                continue;
            }

            $prompt = $this->compiler->compile($postText);
            $wordCounts = [
                'base_instruction_words' => $this->compiler->baseInstructionWords(),
                'post_words' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($postText),
                'total_prompt_words' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($prompt),
            ];

            if ($dryRun) {
                $counts['dry_run']++;
                $counts['planned']++;
                $results[] = $this->postResult($post, 'planned', $postText, null, [
                    'prompt' => $prompt,
                    'word_counts' => $wordCounts,
                ]);

                continue;
            }

            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'image_provider:'.$exception->getMessage(), [
                    'prompt' => $prompt,
                    'word_counts' => $wordCounts,
                ]);

                continue;
            }

            $record = $this->persist($post, $prompt, $image, $wordCounts, $runKey);
            $records[] = $record;
            $counts['generated']++;
            $results[] = $this->postResult($post, 'generated', $postText, null, [
                'prompt' => $prompt,
                'word_counts' => $wordCounts,
                'record' => $record,
            ]);
        }

        $manifestPath = null;
        if ($records !== []) {
            $manifestPath = $this->writeManifest($records, $runKey);
        }

        return [
            'step' => self::STEP,
            'marker' => self::MARKER,
            'prompt_version' => self::PROMPT_VERSION,
            'run_key' => $runKey,
            'dry_run' => $dryRun,
            'tenant_id' => $tenantId,
            'counts' => $counts,
            'manifest_path' => $manifestPath,
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $wordCounts
     * @return array<string, mixed>
     */
    private function persist(
        LocationSeoSuggestion $post,
        string $prompt,
        array $image,
        array $wordCounts,
        string $runKey,
    ): array {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $publicPath = (string) $image['path'];
        $fileName = 'post-'.$post->id.'-step20i-simple-'.Str::uuid().'.png';
        $runImagePath = self::REVIEW_DIR.'/'.$runKey.'/'.$fileName;
        $currentImagePath = self::REVIEW_DIR.'/current/post-'.$post->id.'-step20i-simple.png';
        $local->put($runImagePath, (string) $public->get($publicPath));
        $local->put($currentImagePath, (string) $public->get($publicPath));

        $sha256 = hash_file('sha256', (string) $public->path($publicPath));
        /** @var Location|null $location */
        $location = $post->location;

        return [
            'post_id' => (int) $post->id,
            'tenant_id' => (int) $post->tenant_id,
            'location_id' => (int) $post->location_id,
            'location_name' => (string) ($location?->name ?? ''),
            'post_text' => trim((string) $post->suggested_post_text),
            'post_text_hash' => hash('sha256', trim((string) $post->suggested_post_text)),
            'prompt_version' => self::PROMPT_VERSION,
            'exact_final_prompt' => $prompt,
            'base_instruction_words' => $wordCounts['base_instruction_words'],
            'post_words' => $wordCounts['post_words'],
            'total_prompt_words' => $wordCounts['total_prompt_words'],
            'model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'generated_at' => now()->toISOString(),
            'image_sha256' => $sha256,
            'image_path' => $publicPath,
            'run_image_path' => $runImagePath,
            'current_image_path' => $currentImagePath,
            'attempts' => 1,
            'run_key' => $runKey,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    private function writeManifest(array $records, string $runKey): string
    {
        $manifest = [
            'step' => self::STEP,
            'marker' => self::MARKER,
            'prompt_version' => self::PROMPT_VERSION,
            'run_key' => $runKey,
            'generated_at' => now()->toISOString(),
            'model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'records' => $records,
        ];
        $local = Storage::disk('local');
        $runManifestPath = self::REVIEW_DIR.'/'.$runKey.'/manifest.json';
        $currentManifestPath = self::REVIEW_DIR.'/current/manifest.json';
        $payload = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $local->put($runManifestPath, $payload === false ? '{}' : $payload);
        $local->put($currentManifestPath, $payload === false ? '{}' : $payload);

        return $currentManifestPath;
    }

    /**
     * @param  array<string, mixed>|null  $extra
     * @return array<string, mixed>
     */
    private function postResult(
        LocationSeoSuggestion|int $post,
        string $status,
        ?string $postText,
        ?string $reason,
        ?array $extra = null,
    ): array {
        $postId = $post instanceof LocationSeoSuggestion ? (int) $post->id : (int) $post;
        /** @var Location|null $location */
        $location = $post instanceof LocationSeoSuggestion ? $post->location : null;

        return array_merge([
            'post_id' => $postId,
            'location_id' => $post instanceof LocationSeoSuggestion ? (int) $post->location_id : null,
            'location_name' => (string) ($location?->name ?? ''),
            'status' => $status,
            'reason' => $reason,
            'post_text' => $postText,
        ], is_array($extra) ? $extra : []);
    }
}
