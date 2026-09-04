<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20D — five-location visual pilot executor.
 *
 * Runs the truth-constrained synthesis for the existing pilot drafts (4207,
 * 4208, 4209, 4210, 4211), preserves every previous image as durable review
 * evidence and attaches a new candidate ONLY when the new gate passes. No
 * post copy is changed and nothing is published.
 */
final class GreplioStep20DVisualPilotService
{
    public const STEP = 'step20d_truth_constrained_visual_synthesis_v1';

    public const MARKER = 'STEP20D_TRUTH_CONSTRAINED_VISUAL_20260904';

    private const EVIDENCE_DIR = 'greplio/review/step20d/evidence';

    public function __construct(
        private readonly GreplioTruthConstrainedVisualSynthesisService $synthesis,
        private readonly GooglePostImageGenerationService $generationService,
    ) {}

    /**
     * @param  array<int, int>  $postIds
     * @return array<string, mixed>
     */
    public function runForPostIds(array $postIds, bool $dryRun = false): array
    {
        $results = [];
        $counts = [
            'accepted' => 0,
            'rejected' => 0,
            'failed' => 0,
            'skipped' => 0,
            'dry_run' => 0,
        ];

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
                $results[] = $this->postResult($post, 'dry_run', null, 'would_run_truth_constrained_synthesis');

                continue;
            }

            try {
                $result = $this->synthesis->prepare($post);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', null, 'synthesis_exception:'.$exception->getMessage());

                continue;
            }

            $status = $result['status'];
            if ($status === 'accepted' && isset($result['image'])) {
                $this->attachAccepted($post, $result);
                $counts['accepted']++;
                $results[] = $this->postResult($post, 'accepted', $result, null);

                continue;
            }

            $this->recordAttempt($post, $result);
            $count = in_array($status, ['rejected', 'failed_provider', 'failed_judge'], true) ? 'rejected' : 'failed';
            $counts[$count]++;
            $results[] = $this->postResult($post, $status, $result, (string) ($result['reason'] ?? 'no_image_fallback'));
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
            'image_prompt_version' => 'truth-constrained-visual-v1',
            'image_provider' => 'openai',
            'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'image_quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'image_source' => 'ai_generated',
            'image_path' => $path,
            'pixel_gate' => 'PASS',
            'pixel_gate_version' => 'truth-constrained-visual-v1',
            'pixel_attempts' => (int) ($result['attempts'] ?? 1),
            'pixel_topic_relevance' => (string) data_get($result, 'gate.topic_relevance', 'STRONG'),
            'pixel_business_reality_risk' => (string) data_get($result, 'gate.business_reality_risk', 'LOW'),
            'pixel_semantic_alignment' => (float) data_get($result, 'gate.semantic_alignment', 0),
            'pixel_aesthetic_quality' => (float) data_get($result, 'gate.aesthetic_quality', 0),
            'pixel_composition_quality' => (float) data_get($result, 'gate.composition_quality', 0),
            'pixel_professional_marketing_quality' => (float) data_get($result, 'gate.professional_marketing_quality', 0),
            'pixel_too_generic' => (bool) data_get($result, 'gate.too_generic', false),
            'pixel_customer_publishable' => (bool) data_get($result, 'gate.customer_publishable', false),
            'pixel_google_reality_safety' => (string) data_get($result, 'gate.google_reality_safety', 'FAIL'),
            'specificity_level' => 'TOPIC_SPECIFIC+CATEGORY_SPECIFIC',
            'customer_override' => false,
            'prepared_at' => now()->toDateTimeString(),
        ]);
        $manager['image'] = $imageMeta;
        $metadata['manager'] = $manager;
        $metadata[self::STEP] = $this->step20dRecord($post, $result, $evidence, $path);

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
        $attempts[] = $this->step20dRecord($post, $result, null, null, false);
        $metadata[self::STEP.'_attempts'] = array_slice($attempts, -10);
        $post->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function step20dRecord(
        LocationSeoSuggestion $post,
        array $result,
        ?string $evidencePath,
        ?string $newPath,
        bool $accepted = true,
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
            'specificity_budget' => $result['specificity_budget'] ?? [],
            'concepts' => $result['concepts'] ?? [],
            'concept_ids' => $result['concept_ids'] ?? [],
            'ranked_ids' => $result['ranked_ids'] ?? [],
            'selected_concept' => $result['selected_concept'] ?? null,
            'prompt' => $result['prompt'] ?? null,
            'attempts' => (int) ($result['attempts'] ?? 0),
            'images_generated' => (int) ($result['images_generated'] ?? 0),
            'images_rejected' => (int) ($result['images_rejected'] ?? 0),
            'gate' => $result['gate'] ?? null,
            'evaluation' => $result['evaluation'] ?? null,
            'evaluations' => $result['evaluations'] ?? [],
            'semantic_score_source' => (string) ($result['semantic_score_source'] ?? 'vlm_judge_v1'),
            'local_semantic_score' => $result['local_semantic_score'] ?? null,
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

        $relative = self::EVIDENCE_DIR.'/post-'.$post->id.'-old-'.Str::uuid().'.png';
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
            'reason' => $reason,
        ];
    }
}
