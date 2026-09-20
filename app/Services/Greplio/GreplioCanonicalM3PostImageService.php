<?php

namespace App\Services\Greplio;

use App\Constants\GreplioVisual;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\VisualSynthesis\GreplioPostCategoryContextService;
use App\Services\Greplio\VisualSynthesis\GreplioPrimaryPostThemeGenerator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20N — canonical Step 20M.3 theme-first AI image path.
 *
 * Production image semantics:
 * POST -> CATEGORY_CONTEXT + PRIMARY_POST_THEME -> GPT-IMAGE-2, where the
 * PRIMARY_POST_THEME drives the MAIN subject/action, CATEGORY_CONTEXT is
 * secondary supporting context, the consumer side is preferred over the
 * provider side, and business identity stays non-specific. Customer-selected
 * real media remains the highest priority and bypasses AI generation.
 *
 * This is the ONLY canonical AI-image path used by the Step 20N real
 * production run. It never invokes semantic kernels, visual hooks, motif
 * libraries, Visual DNA, representation modes, abstraction planners or the
 * old generic-visual-intent family lexicons, and it never auto-decides
 * acceptance: image attempts are bounded to hard-failure retries only and
 * human review remains authoritative.
 */
final class GreplioCanonicalM3PostImageService
{
    public const STEP = 'step20n_real_m3_production_run';

    public const IMAGE_STRATEGY = 'STEP20M3_THEME_FIRST';

    public const IMAGE_PROMPT_VERSION = 'STEP20M3_THEME_FIRST_V1';

    public const MAX_ATTEMPTS = 2;

    public const CATEGORY_PLACEHOLDER = '{{CATEGORY_CONTEXT}}';

    public const THEME_PLACEHOLDER = '{{PRIMARY_POST_THEME}}';

    public const IMAGE_PROMPT_TEMPLATE = <<<'PROMPT'
Create a professional, high-quality realistic editorial photograph for a
Google Business Profile post.

Category context:
{{CATEGORY_CONTEXT}}

Post theme:
{{PRIMARY_POST_THEME}}

The MAIN subject or visible action of the photograph must clearly represent
the POST THEME.

Use the CATEGORY CONTEXT only as subtle supporting context so the image still
feels appropriate to the type of business. Do not substitute a generic
category scene for the theme.

Keep the scene generic and non-identifiable. When the category normally
involves premises, professional staff or service delivery, prefer the
customer/consumer side of the topic.

Use natural lifestyle moments, actions, relevant generic objects, close or
partial framing and softly blurred environments where appropriate.

Do not show a complete business interior or exterior, actual-looking staff or
customers/patients in business roles, signage, logos, exact menu items or
products, recognizable landmarks or distinctive views.

The photograph should be premium, natural and believable, not abstract art,
illustration, graphic design or posed stock photography.

Do not depict rating stars, review scores, review interfaces or quantitative
reputation indicators. Do not make a specific dish, cocktail or product the
prominent hero subject.

Do not include readable text.
PROMPT;

    public function __construct(
        private readonly GreplioPostCategoryContextService $categoryContextService,
        private readonly GreplioPrimaryPostThemeGenerator $themeGenerator,
        private readonly GooglePostImageGenerator $imageGenerator,
        private readonly GoogleContentManagerVisualServices $visualServices,
    ) {}

    public function compileImagePrompt(string $categoryContext, string $theme): string
    {
        $prompt = str_replace(self::CATEGORY_PLACEHOLDER, trim($categoryContext), self::IMAGE_PROMPT_TEMPLATE);
        $prompt = str_replace(self::THEME_PLACEHOLDER, trim($theme), $prompt);

        return trim($prompt);
    }

