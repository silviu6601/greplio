<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20E — five-post semantic-hook pilot executor.
 *
 * Reuses posts 4207-4211. Copy is unchanged; Step 20D images are preserved
 * as durable evidence before a Step 20E candidate is attached (only after
 * the semantic-hook gate passes). Nothing is published.
 */
final class GreplioStep20EVisualPilotService
{
    public const STEP = 'step20e_semantic_hook_visual_system_v1';

    public const MARKER = 'STEP20E_SEMANTIC_HOOK_VISUAL_20260904';

    private const EVIDENCE_DIR = 'greplio/review/step20e/evidence';

    public function __construct(
        private readonly GreplioSemanticHookVisualSynthesisService $synthesis,
        private readonly GooglePostImageGenerationService $generationService,
    ) {}

    /**
     * @param  array<int, int>  $postIds
     * @return array<string, mixed>
     */
    public function runForPostIds(array $postIds, bool $dryRun = false, ?int $maxAttempts = null): array
    {
        $results = [];
        $counts = ['accepted' => 0, 'rejected' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => 0];

        foreach ($postIds as $postId) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            if ($post === null) {
                $counts['skipped']++;
                $results[] = ['post_id' => (int) $postId, 'status' => 'post_not_found'];

                continue;
            }

            if ($this->generationService->customerHasOverride($post)) {
                $counts['skipped']++;
                $results[] = $this->postResult($post, 'skipped', null, 'customer_override_authoritative');

                continue;
            }

            if ($dryRun) {
                $counts['dry_run']++;
                $results[] = $this->postResult($post, 'dry_run', null, 'would_run_semantic_hook_synthesis');

                continue;
            }

            try {
                $result = $this->synthesis->prepare($post, $maxAttempts);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', null, 'synthesis_exception:'.$exception->getMessage());

                continue;
            }

            if ($result['status'] === 'accepted' && isset($result['image'])) {
                $this->attachAccepted($post, $result);
                $counts['accepted']++;
                $results[] = $this->postResult($post, 'accepted', $result, null);

                continue;
            }

            $this->recordAttempt($post, $result);
            $counts[in_array($result['status'], ['rejected', 'failed_provider', 'failed_judge'], true) ? 'rejected' : 'failed']++;
            $results[] = $this->postResult($post, (string) $result['status'], $result, (string) ($result['reason'] ?? 'no_image_fallback'));
        }

