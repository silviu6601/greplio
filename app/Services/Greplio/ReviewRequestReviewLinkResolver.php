<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReviewRequestAsset;

class ReviewRequestReviewLinkResolver
{
    /**
     * @return array{url: ?string, source: ?string, source_label: ?string, is_direct_review_link: bool, warning: ?string, error: ?string}
     */
    public function resolveForLocation(Location $location, ?ReviewRequestAsset $asset = null, ?string $manualOverride = null): array
    {
        return $this->resolveBestGoogleReviewUrl($location, $asset, $manualOverride);
    }

    /**
     * @return array{url: ?string, source: ?string, source_label: ?string, is_direct_review_link: bool, warning: ?string, error: ?string}
     */
    public function resolveBestGoogleReviewUrl(Location $location, ?ReviewRequestAsset $asset = null, ?string $manualOverride = null): array
    {
        $assetPlaceId = null;

        if (filled($manualOverride)) {
            if (! filter_var($manualOverride, FILTER_VALIDATE_URL)) {
                return $this->error('Advanced review link override must be a valid URL.');
            }

            return $this->success((string) $manualOverride, 'manual_override', 'Manual review link', false);
        }

        if ($asset !== null) {
            if ($asset->tenant_id !== $location->tenant_id || $asset->location_id !== $location->id) {
                return $this->error('The selected review request asset is not available for this location.');
            }

            if (filled($asset->review_link)) {
                return $this->success((string) $asset->review_link, 'asset', $this->labelForUrl((string) $asset->review_link), $this->isDirectReviewUrl((string) $asset->review_link));
            }

            $assetShareLink = $this->metadataReviewUrl($asset->metadata);
            if ($assetShareLink !== null) {
                return $this->success($assetShareLink, 'asset_share_link', $this->labelForUrl($assetShareLink), $this->isDirectReviewUrl($assetShareLink));
            }

            $assetPlaceId = $this->placeId(data_get($asset->metadata, 'place_id'));
        }

        $defaultAsset = $location->reviewRequestAssets()
            ->where('status', ReviewRequestAssetStatus::ACTIVE)
            ->where('is_default', true)
            ->whereNotNull('review_link')
            ->latest('id')
            ->first();

        if ($defaultAsset !== null && filled($defaultAsset->review_link)) {
            return $this->success((string) $defaultAsset->review_link, 'asset', $this->labelForUrl((string) $defaultAsset->review_link), $this->isDirectReviewUrl((string) $defaultAsset->review_link));
        }

        $locationReviewUrl = $this->locationReviewUrl($location);

        if (filled($locationReviewUrl)) {
            return $this->success($locationReviewUrl, 'location', $this->labelForUrl($locationReviewUrl), $this->isDirectReviewUrl($locationReviewUrl));
        }

        // Check ExternalLocationIdentity place_id BEFORE CID checks so we get a direct writereview URL
        $identityByPlace = $location->externalLocationIdentities()
            ->where(function ($query): void {
                $query->whereNotNull('place_id')
                    ->orWhere('external_id_type', 'place_id');
            })
            ->latest('id')
            ->first();
        $identityPlaceId = $this->placeId($identityByPlace?->place_id)
            ?? $this->placeId($identityByPlace?->external_id_type === 'place_id' ? $identityByPlace?->external_id_value : null)
            ?? $this->placeId(data_get($identityByPlace?->metadata, 'place_id'));

        if ($identityPlaceId !== null) {
            return $this->success(
                $this->writeReviewUrl($identityPlaceId),
                'identity_place_id',
                __('Auto-populated from Google Place ID. You can overwrite it.'),
                true,
            );
        }

        $locationCid = $this->cid($location->cid ?? null) ?? $this->cidFromUrl((string) ($location->google_maps_url ?? ''));
        if ($locationCid !== null) {
            return $this->success(
                $this->mapsCidUrl($locationCid),
                'location_cid',
                __('Auto-populated from Google CID. Please verify it opens the review form. You can overwrite it.'),
                false,
            );
        }

        if (isset($location->google_maps_url) && filled($location->google_maps_url)) {
            return $this->success(
                (string) $location->google_maps_url,
                'location_maps_url',
                __('Auto-populated from Google Maps link. Please verify it opens the review form. You can overwrite it.'),
                false,
            );
        }

        if ($assetPlaceId !== null) {
            return $this->success(
                $this->writeReviewUrl($assetPlaceId),
                'asset_place_id',
                __('Auto-populated from Google Place ID. You can overwrite it.'),
                true,
            );
        }

        $locationPlaceId = $this->placeId($location->google_place_id ?? null);
        if ($locationPlaceId !== null) {
            return $this->success(
                $this->writeReviewUrl($locationPlaceId),
                'location_place_id',
                __('Auto-populated from Google Place ID. You can overwrite it.'),
                true,
            );
        }

        $identityWithCid = $location->externalLocationIdentities()
            ->where(function ($query): void {
                $query->whereNotNull('cid')
                    ->orWhere('external_id_type', 'cid');
            })
            ->latest('id')
            ->first();
        $identityCid = $this->cid($identityWithCid?->cid)
            ?? $this->cid($identityWithCid?->external_id_type === 'cid' ? $identityWithCid?->external_id_value : null)
            ?? $this->cid(data_get($identityWithCid?->metadata, 'cid'));

        if ($identityCid !== null) {
            return $this->success(
                $this->mapsCidUrl($identityCid),
                'identity_cid',
                __('Auto-populated from Google CID. Please verify it opens the review form. You can overwrite it.'),
                false,
            );
        }

        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->latest('id')
            ->first();
        $snapshotPlaceId = $this->placeId(data_get($snapshot?->raw_payload, 'place_id'))
            ?? $this->placeId(data_get($snapshot?->raw_payload, 'result.place_id'))
            ?? $this->placeId(data_get($snapshot?->raw_payload, 'items.0.place_id'));

        if ($snapshotPlaceId !== null) {
            return $this->success(
                $this->writeReviewUrl($snapshotPlaceId),
                'snapshot_place_id',
                __('Auto-populated from Google Place ID. You can overwrite it.'),
                true,
            );
        }

        $snapshotCid = $this->cid(data_get($snapshot?->raw_payload, 'cid'))
            ?? $this->cid(data_get($snapshot?->raw_payload, 'result.cid'))
            ?? $this->cid(data_get($snapshot?->raw_payload, 'items.0.cid'));

        if ($snapshotCid !== null) {
            return $this->success(
                $this->mapsCidUrl($snapshotCid),
                'snapshot_cid',
                __('Auto-populated from Google CID. Please verify it opens the review form. You can overwrite it.'),
                false,
            );
        }

        return [
            'url' => null,
            'source' => null,
            'source_label' => null,
            'is_direct_review_link' => false,
            'warning' => 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.',
            'error' => 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.',
        ];
    }

