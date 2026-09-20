<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;

/**
 * Step 29B — honest visual guidance for a content idea.
 *
 * The strategist describes a subject, not an image-generation prompt. Greplio
 * may only say "use a photo you already have" when the verified Google profile
 * really carries usable photos: a street-view thumbnail of the address, or an
 * empty profile, is not a photo library.
 */
class ContentIdeaVisualGuidanceService
{
    /**
     * A verified profile needs this many photos before Greplio treats it as an
     * existing photo library the customer can reuse.
     */
    private const REAL_PHOTO_LIBRARY_MINIMUM = 3;

    /**
     * @return array{text: string, real_asset: bool}
     */
    public function for(ContentIdea $idea): array
    {
        $guidance = trim((string) ($idea->suggested_visual ?? ''));
        $realAsset = $this->hasVerifiedPhotos((int) $idea->tenant_id, (int) $idea->location_id);

        if ($guidance === '') {
            return [
                'text' => $realAsset
                    ? __('Use one of the photos already on your Google profile.')
                    : __('A real photo of this business, if you have one.'),
                'real_asset' => $realAsset,
            ];
        }

        return [
            'text' => $realAsset
                ? __(':visual You can reuse a photo you already have.', ['visual' => $guidance])
                : __(':visual A real photo of your own works best here — use one if you have it.', ['visual' => $guidance]),
            'real_asset' => $realAsset,
        ];
    }

    /**
     * Verified, non-street-view photos on the latest Google profile snapshot.
     */
    public function hasVerifiedPhotos(int $tenantId, int $locationId): bool
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->latest('synced_at')
            ->first();

        if ($snapshot === null) {
            return false;
        }

        $raw = (array) ($snapshot->raw_payload ?? []);
        $total = (int) ($raw['total_photos'] ?? 0);
        $mainImage = trim((string) ($raw['main_image'] ?? ''));

        if ($total < self::REAL_PHOTO_LIBRARY_MINIMUM || $mainImage === '') {
            return false;
        }

        /* A street-view thumbnail of the address is not the business's own photo. */
        return ! str_contains($mainImage, 'streetviewpixels');
    }
}