        return [
            'step' => self::STEP,
            'marker' => self::MARKER,
            'dry_run' => $dryRun,
            'counts' => $counts,
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function attachAccepted(LocationSeoSuggestion $post, array $result): void
    {
        $image = $result['image'];
        $path = (string) ($image['path'] ?? '');
        $url = (string) ($image['url'] ?? '');
        if ($path === '' || $url === '') {
            throw new \RuntimeException('accepted_result_missing_image');
        }

        $previous = filled($post->generated_image_path) ? (string) $post->generated_image_path : null;
        $evidence = $previous !== null ? $this->preservePrevious($post, $previous) : null;

        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $imageMeta = is_array($manager['image'] ?? null) ? $manager['image'] : [];
        $imageMeta = array_merge($imageMeta, [
            'manager_step' => 'content_image',
            'post_id' => (int) $post->id,
            'image_prompt_version' => 'semantic-hook-visual-v1',
            'image_provider' => 'openai',
            'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'image_quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'image_source' => 'ai_generated',
            'image_path' => $path,
            'pixel_gate' => 'PASS',
            'pixel_gate_version' => 'semantic-hook-visual-v1',
            'pixel_attempts' => (int) ($result['attempts'] ?? 1),
            'pixel_topic_relevance' => (string) data_get($result, 'gate.topic_relevance', 'STRONG'),
            'pixel_business_reality_risk' => (string) data_get($result, 'gate.business_reality_risk', 'LOW'),
            'pixel_semantic_alignment' => (float) data_get($result, 'gate.semantic_alignment', 0),
            'pixel_semantic_anchor_coverage' => (string) data_get($result, 'gate.semantic_anchor_coverage', 'NONE'),
            'pixel_semantic_hook_visible' => (bool) data_get($result, 'gate.semantic_hook_visible', false),
            'pixel_interchangeability' => (string) data_get($result, 'gate.interchangeability', 'HIGH'),
            'pixel_stock_photo_cliche' => (bool) data_get($result, 'gate.stock_photo_cliche', true),
            'pixel_aesthetic_quality' => (float) data_get($result, 'gate.aesthetic_quality', 0),
            'pixel_customer_publishable' => (bool) data_get($result, 'gate.customer_publishable', false),
            'pixel_google_reality_safety' => (string) data_get($result, 'gate.google_reality_safety', 'FAIL'),
            'unique_visual_idea' => (string) ($result['unique_visual_idea'] ?? ''),
            'representation_mode' => (string) ($result['representation_mode'] ?? ''),
            'customer_override' => false,
            'prepared_at' => now()->toDateTimeString(),
        ]);
        $manager['image'] = $imageMeta;
        $metadata['manager'] = $manager;
        $metadata[self::STEP] = $this->record($post, $result, $evidence, $path, true);

        $post->forceFill([
            'generated_image_path' => $path,
            'post_image_url' => $url,
            'post_image_alt' => Str::limit((string) ($post->title ?: 'Google post image'), 255),
            'metadata' => $metadata,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function recordAttempt(LocationSeoSuggestion $post, array $result): void
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $attempts = is_array($metadata[self::STEP.'_attempts'] ?? null) ? $metadata[self::STEP.'_attempts'] : [];
        $attempts[] = $this->record($post, $result, null, null, false);
        $metadata[self::STEP.'_attempts'] = array_slice($attempts, -10);
        $post->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function record(
        LocationSeoSuggestion $post,
        array $result,
        ?string $evidencePath,
        ?string $newPath,
        bool $accepted,
    ): array {
        return [
            'step' => self::STEP,
            'marker' => self::MARKER,
            'post_id' => (int) $post->id,
            'accepted' => $accepted,
            'status' => (string) ($result['status'] ?? 'rejected'),
            'previous_image_path' => filled($post->generated_image_path) ? (string) $post->generated_image_path : null,
            'previous_image_evidence_path' => $evidencePath,
            'new_image_path' => $newPath,
            'language' => (string) ($result['language'] ?? ''),
            'kernel' => $result['kernel'] ?? [],
            'truth_envelope' => $result['truth_envelope'] ?? [],
            'visual_dna' => $result['visual_dna'] ?? [],
            'visual_hook' => $result['visual_hook'] ?? [],
            'representation_mode_plan' => $result['representation_mode_plan'] ?? [],
            'concepts' => $result['concepts'] ?? [],
            'ranked_ids' => $result['ranked_ids'] ?? [],
            'diversity' => $result['diversity'] ?? [],
            'selected_concept' => $result['selected_concept'] ?? null,
            'unique_visual_idea' => $result['unique_visual_idea'] ?? null,
            'representation_mode' => $result['representation_mode'] ?? null,
            'prompt' => $result['prompt'] ?? null,
            'attempts' => (int) ($result['attempts'] ?? 0),
            'images_generated' => (int) ($result['images_generated'] ?? 0),
            'images_rejected' => (int) ($result['images_rejected'] ?? 0),
            'gate' => $result['gate'] ?? null,
            'evaluation' => $result['evaluation'] ?? null,
            'evaluations' => $result['evaluations'] ?? [],
            'reason' => $result['reason'] ?? null,
            'prepared_at' => $result['prepared_at'] ?? now()->toISOString(),
        ];
    }

    private function preservePrevious(LocationSeoSuggestion $post, string $previousPath): string
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($previousPath)) {
            return 'missing:'.$previousPath;
        }

        $relative = self::EVIDENCE_DIR.'/post-'.$post->id.'-step20e-'.Str::uuid().'.png';
        Storage::disk('local')->put($relative, (string) $disk->get($previousPath));

        return $relative;
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array<string, mixed>
     */
    private function postResult(LocationSeoSuggestion $post, string $status, ?array $result, ?string $reason): array
    {
        /** @var Location|null $location */
        $location = $post->location;

        return [
            'post_id' => (int) $post->id,
            'location_id' => (int) $post->location_id,
            'location_name' => (string) ($location?->name ?? ''),
            'status' => $status,
            'image_path' => $result['image']['path'] ?? null,
            'images_generated' => $result['images_generated'] ?? 0,
            'attempts' => $result['attempts'] ?? 0,
            'unique_visual_idea' => $result['unique_visual_idea'] ?? null,
            'representation_mode' => $result['representation_mode'] ?? null,
            'reason' => $reason,
        ];
    }
}
