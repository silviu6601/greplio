<?php

namespace App\Services\Greplio;

use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Step 20C — deterministic real-media selection before any AI fallback.
 *
 * Priority: explicit customer choice > relevant approved location media >
 * relevant approved shared business media > AI fallback > no image.
 * Selection is relevance + scope based; it never simply takes the newest file.
 */
class GooglePostImageSelectionService
{
    public function __construct(
        private readonly GoogleMediaLibraryService $mediaLibrary,
    ) {}

    /**
     * @return array{source: string, media: ?Media, reason: string}
     */
    public function selectForPost(LocationSeoSuggestion $post, Tenant $tenant): array
    {
        /** @var Location|null $location */
        $location = $post->location;
        if ($location === null || (int) $location->tenant_id !== (int) $tenant->id) {
            return ['source' => 'none', 'media' => null, 'reason' => 'location_unavailable'];
        }

        $text = (string) ($post->suggested_post_text ?: $post->title ?: '');

        $locationCandidates = $this->mediaLibrary->approvedFor($tenant, $post->location)
            ->filter(fn (Media $media): bool => $media->model_type === Location::class);
        $best = $this->bestMatch($locationCandidates, $text);
        if ($best !== null) {
            return ['source' => 'location_media', 'media' => $best, 'reason' => 'relevant_location_media'];
        }

        $businessCandidates = $this->mediaLibrary->approvedFor($tenant)
            ->filter(fn (Media $media): bool => $media->model_type === BrandVoiceSetting::class);
        $best = $this->bestMatch($businessCandidates, $text);
        if ($best !== null) {
            return ['source' => 'business_media', 'media' => $best, 'reason' => 'relevant_business_media'];
        }

        return ['source' => 'none', 'media' => null, 'reason' => 'no_relevant_approved_media'];
    }

    /**
     * @param  Collection<int, Media>  $candidates
     */
    private function bestMatch($candidates, string $text): ?Media
    {
        $best = null;
        $bestScore = 0;

        foreach ($candidates as $media) {
            $score = $this->mediaLibrary->relevanceScore($media, $text);
            if ($score > $bestScore) {
                $best = $media;
                $bestScore = $score;
            }
        }

        return $bestScore > 0 ? $best : null;
    }
}
