<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20K — safe visual focus image experiment V1.
 *
 * Small bounded experimental path:
 * POST -> ONE SAFE VISUAL FOCUS -> ONE NEUTRAL PHOTO BRIEF -> gpt-image-2
 * -> RAW REVIEW CANDIDATE stored with provenance. Nothing is attached to the
 * post, no automatic judge/retry runs, and no post row or publication state
 * is touched. The photo brief receives ONLY the focus; the image prompt
 * receives ONLY the brief.
 */
final class GreplioStep20KSafeVisualFocusExperimentService
{
    public const STEP = 'step20k_safe_visual_focus_experiment_v1';

    public const MARKER = 'STEP20K_SAFE_VISUAL_FOCUS_EXPERIMENT';

    public const PROMPT_VERSION = 'STEP20K_SAFE_VISUAL_FOCUS_V1';

    public const BRIEF_PLACEHOLDER = '{{PHOTO_BRIEF}}';

    public const IMAGE_PROMPT_TEMPLATE = <<<'PROMPT'
Create a professional, high-quality realistic editorial photograph based on
this scene:

{{PHOTO_BRIEF}}

Make it natural, believable and visually appealing.

The scene must remain generic and non-identifiable and must not look like the
actual business. No business signage, logos, readable text, recognizable
landmarks, identifiable staff or branded products.

Do not create abstract art, illustration or graphic design.
PROMPT;

    private const REVIEW_DIR = 'greplio/review/step20k';

    public function __construct(
        private readonly GreplioSafeVisualFocusGenerator $focusGenerator,
        private readonly GreplioSafeVisualPhotoBriefGenerator $briefGenerator,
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
        $counts = [
            'focus_calls' => 0,
            'brief_calls' => 0,
            'generated' => 0,
            'failed' => 0,
            'skipped' => 0,
            'dry_run' => 0,
        ];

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
                $results[] = $this->postResult($post, 'failed', $postText, 'empty_post_text');

                continue;
            }

            if ($dryRun) {
                $counts['dry_run']++;
                $results[] = $this->postResult($post, 'planned', $postText, null);

                continue;
            }

            $counts['focus_calls']++;
            $focus = $this->focusGenerator->generate($postText, (string) $location->name, (string) ($location->city ?? ''));
            if (($focus['ok'] ?? false) !== true || ! is_string($focus['focus'] ?? null)) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, (string) ($focus['reason'] ?? 'focus_failed'));

                continue;
            }

            $counts['brief_calls']++;
            $brief = $this->briefGenerator->generate((string) $focus['focus'], (string) $location->name, (string) ($location->city ?? ''));
            if (($brief['ok'] ?? false) !== true || ! is_string($brief['brief'] ?? null)) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, (string) ($brief['reason'] ?? 'brief_failed'));

                continue;
            }

            $prompt = $this->compileImagePrompt((string) $brief['brief']);

            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'image_provider:'.$exception->getMessage());

                continue;
            }

            $record = $this->persist($post, $focus, $brief, $prompt, $image, $runKey);
            $records[] = $record;
            $counts['generated']++;
            $results[] = $this->postResult($post, 'generated', $postText, null, [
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

    public function compileImagePrompt(string $brief): string
    {
        return trim(str_replace(self::BRIEF_PLACEHOLDER, trim($brief), self::IMAGE_PROMPT_TEMPLATE));
    }

    /**
     * @param  array<string, mixed>  $focus
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    private function persist(
        LocationSeoSuggestion $post,
        array $focus,
        array $brief,
        string $prompt,
        array $image,
        string $runKey,
    ): array {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $publicPath = (string) $image['path'];
        $fileName = 'post-'.$post->id.'-step20k-'.Str::uuid().'.png';
        $runImagePath = self::REVIEW_DIR.'/'.$runKey.'/'.$fileName;
        $currentImagePath = self::REVIEW_DIR.'/current/post-'.$post->id.'-step20k.png';
        $local->put($runImagePath, (string) $public->get($publicPath));
        $local->put($currentImagePath, (string) $public->get($publicPath));

        $sha256 = hash_file('sha256', (string) $public->path($publicPath));
        /** @var Location|null $location */
        $location = $post->location;
        $postText = trim((string) $post->suggested_post_text);

        return [
            'post_id' => (int) $post->id,
            'tenant_id' => (int) $post->tenant_id,
            'location_id' => (int) $post->location_id,
            'location_name' => (string) ($location?->name ?? ''),
            'post_text' => $postText,
            'post_text_hash' => hash('sha256', $postText),
            'safe_visual_focus' => (string) $focus['focus'],
            'focus_source_text' => $postText,
            'focus_task' => (string) ($focus['task'] ?? ''),
            'focus_provider' => (string) ($focus['provider'] ?? ''),
            'focus_model' => (string) ($focus['model'] ?? ''),
            'photo_brief' => (string) $brief['brief'],
            'brief_task' => (string) ($brief['task'] ?? ''),
            'brief_provider' => (string) ($brief['provider'] ?? ''),
            'brief_model' => (string) ($brief['model'] ?? ''),
            'prompt_version' => self::PROMPT_VERSION,
            'exact_final_prompt' => $prompt,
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
