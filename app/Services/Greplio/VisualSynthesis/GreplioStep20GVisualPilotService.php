<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 20G — premium abstract/branded-editorial pilot executor.
 *
 * Reuses existing Step 20F posts/copy (4372-4376). Step 20F finals are
 * preserved as evidence before a Step 20G composite attaches (only after the
 * premium gate passes). Typography is deterministic; no AI-generated text.
 */
final class GreplioStep20GVisualPilotService
{
    public const STEP = 'step20g_premium_abstract_editorial_v1';

    public const MARKER = 'STEP20G_PREMIUM_ABSTRACT_20260904';

    private const EVIDENCE_DIR = 'greplio/review/step20g/evidence';

    public function __construct(
        private readonly GreplioPremiumAbstractVisualSynthesisService $synthesis,
        private readonly GreplioPostGraphicComposer $composer,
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
                $results[] = $this->postResult($post, 'dry_run', null, 'would_run_premium_abstract_synthesis');

                continue;
            }

            try {
                $result = $this->synthesis->prepare($post, $maxAttempts);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $results[] = $this->postResult($post, 'failed', null, 'synthesis_exception:'.$exception->getMessage());

                continue;
            }

            if ($result['status'] !== 'accepted' || ! isset($result['background'])) {
                $counts['rejected']++;
                $results[] = $this->postResult($post, 'rejected', $result, (string) ($result['reason'] ?? 'no_background'));

                continue;
            }

            $attached = $this->attachComposite($post, $result);
            if (! $attached['attached']) {
                $counts['rejected']++;
                $results[] = $this->postResult($post, 'rejected', $result, (string) $attached['reason']);

                continue;
            }
            $counts['accepted']++;
            $results[] = $this->postResult($post, 'accepted', $attached['record'] ?? $result, null);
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
     * @return array{attached: bool, reason: ?string, record?: array<string, mixed>}
     */
    private function attachComposite(LocationSeoSuggestion $post, array $result): array
    {
        $backgroundPath = (string) Storage::disk('public')->path((string) $result['background']['path']);
        /** @var Location|null $location */
        $location = $post->location;
        $concept = is_array($result['selected_concept'] ?? null) ? $result['selected_concept'] : [];
        $safeArea = (string) ($concept['text_safe_area'] ?? 'BOTTOM');
        $headline = (string) ($result['headline'] ?? '');
        $businessName = (string) ($location?->name ?? '');

        try {
            $composite = $this->composer->compose($backgroundPath, [
                'headline' => $headline,
                'headline_source' => 'derived from post semantic kernel ('.($result['motif_family'] ?? '').')',
                'business_name' => $businessName,
                'text_safe_area' => $safeArea,
            ]);
        } catch (Throwable $exception) {
            return ['attached' => false, 'reason' => 'compositor:'.$exception->getMessage()];
        }

        $finalPath = $composite['path_b'] ?? $composite['path_a'];
        $finalUrl = $composite['url_b'] ?? $composite['url_a'];
        if ($finalPath === null || $finalUrl === null) {
            return ['attached' => false, 'reason' => 'composite_missing'];
        }

        $previous = filled($post->generated_image_path) ? (string) $post->generated_image_path : null;
        $evidence = $previous !== null ? $this->preservePrevious($post, $previous) : null;
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $imageMeta = is_array($manager['image'] ?? null) ? $manager['image'] : [];
        $imageMeta = array_merge($imageMeta, [
            'image_prompt_version' => 'premium-abstract-editorial-v1',
            'image_provider' => 'openai',
            'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'image_quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
            'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'image_source' => 'ai_background_deterministic_overlay',
            'image_path' => $finalPath,
            'pixel_gate' => 'PASS',
            'pixel_gate_version' => 'premium-abstract-editorial-v1',
            'pixel_topic_relevance' => (string) data_get($result, 'gate.semantic_relevance', 'STRONG'),
            'pixel_business_reality_risk' => (string) data_get($result, 'gate.business_reality_risk', 'LOW'),
            'pixel_premium_visual_quality' => (bool) data_get($result, 'gate.premium_visual_quality', false),
            'pixel_agency_delivery_quality' => (bool) data_get($result, 'gate.agency_delivery_quality', false),
            'pixel_customer_publishable' => (bool) data_get($result, 'gate.customer_publishable', false),
            'unique_visual_idea' => (string) ($concept['unique_visual_idea'] ?? ''),
            'representation_mode' => 'PREMIUM_BRANDED_EDITORIAL',
            'customer_override' => false,
            'prepared_at' => now()->toDateTimeString(),
        ]);
        $manager['image'] = $imageMeta;
        $metadata['manager'] = $manager;
        $record = [
            'step' => self::STEP,
            'marker' => self::MARKER,
            'post_id' => (int) $post->id,
            'accepted' => true,
            'status' => 'accepted',
            'previous_image_path' => $previous,
            'previous_image_evidence_path' => $evidence,
            'background' => $result['background'] ?? null,
            'composite' => $composite,
            'final_image_path' => $finalPath,
            'motif_family' => (string) ($result['motif_family'] ?? ''),
            'concepts' => $result['concepts'] ?? [],
            'selected_concept' => $concept,
            'kernel' => $result['kernel'] ?? [],
            'truth_envelope' => $result['truth_envelope'] ?? [],
            'headline' => $headline,
            'gate' => $result['gate'] ?? null,
            'evaluation' => $result['evaluation'] ?? null,
            'evaluations' => $result['evaluations'] ?? [],
            'reason' => $result['reason'] ?? null,
            'prepared_at' => $result['prepared_at'] ?? now()->toISOString(),
        ];
        $metadata[self::STEP] = $record;
        $post->forceFill([
            'generated_image_path' => $finalPath,
            'post_image_url' => $finalUrl,
            'post_image_alt' => Str::limit((string) ($headline !== '' ? $headline : ($post->title ?: 'Google post image')), 255),
            'metadata' => $metadata,
        ])->save();

        return ['attached' => true, 'reason' => null, 'record' => $record];
    }

    private function preservePrevious(LocationSeoSuggestion $post, string $previousPath): string
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($previousPath)) {
            return 'missing:'.$previousPath;
        }
        $relative = self::EVIDENCE_DIR.'/post-'.$post->id.'-step20f-'.Str::uuid().'.png';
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
            'background' => $result['background']['path'] ?? null,
            'final_image' => $result['final_image_path'] ?? null,
            'images_generated' => $result['images_generated'] ?? 0,
            'attempts' => $result['attempts'] ?? 0,
            'motif_family' => $result['motif_family'] ?? null,
            'reason' => $reason,
        ];
    }
}
