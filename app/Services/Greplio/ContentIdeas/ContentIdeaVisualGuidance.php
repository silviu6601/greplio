<?php

namespace App\Services\Greplio\ContentIdeas;

/**
 * Step 29B.1 — the visual half of a content idea, with honest asset truth.
 *
 * A photo that merely appears on a Google Business Profile is not proof that
 * the business owns it or may reuse it. Only a tenant-controlled asset may be
 * offered as an existing image; everything else may, at most, describe the
 * subject the customer could photograph.
 *
 * The technical names below are internal/audit vocabulary. The customer only
 * ever sees "customer_text".
 */
class ContentIdeaVisualGuidance
{
    /** The tenant controls the asset (uploaded, approved or Greplio-generated for them). */
    public const ASSET_REUSABLE = 'REUSABLE_ASSET';

    /** A relevant subject exists, but Greplio has no verified reuse right. */
    public const ASSET_REFERENCE_ONLY = 'REFERENCE_ONLY';

    /** No business-specific asset is needed or verified: the subject is generic. */
    public const ASSET_NONE = 'NO_VERIFIED_ASSET';

    /* Internal provenance vocabulary. */
    public const PROVENANCE_CUSTOMER_UPLOAD = 'customer_upload';

    public const PROVENANCE_CUSTOMER_APPROVED = 'customer_approved';

    public const PROVENANCE_GREPLIO_GENERATED = 'greplio_generated';

    public const PROVENANCE_GOOGLE_PROFILE_PHOTO = 'google_profile_photo_external';

    public const PROVENANCE_NONE = 'none';

    public function __construct(
        public readonly string $description,
        public readonly string $assetState,
        public readonly ?string $reusableAssetId,
        public readonly string $provenance,
        public readonly string $customerText,
    ) {}

    public function isReusable(): bool
    {
        return $this->assetState === self::ASSET_REUSABLE;
    }

    /**
     * The contract carried to platform writers and to the forensic artifact.
     * The customer UI never renders these keys.
     *
     * @return array{visual_description: string, visual_asset_state: string, reusable_asset_id: string|null, visual_provenance: string}
     */
    public function toArray(): array
    {
        return [
            'visual_description' => $this->description,
            'visual_asset_state' => $this->assetState,
            'reusable_asset_id' => $this->reusableAssetId,
            'visual_provenance' => $this->provenance,
        ];
    }
}
