<?php

namespace App\Services\Greplio;

use App\Constants\GreplioVisual;
use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Step 3C.1 — controlled Google post IMAGE preparation.
 *
 * Operates on EXISTING manager-prepared posts (not on content decisions):
 * prepared_by = greplio_content_manager, publish_status = draft, post text
 * exists, no valid image attached, source/candidate provenance exists, active
 * location. Reuses the EXISTING proven OpenAI image pipeline
 * (GooglePostImageGenerator) — this service never touches OpenAI transport,
 * never calls DeepSeek, never uploads to Bundle, never publishes, and never
 * schedules recurring work.
 *
 * Visual truthfulness: generated images are editorial/conceptual marketing
 * artwork, never documentary photos of the real business. No exact
 * storefront/interior/terrace/skyline reproduction, no real staff/customers,
 * no names, quotes, prices, hours, logos, or readable text.
 */
class GoogleContentManagerImagePreparationService
{
    public const PREPARED_BY = 'greplio_content_manager';

    public const IMAGE_PROMPT_VERSION = 'content-manager-image-v1';

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly GooglePostImageGenerator $imageGenerator,
        private readonly GoogleContentManagerVisualServices $visualServices,
        private readonly GooglePostImageSelectionService $selectionService,
        private readonly GoogleMediaLibraryService $mediaLibrary,
        private readonly VerifiedGooglePostImageService $verifiedImageService,
    ) {}

    /**
     * Prepare one image for an existing manager-prepared post.
     *
     * @return array<string, mixed>
     */
    public function prepareImageForPost(LocationSeoSuggestion $post): array
    {
        $eligibility = $this->eligibility($post);
        if (! $eligibility['eligible']) {
            return $this->result('blocked', $post, $eligibility['reason']);
        }

        $candidate = $this->candidateFor($post);
        $tenant = Tenant::query()->find($post->tenant_id);
        if ($tenant === null) {
            return $this->result('blocked', $post, 'tenant_missing');
        }

        $selected = $this->selectionService->selectForPost($post, $tenant);
        if ($selected['media'] !== null) {
            return $this->attachRealMedia($post, $selected['media'], $selected['source'], $tenant);
        }

        $profile = $this->visualServices->businessProfile($tenant);
        if (in_array($profile['ai_image_policy'], [GreplioVisual::AI_POLICY_NO_AI, GreplioVisual::AI_POLICY_NO_IMAGES], true)) {
            return $this->result('skipped', $post, 'ai_image_disabled_no_image');
        }

        $verified = $this->verifiedImageService->prepare($post);
        if ($verified['status'] !== 'ready' || ! isset($verified['image'])) {
            $reason = (string) ($verified['reason'] ?? 'verified_image_failed');
            $this->logFailure($post, $verified['status'] === 'rejected' ? 'pixel_reality_rejected' : 'image_provider', $reason);

            return $this->result('failed', $post, $verified['status'] === 'rejected' ? 'pixel_reality_rejected' : 'image_provider');
        }
        $image = $verified['image'];

        // Race-safety recheck immediately before persistence: if an image
        // appeared while generating, do not attach another one.
        $recheck = $this->eligibility($post);
        if (! $recheck['eligible']) {
            Storage::disk('public')->delete($image['path']);

            return $this->result('skipped', $post, $recheck['reason']);
        }

        try {
            $post->forceFill([
                'generated_image_path' => $image['path'],
                'post_image_url' => $image['url'],
                'post_image_alt' => Str::limit((string) ($post->title ?: 'Google post image'), 255),
            ]);
            $metadata = is_array($post->metadata) ? $post->metadata : [];
            $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
            $imageContext = $this->visualServices->contextFor($post, $tenant);
            $manager['image'] = [
                'manager_step' => 'content_image',
                'post_id' => (int) $post->id,
                'candidate_type' => (string) ($candidate?->suggestion_type ?? $post->suggestion_type),
                'candidate_id' => (int) $post->post_source_record_id,
                'image_prompt_version' => self::IMAGE_PROMPT_VERSION,
                'image_context_fingerprint' => $imageContext['fingerprint'],
                'image_context_status' => 'CURRENT',
                'visual_archetype' => (string) ($imageContext['visual_archetype'] ?? ''),
                'visual_variant' => (string) ($imageContext['visual_variant'] ?? ''),
                'season' => (string) ($imageContext['season'] ?? ''),
                'image_provider' => 'openai',
                'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
                'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
                'image_source' => 'ai_generated',
                'image_path' => $image['path'],
                'image_prompt_summary' => Str::limit((string) ($image['prompt'] ?? ''), 220),
                'generic_visual_mode' => (string) ($verified['visual_mode'] ?? ''),
                'pixel_gate' => 'PASS',
                'pixel_attempts' => (int) ($verified['attempts'] ?? 1),
                'pixel_topic_relevance' => (string) ($verified['topic_relevance'] ?? 'STRONG'),
                'pixel_business_reality_risk' => (string) ($verified['business_reality_risk'] ?? 'LOW'),
                'prepared_at' => now()->toDateTimeString(),
            ];
            $metadata['manager'] = $manager;
            $post->forceFill(['metadata' => $metadata]);
            $post->save();
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($image['path']);
            $this->logFailure($post, 'persistence', $exception->getMessage());

            return $this->result('failed', $post, 'persistence');
        }

        Log::info('greplio.content_manager.image_prepared', [
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => (int) $post->id,
            'candidate_id' => (int) $post->post_source_record_id,
            'provider' => 'openai',
            'model' => config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'size' => config('services.greplio.google_post_image_size', '1024x1024'),
            'image_path' => $image['path'],
        ]);

        return $this->result('prepared', $post, null, $image);
    }

    /**
     * @return array<string, mixed>
     */
    private function attachRealMedia(LocationSeoSuggestion $post, Media $media, string $source, Tenant $tenant): array
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $manager['image'] = [
            'manager_step' => 'content_image',
            'post_id' => (int) $post->id,
            'image_source' => $source,
            'media_id' => (int) $media->id,
            'media_category' => (string) $media->getCustomProperty('category'),
            'provenance' => (string) $media->getCustomProperty('provenance'),
            'image_context_fingerprint' => $this->visualServices->contextFor($post, $tenant)['fingerprint'],
            'image_context_status' => 'CURRENT',
            'prepared_at' => now()->toDateTimeString(),
        ];
        $metadata['manager'] = $manager;

        $post->forceFill([
            'post_image_url' => $media->getUrl(),
            'post_image_alt' => Str::limit((string) ($media->getCustomProperty('alt') ?: ($post->title ?: 'Greplio image')), 255),
            'metadata' => $metadata,
        ]);
        $post->save();

        Log::info('greplio.content_manager.real_media_selected', [
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => (int) $post->id,
            'media_id' => (int) $media->id,
            'source' => $source,
        ]);

        return $this->result('prepared', $post, null, [
            'path' => null,
            'url' => $media->getUrl(),
            'prompt' => null,
        ]);
    }

    /**
     * @param  array<int, int>  $postIds
     * @return array<string, mixed>
     */
    public function prepareImagesForPosts(Tenant $tenant, array $postIds, int $limit = 2, bool $dryRun = false): array
    {
        $posts = $this->eligiblePosts($tenant, $postIds)->take(max(1, $limit))->values();

        $results = [];
        $counts = [
            self::STATUS_PREPARED => 0,
            self::STATUS_SKIPPED => 0,
            self::STATUS_BLOCKED => 0,
            self::STATUS_FAILED => 0,
        ];

        foreach ($posts as $post) {
            $preflight = $this->preflight($post);
            if ($dryRun) {
                $preflight['status_label'] = 'would_prepare';
                $results[] = $preflight;
                $counts[self::STATUS_PREPARED]++;

                continue;
            }

            $result = $this->prepareImageForPost($post);
            $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            $results[] = $result;
        }

        return [
            'eligible' => $posts->count(),
            'counts' => $counts,
            'results' => $results,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preflight(LocationSeoSuggestion $post): array
    {
        $eligibility = $this->eligibility($post);
        $direction = $eligibility['eligible'] ? app(GenericVisualIntentService::class)->prompt($post) : null;
        $tenant = Tenant::query()->find($post->tenant_id);
        $selected = $tenant !== null ? $this->selectionService->selectForPost($post, $tenant) : ['source' => 'none', 'media' => null];
        $profile = $tenant !== null ? $this->visualServices->businessProfile($tenant) : ['ai_image_policy' => 'ai_allowed'];
        $expectedCalls = $eligibility['eligible'] && $selected['media'] === null
            && ! in_array($profile['ai_image_policy'], [GreplioVisual::AI_POLICY_NO_AI, GreplioVisual::AI_POLICY_NO_IMAGES], true)
            ? 1
            : 0;
        /** @var Location|null $location */
        $location = $post->location;

        return [
            'status' => $eligibility['eligible'] ? 'eligible' : 'not_eligible',
            'status_label' => 'preflight',
            'post_id' => (int) $post->id,
            'location_name' => (string) ($location?->name ?? ''),
            'text' => Str::limit((string) $post->suggested_post_text, 160),
            'candidate_id' => (int) $post->post_source_record_id,
            'current_image' => $this->hasImage($post) ? 'yes' : 'none',
            'safe_visual_direction' => $direction,
            'image_prompt_summary' => $direction !== null ? Str::limit($direction, 220) : null,
            'expected_calls' => $expectedCalls,
            'real_media_source' => $selected['media'] !== null ? $selected['source'] : null,
            'reason' => $eligibility['eligible'] ? null : $eligibility['reason'],
        ];
    }

    /**
     * @param  array<int, int>  $postIds
     * @return Collection<int, LocationSeoSuggestion>
     */
    private function eligiblePosts(Tenant $tenant, array $postIds): Collection
    {
        $posts = LocationSeoSuggestion::query()
            ->with('location')
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $postIds)
            ->orderBy('id')
            ->get();

        return $posts
            ->filter(fn (LocationSeoSuggestion $post): bool => $this->eligibility($post)['eligible'])
            ->values();
    }

    /**
     * @return array{eligible: bool, reason: ?string}
     */
    private function eligibility(LocationSeoSuggestion $post): array
    {
        $manager = is_array($post->metadata['manager'] ?? null) ? $post->metadata['manager'] : [];

        if (($manager['prepared_by'] ?? null) !== self::PREPARED_BY) {
            return ['eligible' => false, 'reason' => 'not_manager_prepared'];
        }

        if ($post->publish_status !== BundleGooglePostPublisher::STATUS_DRAFT) {
            return ['eligible' => false, 'reason' => 'status_not_draft'];
        }

        if (blank($post->suggested_post_text)) {
            return ['eligible' => false, 'reason' => 'no_post_text'];
        }

        if ($this->hasImage($post)) {
            return ['eligible' => false, 'reason' => 'image_already_exists'];
        }

        if (blank($post->post_source_record_id)) {
            return ['eligible' => false, 'reason' => 'missing_provenance'];
        }

        if ($post->location === null || $post->location->status !== LocationStatus::ACTIVE) {
            return ['eligible' => false, 'reason' => 'location_not_active'];
        }

        return ['eligible' => true, 'reason' => null];
    }

    private function hasImage(LocationSeoSuggestion $post): bool
    {
        return $post->getMedia('post_image')->count() > 0
            || filled($post->generated_image_path)
            || filled($post->post_image_url)
            || filled($post->post_image_path);
    }

    private function candidateFor(LocationSeoSuggestion $post): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->find((int) $post->post_source_record_id);
    }

    /**
     * @param  array<string, mixed>|null  $image
     * @return array<string, mixed>
     */
    private function result(string $status, LocationSeoSuggestion $post, ?string $reason, ?array $image = null): array
    {
        /** @var Location|null $location */
        $location = $post->location;

        return [
            'status' => $status,
            'status_label' => $status,
            'post_id' => (int) $post->id,
            'location_name' => (string) ($location?->name ?? ''),
            'reason' => $reason,
            'candidate_id' => (int) $post->post_source_record_id,
            'image_path' => $image['path'] ?? null,
            'image_url' => $image['url'] ?? null,
            'image_prompt_summary' => $image === null ? null : Str::limit((string) $image['prompt'], 220),
            'has_image' => $this->hasImage($post),
        ];
    }

    private function logFailure(LocationSeoSuggestion $post, string $reason, string $detail): void
    {
        Log::warning('greplio.content_manager.image_preparation_failed', [
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => (int) $post->id,
            'reason' => $reason,
            'detail' => Str::limit($detail, 300),
        ]);
    }
}
