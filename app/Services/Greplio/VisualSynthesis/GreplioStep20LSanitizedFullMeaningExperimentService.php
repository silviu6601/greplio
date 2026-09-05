<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20L — sanitized full-meaning image experiment V1.
 *
 * Small bounded experimental path:
 * FULL GOOGLE POST -> SANITIZED VISUAL MEANING (category + whole message,
 * identity removed) -> gpt-image-2 -> RAW REVIEW CANDIDATE stored with
 * provenance. Nothing is attached to the post, no automated judge/retry
 * runs, and no post row or publication state is touched. The image prompt
 * receives ONLY the sanitized meaning plus the fixed photography
 * instruction — never the raw post.
 */
final class GreplioStep20LSanitizedFullMeaningExperimentService
{
    public const STEP = 'step20l_sanitized_full_meaning_experiment_v1';

    public const MARKER = 'STEP20L_SANITIZED_FULL_MEANING_EXPERIMENT';

    public const PROMPT_VERSION = 'STEP20L_SANITIZED_VISUAL_MEANING_V1';

    public const MEANING_PLACEHOLDER = '{{SANITIZED_VISUAL_MEANING}}';

    public const IMAGE_PROMPT_TEMPLATE = <<<'PROMPT'
Create a professional, high-quality realistic editorial photograph for this
message:

{{SANITIZED_VISUAL_MEANING}}

The photograph should clearly communicate BOTH the business category and the
main message.

Use generic, non-identifiable details appropriate to the category. Prefer
natural close or partial scenes, actions, objects or lifestyle moments rather
than a complete business interior or exterior.

Do not depict identifiable staff or customers, business signage, logos,
readable text, exact menu items or products, recognizable landmarks, unique
views, or details that could make the image look like a photograph of a
specific real business.

The image should feel natural, premium and believable—not abstract art,
illustration, graphic design, or a posed generic stock photo.
PROMPT;

    private const REVIEW_DIR = 'greplio/review/step20l';

    public function __construct(
        private readonly GreplioSanitizedVisualMeaningGenerator $meaningGenerator,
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
            'meaning_calls' => 0,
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

            $category = $this->categoryFor($location);
            if ($category === '') {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'missing_business_category');

                continue;
            }

            if ($dryRun) {
                $counts['dry_run']++;
                $results[] = $this->postResult($post, 'planned', $postText, null);

                continue;
            }

            $meaning = $this->meaningGenerator->generate(
                $postText,
                $category,
                (string) ($post->language_code ?? ''),
                $this->protectedTokens($location),
            );
            $counts['meaning_calls'] += (int) ($meaning['calls'] ?? 1);
            if (($meaning['ok'] ?? false) !== true || ! is_string($meaning['meaning'] ?? null)) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, (string) ($meaning['reason'] ?? 'meaning_failed'));

                continue;
            }

            $prompt = $this->compileImagePrompt((string) $meaning['meaning']);

            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'image_provider:'.$exception->getMessage());

                continue;
            }

            $record = $this->persist($post, $location, $category, $meaning, $prompt, $image, $runKey);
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

    public function compileImagePrompt(string $meaning): string
    {
        return trim(str_replace(self::MEANING_PLACEHOLDER, trim($meaning), self::IMAGE_PROMPT_TEMPLATE));
    }

    private function categoryFor(Location $location): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->latest('id')
            ->first();

        return trim((string) ($snapshot?->primary_category ?? ''));
    }

    /**
     * @return array<int, string>
     */
    private function protectedTokens(Location $location): array
    {
        return array_values(array_filter([
            (string) ($location->name ?? ''),
            (string) ($location->city ?? ''),
            (string) ($location->region ?? ''),
            (string) ($location->state ?? ''),
            (string) ($location->formatted_address ?? ''),
        ]));
    }

    /**
     * @param  array<string, mixed>  $meaning
     * @return array<string, mixed>
     */
    private function persist(
        LocationSeoSuggestion $post,
        Location $location,
        string $category,
        array $meaning,
        string $prompt,
        array $image,
        string $runKey,
    ): array {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $publicPath = (string) $image['path'];
        $fileName = 'post-'.$post->id.'-step20l-'.Str::uuid().'.png';
        $runImagePath = self::REVIEW_DIR.'/'.$runKey.'/'.$fileName;
        $currentImagePath = self::REVIEW_DIR.'/current/post-'.$post->id.'-step20l.png';
        $local->put($runImagePath, (string) $public->get($publicPath));
        $local->put($currentImagePath, (string) $public->get($publicPath));

        $sha256 = hash_file('sha256', (string) $public->path($publicPath));
        $postText = trim((string) $post->suggested_post_text);

        return [
            'post_id' => (int) $post->id,
            'tenant_id' => (int) $post->tenant_id,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'post_text' => $postText,
            'post_text_hash' => hash('sha256', $postText),
            'business_category' => $category,
            'language_code' => (string) ($post->language_code ?? ''),
            'sanitized_visual_meaning' => (string) $meaning['meaning'],
            'meaning_calls' => (int) ($meaning['calls'] ?? 1),
            'correction_used' => (bool) ($meaning['correction_used'] ?? false),
            'meaning_task' => (string) ($meaning['task'] ?? ''),
            'meaning_provider' => (string) ($meaning['provider'] ?? ''),
            'meaning_model' => (string) ($meaning['model'] ?? ''),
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
