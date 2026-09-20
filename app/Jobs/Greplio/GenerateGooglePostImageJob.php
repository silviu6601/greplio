<?php

namespace App\Jobs\Greplio;

use App\Models\GooglePostImageGeneration;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\VerifiedGooglePostImageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes one durable asynchronous image-generation request.
 *
 * Carries identifiers only. Every attach is guarded: tenant/location scope,
 * request currency, and the post's explicit customer image override. A late
 * result can never overwrite a customer-selected image.
 */
class GenerateGooglePostImageJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * Step 29C — the image provider needs minutes per attempt, so this job must
     * run on the long-running supervisor. Its timeout has to stay below that
     * supervisor's timeout (1000s) and the connection retry_after (1200s).
     */
    public int $timeout = 600;

    public function __construct(public readonly int $generationId)
    {
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-intelligence');
            $this->onQueue('google-post-image');
        }
    }

    public function uniqueId(): string
    {
        return 'google-post-image:'.$this->generationId;
    }

    public function handle(
        GooglePostImageGenerationService $generationService,
        VerifiedGooglePostImageService $verifiedService,
    ): void {
        $request = GooglePostImageGeneration::query()->find($this->generationId);
        if ($request === null || $request->status !== GooglePostImageGeneration::STATUS_QUEUED) {
            return;
        }

        $post = LocationSeoSuggestion::query()->with('location')->find($request->post_id);
        if (
            $post === null
            || (int) $post->tenant_id !== (int) $request->tenant_id
            || (int) $post->location_id !== (int) $request->location_id
            || $post->location === null
        ) {
            $request->forceFill([
                'status' => GooglePostImageGeneration::STATUS_FAILED,
                'failed_at' => now(),
                'failure_category' => GooglePostImageGeneration::FAILURE_PERMANENT,
            ])->save();

            return;
        }

        if ($generationService->customerHasOverride($post)) {
            $request->forceFill([
                'status' => GooglePostImageGeneration::STATUS_SUPERSEDED,
                'superseded_at' => now(),
            ])->save();

            return;
        }

        $request->forceFill([
            'status' => GooglePostImageGeneration::STATUS_GENERATING,
            'started_at' => now(),
        ])->save();

        try {
            $verified = $verifiedService->prepare($post);
            if ($verified['status'] !== 'ready' || ! isset($verified['image'])) {
                throw new \RuntimeException((string) ($verified['reason'] ?? 'pixel_reality_rejected'));
            }
            $image = $verified['image'];
            $this->validateImage($image['path']);
        } catch (Throwable $exception) {
            $this->markFailed($request, $this->failureCategory($exception), $exception);

            return;
        }

        $request->refresh();
        if (
            $request->status !== GooglePostImageGeneration::STATUS_GENERATING
            || $generationService->customerHasOverride($post->refresh())
        ) {
            Storage::disk('public')->delete($image['path']);
            $request->forceFill([
                'status' => GooglePostImageGeneration::STATUS_SUPERSEDED,
                'superseded_at' => now(),
            ])->save();

            return;
        }

        $this->attachToPost($post, $image['path'], $image['url'], $generationService, $verified);

        $request->forceFill([
            'status' => GooglePostImageGeneration::STATUS_READY,
            'completed_at' => now(),
            'generated_image_path' => $image['path'],
        ])->save();

        Log::info('greplio.google_post_image_async_ready', [
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => $post->id,
            'generation_id' => $request->id,
            'image_path' => $image['path'],
        ]);
    }

    private function attachToPost(
        LocationSeoSuggestion $post,
        string $path,
        string $url,
        GooglePostImageGenerationService $generationService,
        array $verified,
    ): void {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $tenant = Tenant::query()->find($post->tenant_id);
        $context = $tenant !== null
            ? app(GoogleContentManagerVisualServices::class)->contextFor($post, $tenant)
            : [];
        $manager['image'] = [
            'manager_step' => 'content_image',
            'post_id' => (int) $post->id,
            'image_prompt_version' => 'async-google-post-image-v1',
            'image_strategy' => (string) ($verified['image_strategy'] ?? ''),
            'category_context' => (string) ($verified['category_context'] ?? ''),
            'primary_post_theme' => (string) ($verified['primary_post_theme'] ?? ''),
            'image_context_fingerprint' => $context['fingerprint'] ?? null,
            'image_context_status' => 'CURRENT',
            'visual_archetype' => $context['visual_archetype'] ?? '',
            'visual_variant' => $context['visual_variant'] ?? '',
            'season' => $context['season'] ?? '',
            'image_provider' => 'openai',
            'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'image_source' => 'ai_generated',
            'image_path' => $path,
            'generic_visual_mode' => (string) ($verified['visual_mode'] ?? ''),
            'pixel_gate' => 'PASS',
            'pixel_attempts' => (int) ($verified['attempts'] ?? 1),
            'pixel_topic_relevance' => (string) ($verified['topic_relevance'] ?? 'STRONG'),
            'pixel_business_reality_risk' => (string) ($verified['business_reality_risk'] ?? 'LOW'),
            'prepared_at' => now()->toDateTimeString(),
            'customer_override' => false,
        ];
        $metadata['manager'] = $manager;

        $post->forceFill([
            'generated_image_path' => $path,
            'post_image_url' => $url,
            'post_image_alt' => Str::limit((string) ($post->title ?: 'Google post image'), 255),
            'metadata' => $metadata,
        ])->save();
    }

    private function validateImage(string $path): void
    {
        $full = Storage::disk('public')->path($path);
        if (! is_file($full)) {
            throw new \RuntimeException('generated_image_missing');
        }

        $size = @getimagesize($full);
        if (! is_array($size) || $size[0] < 250 || $size[1] < 250) {
            throw new \RuntimeException('generated_image_invalid');
        }
    }

    private function markFailed(GooglePostImageGeneration $request, string $category, Throwable $exception): void
    {
        $request->forceFill([
            'status' => GooglePostImageGeneration::STATUS_FAILED,
            'failed_at' => now(),
            'failure_category' => $category,
        ])->save();

        Log::warning('greplio.google_post_image_async_failed', [
            'tenant_id' => $request->tenant_id,
            'location_id' => $request->location_id,
            'post_id' => $request->post_id,
            'generation_id' => $request->id,
            'failure_category' => $category,
            'detail' => Str::limit($exception->getMessage(), 300),
        ]);
    }

    private function failureCategory(Throwable $exception): string
    {
        $message = mb_strtolower($exception->getMessage());
        if (str_contains($message, '429') || str_contains($message, 'credit_balance')) {
            return GooglePostImageGeneration::FAILURE_PERMANENT;
        }
        /* Nothing to ground a visual in: retrying changes nothing. */
        if (str_contains($message, 'missing_post_text')) {
            return GooglePostImageGeneration::FAILURE_PERMANENT;
        }
        if (str_contains($message, 'timeout') || str_contains($message, 'network') || str_contains($message, 'connection')) {
            return GooglePostImageGeneration::FAILURE_NETWORK;
        }

        return GooglePostImageGeneration::FAILURE_TRANSIENT;
    }
}