    /**
     * Bounded regeneration of one post image after a human-flagged hard
     * failure (e.g. generated rating stars or a hero product). The canonical
     * M.3 strategy and prompt are unchanged apart from the fixed micro
     * output guards; the previous image is preserved as review evidence.
     *
     * @return array<string, mixed>
     */
    public function regenerate(LocationSeoSuggestion $post, ?Tenant $tenant = null, int $maxAttempts = 1): array
    {
        $tenant = $tenant ?? Tenant::query()->find($post->tenant_id);
        if ($tenant === null) {
            return $this->result($post, 'failed', null, null, 0, 'tenant_missing');
        }
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $imageMeta = is_array($manager['image'] ?? null) ? $manager['image'] : [];
        $categoryContext = trim((string) ($imageMeta['category_context'] ?? ''));
        $theme = trim((string) ($imageMeta['primary_post_theme'] ?? ''));
        if ($categoryContext === '' || $theme === '') {
            return $this->result($post, 'failed', null, null, 0, 'missing_canonical_image_metadata');
        }
        $prompt = $this->compileImagePrompt($categoryContext, $theme);
        $previousPath = (string) ($post->generated_image_path ?? '');
        $previousUrl = (string) ($post->post_image_url ?? '');
        $image = null;
        $attempts = 0;
        $lastReason = null;

        for ($attempt = 1; $attempt <= max(1, min(2, $maxAttempts)); $attempt++) {
            $attempts = $attempt;
            try {
                $image = $this->imageGenerator->generateWithPrompt($post, $prompt);

                break;
            } catch (Throwable $exception) {
                $lastReason = 'image_provider:'.$exception->getMessage();
            }
        }
        if ($image === null) {
            return $this->result($post, 'failed', $categoryContext, ['ok' => true, 'theme' => $theme, 'calls' => 0], $attempts, (string) ($lastReason ?? 'image_failed'), $prompt);
        }

        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $corrections = is_array($metadata[self::STEP.'.corrections'] ?? null) ? $metadata[self::STEP.'.corrections'] : [];
        $corrections[] = [
            'post_id' => (int) $post->id,
            'reason' => 'human_hard_failure_regeneration',
            'previous_image_path' => $previousPath,
            'previous_image_url' => $previousUrl,
            'image_path' => $image['path'],
            'image_url' => $image['url'],
            'prompt_version' => self::IMAGE_PROMPT_VERSION,
            'exact_prompt' => $prompt,
            'attempts' => $attempts,
            'corrected_at' => now()->toISOString(),
        ];
        $metadata[self::STEP.'.corrections'] = $corrections;
        $post->forceFill(['metadata' => $metadata])->save();

        $result = $this->result($post, 'ready', $categoryContext, ['ok' => true, 'theme' => $theme, 'calls' => 0], $attempts, null, $prompt, $image);
        $this->attach($post, $result, (string) ($imageMeta['category'] ?? ''), $categoryContext, ['ok' => true, 'theme' => $theme, 'calls' => 0, 'provider' => 'canonical_metadata', 'model' => 'n/a'], $prompt, $image, $attempts);

        $post->refresh();
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        if (is_array($manager['image'] ?? null)) {
            $manager['image']['previous_image_path'] = $previousPath;
            $manager['image']['previous_image_url'] = $previousUrl;
            $manager['image']['correction_reason'] = 'human_hard_failure_regeneration';
        }
        $metadata['manager'] = $manager;
        $post->forceFill(['metadata' => $metadata])->save();

        return $result + ['previous_image_path' => $previousPath, 'previous_image_url' => $previousUrl];
    }