    private function locationReviewUrl(Location $location): ?string
    {
        foreach (['google_review_url', 'review_url'] as $field) {
            if (isset($location->{$field}) && filled($location->{$field})) {
                return (string) $location->{$field};
            }
        }

        return null;
    }

    private function metadataReviewUrl(mixed $metadata): ?string
    {
        foreach (['google_review_url', 'review_url', 'review_link', 'share_url', 'google_share_url'] as $key) {
            $url = data_get($metadata, $key);

            if (filled($url) && filter_var($url, FILTER_VALIDATE_URL)) {
                return (string) $url;
            }
        }

        return null;
    }

    /**
     * @return array{url: string, source: string, source_label: string, is_direct_review_link: bool, warning: null, error: null}
     */
    private function success(string $url, string $source, string $sourceLabel, bool $isDirectReviewLink): array
    {
        return [
            'url' => $url,
            'source' => $source,
            'source_label' => $sourceLabel,
            'is_direct_review_link' => $isDirectReviewLink,
            'warning' => null,
            'error' => null,
        ];
    }

    /**
     * @return array{url: null, source: null, source_label: null, is_direct_review_link: false, warning: string, error: string}
     */
    private function error(string $message): array
    {
        return [
            'url' => null,
            'source' => null,
            'source_label' => null,
            'is_direct_review_link' => false,
            'warning' => $message,
            'error' => $message,
        ];
    }

    private function writeReviewUrl(string $placeId): string
    {
        return 'https://search.google.com/local/writereview?placeid='.$placeId;
    }

    private function mapsCidUrl(string $cid): string
    {
        return 'https://maps.google.com/?cid='.$cid;
    }

    private function placeId(mixed $placeId): ?string
    {
        $placeId = trim((string) $placeId);

        return $placeId === '' ? null : $placeId;
    }

    private function cid(mixed $cid): ?string
    {
        $cid = trim((string) $cid);

        return preg_match('/^[1-9][0-9]{9,24}$/', $cid) === 1 ? $cid : null;
    }

    private function cidFromUrl(string $url): ?string
    {
        if (preg_match('/[?&]cid=([0-9]{10,25})(?:&|$)/', $url, $matches) === 1) {
            return $this->cid($matches[1]);
        }

        return null;
    }

    private function labelForUrl(string $url): string
    {
        if ($this->isDirectReviewUrl($url)) {
            return __('Auto-populated from Google Place ID. You can overwrite it.');
        }

        return str_contains($url, 'maps.google.com') || str_contains($url, 'google.com/maps')
            ? __('Auto-populated from Google Maps link. You can overwrite it.')
            : __('Auto-populated from Google review link. You can overwrite it.');
    }

    private function isDirectReviewUrl(string $url): bool
    {
        return str_contains($url, 'search.google.com/local/writereview');
    }
}
