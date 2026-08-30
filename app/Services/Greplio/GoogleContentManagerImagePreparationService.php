<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

        $direction = $this->visualDirection($post);
        $candidate = $this->candidateFor($post);

        try {
            $image = $this->imageGenerator->generate($post, $direction);
        } catch (Throwable $exception) {
            $this->logFailure($post, 'image_provider', $exception->getMessage());

            return $this->result('failed', $post, 'image_provider');
        }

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
            $manager['image'] = [
                'manager_step' => 'content_image',
                'post_id' => (int) $post->id,
                'candidate_type' => (string) ($candidate?->suggestion_type ?? $post->suggestion_type),
                'candidate_id' => (int) $post->post_source_record_id,
                'image_prompt_version' => self::IMAGE_PROMPT_VERSION,
                'image_provider' => 'openai',
                'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-1'),
                'image_size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
                'image_path' => $image['path'],
                'image_prompt_summary' => Str::limit($direction, 220),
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
            'model' => config('services.greplio.google_post_image_model', 'gpt-image-1'),
            'size' => config('services.greplio.google_post_image_size', '1024x1024'),
            'image_path' => $image['path'],
        ]);

        return $this->result('prepared', $post, null, $image);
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
        $direction = $eligibility['eligible'] ? $this->visualDirection($post) : null;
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
            'expected_calls' => $eligibility['eligible'] ? 1 : 0,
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

    private function visualDirection(LocationSeoSuggestion $post): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $post->tenant_id)
            ->where('location_id', $post->location_id)
            ->latest('synced_at')
            ->first();

        $category = mb_strtolower((string) ($snapshot?->primary_category ?: ($snapshot?->additional_categories[0] ?? '')));
        $text = mb_strtolower((string) $post->suggested_post_text);
        /** @var Location|null $location */
        $location = $post->location;
        $city = (string) ($location?->city ?? '');

        if (str_contains($text, 'rooftop') || str_contains($text, 'skyline') || str_contains($text, 'city lights') || str_contains($category, 'rooftop')) {
            $direction = 'upscale rooftop-evening editorial concept evoking city lights at dusk, rooftop lounge hospitality and a cocktail-glass atmosphere; atmospheric and tasteful, never a documentary photo of a specific venue';
        } elseif (
            str_contains($text, 'feedback')
            || str_contains($text, 'review')
            || str_contains($text, 'păreri')
            || str_contains($text, 'experiență')
            || str_contains($text, 'opinie')
        ) {
            $direction = 'warm hospitality concept: a softly lit table with elegant tableware and a small blank note card, evoking genuine customer feedback and a welcoming atmosphere; no readable text, no faces';
        } elseif (str_contains($category, 'clinic') || str_contains($category, 'dental') || str_contains($category, 'medical')) {
            $direction = 'clean, professional, reassuring healthcare concept without clinical detail; no patients, no medical claims, no before/after imagery';
        } else {
            $direction = 'professional, category-appropriate atmospheric concept with warm natural light';
        }

        if ($city !== '' && ! str_contains($direction, $city)) {
            $direction .= ", tastefully evoking {$city}";
        }

        return $direction;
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