    /**
     * Prepare one image for a real production post using the canonical M.3
     * strategy and attach it to the post. Real media priority is honored.
     *
     * @return array<string, mixed>
     */
    public function prepare(LocationSeoSuggestion $post, ?Tenant $tenant = null, int $maxAttempts = self::MAX_ATTEMPTS): array
    {
        $tenant = $tenant ?? Tenant::query()->find($post->tenant_id);
        if ($tenant === null) {
            return $this->result($post, 'failed', null, null, 0, 'tenant_missing');
        }
        if (filled($post->post_image_url) || filled($post->post_image_path) || filled($post->generated_image_path)) {
            return $this->result($post, 'real_media', null, null, 0, 'customer_real_media_present');
        }

        $policy = $this->visualServices->businessProfile($tenant)['ai_image_policy'] ?? GreplioVisual::AI_POLICY_AI_ALLOWED;
        if (in_array($policy, [GreplioVisual::AI_POLICY_NO_AI, GreplioVisual::AI_POLICY_NO_IMAGES], true)) {
            return $this->result($post, 'skipped', null, null, 0, 'ai_image_disabled_no_image');
        }

        $category = $this->categoryFor($post);
        $categoryContext = $category !== '' ? $this->categoryContextService->normalize($category) : '';
        if ($categoryContext === '') {
            return $this->result($post, 'failed', null, null, 0, 'missing_business_category');
        }

        $theme = $this->themeFor($post, $categoryContext);
        if (($theme['ok'] ?? false) !== true || ! is_string($theme['theme'] ?? null)) {
            return $this->result($post, 'failed', null, null, 0, (string) ($theme['reason'] ?? 'theme_failed'));
        }

        $prompt = $this->compileImagePrompt($categoryContext, (string) $theme['theme']);
        $attempts = 0;
        $image = null;
        $lastReason = null;

        for ($attempt = 1; $attempt <= max(1, min(self::MAX_ATTEMPTS, $maxAttempts)); $attempt++) {
            $attempts = $attempt;
            try {
                $image = $this->imageGenerator->generateWithPrompt($post, $prompt);

                break;
            } catch (Throwable $exception) {
                $lastReason = 'image_provider:'.$exception->getMessage();
            }
        }

        if ($image === null) {
            return $this->result($post, 'failed', $categoryContext, $theme, $attempts, (string) ($lastReason ?? 'image_failed'));
        }

        $result = $this->result($post, 'ready', $categoryContext, $theme, $attempts, null, $prompt, $image);
        $this->attach($post, $result, $category, $categoryContext, $theme, $prompt, $image, $attempts);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function themeFor(LocationSeoSuggestion $post, string $categoryContext, ?string $postText = null): array
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $imageMeta = is_array($manager['image'] ?? null) ? $manager['image'] : [];
        $storedTheme = (string) ($imageMeta['primary_post_theme'] ?? $metadata[self::STEP.'.primary_post_theme'] ?? '');
        if ($storedTheme !== '') {
            return [
                'ok' => true,
                'theme' => $storedTheme,
                'provider' => 'canonical_metadata',
                'model' => 'n/a',
                'calls' => 0,
                'correction_used' => false,
                'theme_source' => 'post_metadata',
            ];
        }

        $location = $post->location;

        return $this->themeGenerator->generate(
            trim((string) ($postText ?? $post->suggested_post_text)),
            $location !== null ? $this->protectedTokens($location) : [],
            $categoryContext !== '' ? $this->categoryTokens($categoryContext) : [],
        );
    }

    /**
     * Step 29C — the canonical theme-first prompt for a post that was not
     * prepared by the Content Manager (for example a draft the customer just
     * created, or one created from a Content Idea).
     *
     * It reuses the approved category-context and primary-theme inputs, drawing
     * the theme from the post's own grounded text (its copy plus any Content
     * Idea brief). Returns null when Greplio has nothing to ground a visual in,
     * so callers can stop before spending a paid generation.
     *
     * @return array{category_context: string, theme: string, prompt: string, theme_calls: int, theme_provider: string, theme_model: string}|null
     */
    public function themeFirstPromptFor(LocationSeoSuggestion $post, ?Tenant $tenant = null): ?array
    {
        $category = $this->categoryFor($post);
        $categoryContext = $category !== '' ? $this->categoryContextService->normalize($category) : '';

        if ($categoryContext === '') {
            return null;
        }

        $postText = trim($post->groundedSourceText());

        if ($postText === '') {
            return null;
        }

        $theme = $this->themeFor($post, $categoryContext, $postText);

        if (($theme['ok'] ?? false) !== true || ! is_string($theme['theme'] ?? null) || trim($theme['theme']) === '') {
            return null;
        }

        return [
            'category_context' => $categoryContext,
            'theme' => (string) $theme['theme'],
            'prompt' => $this->compileImagePrompt($categoryContext, (string) $theme['theme']),
            'theme_calls' => (int) ($theme['calls'] ?? 0),
            'theme_provider' => (string) ($theme['provider'] ?? ''),
            'theme_model' => (string) ($theme['model'] ?? ''),
        ];
    }

