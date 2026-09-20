<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;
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

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $usedAttempts = $attempt;
            $reasonCodes = $lastDecision['reason_codes'] ?? [];
            $intent = $attempt === 1
                ? $this->intentService->forPost($post)
                : $this->intentService->saferRetryIntent($post, $reasonCodes, $attempt);
            $prompt = $intent->toPrompt();
            if ($attempt > 1) {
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
                return $this->result('ready', $post, $intent, $attempt, $lastDecision, $image, null);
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
                return $this->result('ready', $post, $intent, $attempt, $decision, $image, null);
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
    ): array {
        return [
            'status' => $status,
            'post_id' => (int) $post->id,
            'attempts' => $attempts,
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
