<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;

/**
 * Step 29B.1 — resolve what visual guidance Greplio may honestly give.
 *
 * The resolver answers one question: does Greplio know of an asset this tenant
 * controls? Anything else is only a subject suggestion.
 *
 * - REUSABLE_ASSET      a customer upload/approval or a Greplio-generated image
 *                       for this tenant is actually linked to this idea.
 * - REFERENCE_ONLY      a relevant subject is visible on the verified Google
 *                       profile, but the reuse right is unknown.
 * - NO_VERIFIED_ASSET   the subject is generic or unverified: suggest a photo,
 *                       never claim one exists.
 *
 * Google profile photos, website images and provider payloads are never treated
 * as tenant-owned assets: ownership is not inferred from a URL or a domain.
 */
class ContentIdeaVisualGuidanceService
{
    /**
     * Evidence labels that mean the customer supplied the thinking themselves.
     *
     * @var array<int, string>
     */
    private const CUSTOMER_SUPPLIED_LABELS = [
        'Approved customer source',
        'Your own business information',
        'Your idea',
    ];

    /**
     * People may only appear in a published photo with their permission, so the
     * guidance mentions consent instead of assuming a staged photo exists.
     */
    private const PEOPLE_PATTERN = '/(dentist|hygienist|assistant|patient|doctor|staff|waiter|waitress|bartender|chef|couple|friends|group of|patrons|customers at)/i';

    public function resolve(ContentIdea $idea): ContentIdeaVisualGuidance
    {
        $description = trim((string) ($idea->suggested_visual ?? ''));

        if ($description === '') {
            $description = __('A real photo of this business.');
        }

        $reusable = $this->reusableAsset($idea);

        if ($reusable !== null) {
            return new ContentIdeaVisualGuidance(
                description: $description,
                assetState: ContentIdeaVisualGuidance::ASSET_REUSABLE,
                reusableAssetId: $reusable['id'],
                provenance: $reusable['provenance'],
                customerText: $this->customerText($description, __('You can use your existing photo for this.')),
            );
        }

        if ($this->hasExternalProfilePhotos($idea)) {
            return new ContentIdeaVisualGuidance(
                description: $description,
                assetState: ContentIdeaVisualGuidance::ASSET_REFERENCE_ONLY,
                reusableAssetId: null,
                provenance: ContentIdeaVisualGuidance::PROVENANCE_GOOGLE_PROFILE_PHOTO,
                customerText: $this->customerText($description, __('A real photo of your own would work well here.')),
            );
        }

        return new ContentIdeaVisualGuidance(
            description: $description,
            assetState: ContentIdeaVisualGuidance::ASSET_NONE,
            reusableAssetId: null,
            provenance: ContentIdeaVisualGuidance::PROVENANCE_NONE,
            customerText: $this->customerText($description, __('Use a real photo of your own if you have one, or take a quick one.')),
        );
    }

    private function customerText(string $description, string $advice): string
    {
        $text = $description.' '.$advice;

        if (preg_match(self::PEOPLE_PATTERN, $description) === 1) {
            $text .= ' '.__('If anyone appears in the photo, use it only with their permission.');
        }

        return $text;
    }

    /**
     * @return array{id: string, provenance: string}|null
     */
    private function reusableAsset(ContentIdea $idea): ?array
    {
        $prepared = $this->preparedPostAsset($idea);

        if ($prepared !== null) {
            return $prepared;
        }

        return $this->approvedSourceAsset($idea);
    }

    /**
     * An image attached to the post this idea already produced. The customer
     * uploaded it, or Greplio generated it for this tenant.
     *
     * @return array{id: string, provenance: string}|null
     */
    private function preparedPostAsset(ContentIdea $idea): ?array
    {
        $postId = (int) ($idea->prepared_as_post_id ?? 0);

        if ($postId <= 0) {
            return null;
        }

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->whereKey($postId)
            ->first();

        if ($post === null) {
            return null;
        }

        $upload = $post->getMedia('post_image')->first();

        if ($upload !== null) {
            return [
                'id' => 'post:'.$post->getKey().':media:'.$upload->getKey(),
                'provenance' => ContentIdeaVisualGuidance::PROVENANCE_CUSTOMER_UPLOAD,
            ];
        }

        if (filled($post->generated_image_path)) {
            return [
                'id' => 'post:'.$post->getKey().':greplio-generated',
                'provenance' => ContentIdeaVisualGuidance::PROVENANCE_GREPLIO_GENERATED,
            ];
        }

        return null;
    }

    /**
     * The customer's own approved content source for this location, when this
     * idea is built on it and the source carries their uploaded photos.
     *
     * @return array{id: string, provenance: string}|null
     */
    private function approvedSourceAsset(ContentIdea $idea): ?array
    {
        if (array_intersect($this->evidenceLabels($idea), self::CUSTOMER_SUPPLIED_LABELS) === []) {
            return null;
        }

        $source = LocationContentIdea::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->where('status', LocationContentIdea::STATUS_AVAILABLE)
            ->latest('id')
            ->get()
            ->first(fn (LocationContentIdea $candidate): bool => $candidate->getMedia('idea_photos')->isNotEmpty());

        $photo = $source?->getMedia('idea_photos')->first();

        if ($source === null || $photo === null) {
            return null;
        }

        return [
            'id' => 'source:'.$source->getKey().':media:'.$photo->getKey(),
            'provenance' => ContentIdeaVisualGuidance::PROVENANCE_CUSTOMER_APPROVED,
        ];
    }

    /**
     * Verified Google profile photos only mean the subject exists. They are
     * external imagery with unknown reuse rights, so they never become a
     * reusable asset — a street-view thumbnail least of all.
     */
    private function hasExternalProfilePhotos(ContentIdea $idea): bool
    {
        $snapshot = $this->latestProfile((int) $idea->tenant_id, (int) $idea->location_id);

        if ($snapshot === null) {
            return false;
        }

        $raw = (array) ($snapshot->raw_payload ?? []);
        $total = (int) ($raw['total_photos'] ?? 0);
        $mainImage = trim((string) ($raw['main_image'] ?? ''));

        if ($total < 1 || $mainImage === '') {
            return false;
        }

        return ! str_contains($mainImage, 'streetviewpixels');
    }

    /**
     * @return array<int, string>
     */
    public function evidenceLabels(ContentIdea $idea): array
    {
        $labels = [];

        foreach ((array) ($idea->evidence_basis ?? []) as $entry) {
            $label = is_array($entry)
                ? trim((string) ($entry['label'] ?? ''))
                : trim((string) $entry);

            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * The verified profile photo count, for the forensic summary only.
     *
     * @return array{profile_photos: int, street_view_only: bool}
     */
    public function externalPhotoProfile(int $tenantId, int $locationId): array
    {
        $snapshot = $this->latestProfile($tenantId, $locationId);
        $raw = (array) ($snapshot?->raw_payload ?? []);
        $mainImage = trim((string) ($raw['main_image'] ?? ''));

        return [
            'profile_photos' => (int) ($raw['total_photos'] ?? 0),
            'street_view_only' => $mainImage !== '' && str_contains($mainImage, 'streetviewpixels'),
        ];
    }

    private function latestProfile(int $tenantId, int $locationId): ?BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->latest('synced_at')
            ->first();
    }
}