    private function categoryFor(LocationSeoSuggestion $post): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $post->location_id)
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
     * @param  array{path: string, url: string, prompt: string}  $image
     * @return array<string, mixed>
     */
    private function result(
        LocationSeoSuggestion $post,
        string $status,
        ?string $categoryContext,
        ?array $theme,
        int $attempts,
        ?string $reason,
        ?string $prompt = null,
        ?array $image = null,
    ): array {
        return [
            'status' => $status,
            'post_id' => (int) $post->id,
            'location_id' => (int) $post->location_id,
            'tenant_id' => (int) $post->tenant_id,
            'category_context' => $categoryContext,
            'primary_post_theme' => is_array($theme) ? ($theme['theme'] ?? null) : null,
            'theme_calls' => is_array($theme) ? (int) ($theme['calls'] ?? 0) : 0,
            'theme_provider' => is_array($theme) ? (string) ($theme['provider'] ?? '') : '',
            'theme_model' => is_array($theme) ? (string) ($theme['model'] ?? '') : '',
            'attempts' => $attempts,
            'image_strategy' => self::IMAGE_STRATEGY,
            'prompt_version' => self::IMAGE_PROMPT_VERSION,
            'exact_prompt' => $prompt,
            'image' => $image,
            'image_path' => $image['path'] ?? null,
            'image_url' => $image['url'] ?? null,
            'pixel_gate' => 'HUMAN_REVIEW',
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $theme
     * @param  array{path: string, url: string, prompt: string}  $image
     */
    private function attach(
        LocationSeoSuggestion $post,
        array $result,
        string $category,
        string $categoryContext,
        array $theme,
        string $prompt,
        array $image,
        int $attempts,
    ): void {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $manager['image'] = [
            'manager_step' => 'content_image',
            'post_id' => (int) $post->id,
            'image_strategy' => self::IMAGE_STRATEGY,
            'image_prompt_version' => self::IMAGE_PROMPT_VERSION,
            'image_provider' => 'openai',
            'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'image_quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'image_source' => 'ai_generated',
            'image_path' => $image['path'],
            'category' => $category,
            'category_context' => $categoryContext,
            'primary_post_theme' => (string) $theme['theme'],
            'theme_provider' => (string) ($theme['provider'] ?? ''),
            'theme_model' => (string) ($theme['model'] ?? ''),
            'theme_calls' => (int) ($theme['calls'] ?? 0),
            'attempts' => $attempts,
            'pixel_gate' => 'HUMAN_REVIEW',
            'customer_override' => false,
            'prepared_at' => now()->toDateTimeString(),
        ];
        $metadata['manager'] = $manager;
        $metadata[self::STEP.'.images'][] = [
            'post_id' => (int) $post->id,
            'image_path' => $image['path'],
            'image_url' => $image['url'],
            'image_sha256' => hash_file('sha256', (string) Storage::disk('public')->path($image['path'])),
            'primary_post_theme' => (string) $theme['theme'],
            'category_context' => $categoryContext,
            'exact_prompt' => $prompt,
            'attempts' => $attempts,
            'generated_at' => now()->toISOString(),
        ];

        $post->forceFill([
            'generated_image_path' => $image['path'],
            'post_image_url' => $image['url'],
            'post_image_alt' => Str::limit((string) ($post->title ?: 'Google post image'), 255),
            'metadata' => $metadata,
        ])->save();
    }
}
