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
 * Step 20M.2 — primary post theme final refinement.
 *
 * Step 20M.1 architecture is preserved: POST -> CATEGORY_CONTEXT +
 * POST_THEME + consumer-side principle -> gpt-image-2. The only change is
 * that the theme task now selects ONE PRIMARY_POST_THEME (the single most
 * important visual message) instead of a summary of every idea in the post.
 * Exactly ONE raw gpt-image-2 review candidate is generated per post;
 * nothing is attached, no automated judge/retry runs, and no post row or
 * publication state is touched.
 */
final class GreplioStep20M2PrimaryThemeExperimentService
{
    public const STEP = 'step20m2_primary_theme_experiment_v1';

    public const MARKER = 'STEP20M2_PRIMARY_THEME_EXPERIMENT';

    public const PROMPT_VERSION = 'STEP20M2_PRIMARY_POST_THEME_V1';

    public const CATEGORY_PLACEHOLDER = '{{CATEGORY_CONTEXT}}';

    public const THEME_PLACEHOLDER = '{{PRIMARY_POST_THEME}}';

    public const IMAGE_PROMPT_TEMPLATE = <<<'PROMPT'
Create a professional, high-quality realistic editorial photograph for a
Google Business Profile post.

Category context:
{{CATEGORY_CONTEXT}}

Post theme:
{{PRIMARY_POST_THEME}}

Create a photograph that clearly combines the category context with the post
theme.

Keep the scene generic and non-identifiable. When the category normally
involves business premises, professional staff or a service environment,
prefer the customer/consumer side of the topic rather than the provider's
workplace or service delivery.

Use everyday lifestyle, planning, preparation, use, reflection, relevant
generic objects, close/partial framing and softly blurred environments where
appropriate.

Do not show a complete business interior or exterior, actual-looking staff or
customers/patients in business roles, signage, logos, exact menu items or
products, recognizable landmarks or distinctive views.

The photograph should be premium, natural and believable, not abstract art,
illustration, graphic design or a posed stock photograph.

Do not include readable text.
PROMPT;

    private const REVIEW_DIR = 'greplio/review/step20m2';

    public function __construct(
        private readonly GreplioPostCategoryContextService $categoryContextService,
        private readonly GreplioPrimaryPostThemeGenerator $themeGenerator,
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
            'theme_calls' => 0,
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
            $categoryContext = $this->categoryContextService->normalize($category);
            if ($categoryContext === '') {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'unnormalizable_business_category');

                continue;
            }

            if ($dryRun) {
                $counts['dry_run']++;
                $results[] = $this->postResult($post, 'planned', $postText, null);

                continue;
            }

            $theme = $this->themeGenerator->generate(
                $postText,
                $this->protectedTokens($location),
                $this->categoryTokens($categoryContext),
            );
            $counts['theme_calls'] += (int) ($theme['calls'] ?? 1);
            if (($theme['ok'] ?? false) !== true || ! is_string($theme['theme'] ?? null)) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, (string) ($theme['reason'] ?? 'theme_failed'));

                continue;
            }

            $prompt = $this->compileImagePrompt($categoryContext, (string) $theme['theme']);

            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', $postText, 'image_provider:'.$exception->getMessage());

                continue;
            }

            $record = $this->persist($post, $location, $category, $categoryContext, $theme, $prompt, $image, $runKey);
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

    public function compileImagePrompt(string $categoryContext, string $theme): string
    {
        $prompt = str_replace(self::CATEGORY_PLACEHOLDER, trim($categoryContext), self::IMAGE_PROMPT_TEMPLATE);
        $prompt = str_replace(self::THEME_PLACEHOLDER, trim($theme), $prompt);

        return trim($prompt);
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
     * Full category phrase + category-world words that a primary theme must
     * not merely repeat (the category is provided separately in the prompt).
     *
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

    /**
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>
     */
    private function persist(
        LocationSeoSuggestion $post,
        Location $location,
        string $category,
        string $categoryContext,
        array $theme,
        string $prompt,
        array $image,
        string $runKey,
    ): array {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $publicPath = (string) $image['path'];
        $fileName = 'post-'.$post->id.'-step20m2-'.Str::uuid().'.png';
        $runImagePath = self::REVIEW_DIR.'/'.$runKey.'/'.$fileName;
        $currentImagePath = self::REVIEW_DIR.'/current/post-'.$post->id.'-step20m2.png';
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
            'language_code' => (string) ($post->language_code ?? ''),
            'business_category' => $category,
            'category_context' => $categoryContext,
            'primary_post_theme' => (string) $theme['theme'],
            'theme_calls' => (int) ($theme['calls'] ?? 1),
            'correction_used' => (bool) ($theme['correction_used'] ?? false),
            'theme_task' => (string) ($theme['task'] ?? ''),
            'theme_provider' => (string) ($theme['provider'] ?? ''),
            'theme_model' => (string) ($theme['model'] ?? ''),
            'one_dominant_idea' => (bool) ($theme['one_dominant_idea'] ?? true),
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
