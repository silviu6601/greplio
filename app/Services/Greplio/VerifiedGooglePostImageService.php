<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Canonical AI Google post image pipeline:
 *
 * GenericVisualIntent -> image generation -> actual-pixel vision verification
 * -> accept / generic retry / fallback (no image).
 *
 * Verified real business media is selected before this service is ever called
 * and is never routed through AI generation or pixel verification.
 */
class VerifiedGooglePostImageService
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly GooglePostImageGenerator $generator,
        private readonly GenericVisualIntentService $intentService,
        private readonly VisionPixelEvaluationService $vision,
        private readonly VisualPixelDecisionService $decision,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(LocationSeoSuggestion $post): array
    {
        $verificationEnabled = (bool) config('services.greplio.google_post_pixel_verification_enabled', true);
        $maxAttempts = max(1, min(self::MAX_ATTEMPTS, (int) config('services.greplio.google_post_image_max_total_attempts', self::MAX_ATTEMPTS)));
        $topic = $this->topicFor($post);
        $lastDecision = null;
        $usedAttempts = 0;

        /*
         * Step 29C — image generation is grounded in the approved theme-first
         * strategy: the canonical prompt is compiled from the business category
         * context plus a primary post theme drawn from the post's own text and
         * any Content Idea brief. Greplio refuses to spend a paid generation
         * when there is nothing to ground a visual in.
         */
        $canonical = $this->canonicalVisualInputs($post);

        if ($canonical === null && trim($post->groundedSourceText()) === '') {
            Log::warning('greplio.google_post_image_missing_post_text', [
                'tenant_id' => $post->tenant_id,
                'location_id' => $post->location_id,
                'post_id' => $post->id,
            ]);

            return $this->result('failed', $post, $this->intentService->forPost($post), 0, null, null, 'missing_post_text');
        }

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $usedAttempts = $attempt;
            $reasonCodes = $lastDecision['reason_codes'] ?? [];
            $intent = $attempt === 1 || $canonical !== null
                ? $this->intentService->forPost($post)
                : $this->intentService->saferRetryIntent($post, $reasonCodes, $attempt);
            $prompt = $canonical['prompt'] ?? $intent->toPrompt();

            if ($canonical === null && $attempt > 1) {
                $prompt = $this->intentService->saferRetryPrompt($post, $reasonCodes, $attempt);
            }

            try {
                $image = $this->generator->generate($post, $prompt);
            } catch (Throwable $exception) {
                /* Operator truth: the customer sees simple copy, operators see the cause. */
                Log::warning('greplio.google_post_image_failed', [
                    'tenant_id' => $post->tenant_id,
                    'location_id' => $post->location_id,
                    'post_id' => $post->id,
                    'attempt' => $attempt,
                    'failure' => $exception->getMessage(),
                ]);

                return $this->result('failed', $post, $intent, $attempt, $lastDecision, null, 'image_provider:'.$exception->getMessage());
            }

            if (! $verificationEnabled) {
                return $this->result('ready', $post, $intent, $attempt, $lastDecision, $image, null, $canonical);
            }

            try {
                $evaluation = $this->vision->evaluate(
                    (string) Storage::disk('public')->path($image['path']),
                    $topic,
                );
                $decision = $this->decision->decide($evaluation);
            } catch (Throwable $exception) {
                Storage::disk('public')->delete($image['path']);

                Log::warning('greplio.google_post_image_verification_failed', [
                    'tenant_id' => $post->tenant_id,
                    'location_id' => $post->location_id,
                    'post_id' => $post->id,
                    'attempt' => $attempt,
                    'failure' => $exception->getMessage(),
                ]);

                return $this->result('failed', $post, $intent, $attempt, $lastDecision, null, 'pixel_verification:'.$exception->getMessage());
            }

            if ($decision['passed']) {
                return $this->result('ready', $post, $intent, $attempt, $decision, $image, null, $canonical);
            }

            /*
             * A rejected attempt is never silent: the reason codes are recorded
             * for operators. No provider payload or credential is logged here.
             */
            Log::warning('greplio.google_post_image_pixel_rejected', [
                'tenant_id' => $post->tenant_id,
                'location_id' => $post->location_id,
                'post_id' => $post->id,
                'attempt' => $attempt,
                'visual_mode' => $intent->visual_mode->value,
                'reason_codes' => $decision['reason_codes'] ?? [],
                'topic_relevance' => $decision['topic_relevance'] ?? null,
                'business_reality_risk' => $decision['business_reality_risk'] ?? null,
            ]);

            $lastDecision = $decision;
            Storage::disk('public')->delete($image['path']);
        }

        $finalIntent = $this->intentService->saferRetryIntent($post, $lastDecision['reason_codes'] ?? [], $usedAttempts);

        Log::warning('greplio.google_post_image_rejected', [
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => $post->id,
            'attempts' => $usedAttempts,
            'reason_codes' => $lastDecision['reason_codes'] ?? [],
        ]);

        return $this->result('rejected', $post, $finalIntent, $usedAttempts, $lastDecision, null, 'pixel_reality_rejected_after_max_retries');
    }

    /**
     * Canonical, approved theme-first visual inputs for this post, or null when
     * the business category or the grounded text is missing.
     *
     * @return array{category_context: string, theme: string, prompt: string, theme_calls: int, theme_provider: string, theme_model: string}|null
     */
    private function canonicalVisualInputs(LocationSeoSuggestion $post): ?array
    {
        try {
            return app(GreplioCanonicalM3PostImageService::class)
                ->themeFirstPromptFor($post, Tenant::query()->find($post->tenant_id));
        } catch (Throwable $exception) {
            /* A theme failure must not become an image failure: fall back to the grounded generic intent. */
            Log::warning('greplio.google_post_image_theme_failed', [
                'tenant_id' => $post->tenant_id,
                'location_id' => $post->location_id,
                'post_id' => $post->id,
                'failure' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $decision
     * @param  array{path: string, url: string, prompt: string}|null  $image
     * @return array<string, mixed>
     */
    private function result(
        string $status,
        LocationSeoSuggestion $post,
        GenericVisualIntent $intent,
        int $attempts,
        ?array $decision,
        ?array $image,
        ?string $reason,
        ?array $canonical = null,
    ): array {
        return [
            'status' => $status,
            'post_id' => (int) $post->id,
            'attempts' => $attempts,
            'image_strategy' => $canonical !== null ? GreplioCanonicalM3PostImageService::IMAGE_STRATEGY : 'GENERIC_VISUAL_INTENT',
            'category_context' => $canonical['category_context'] ?? null,
            'primary_post_theme' => $canonical['theme'] ?? null,
            'visual_mode' => $intent->visual_mode->value,
            'topic_relevance' => $decision['topic_relevance'] ?? 'STRONG',
            'business_reality_risk' => $decision['business_reality_risk'] ?? 'LOW',
            'reason_codes' => $decision['reason_codes'] ?? [],
            'pixel_gate' => $status === 'ready' ? 'PASS' : 'REJECT',
            'image' => $image,
            'image_path' => $image['path'] ?? null,
            'image_url' => $image['url'] ?? null,
            'prompt' => $image['prompt'] ?? null,
            'reason' => $reason,
        ];
    }

    private function topicFor(LocationSeoSuggestion $post): string
    {
        $topic = (string) ($post->title ?: $post->summary ?: $post->suggested_post_text ?: 'this post topic');

        return Str::limit(trim($topic), 180);
    }
}
