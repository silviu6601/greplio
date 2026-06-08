<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\Location;
use App\Models\ReviewRequestAsset;

class ReviewRequestReviewLinkResolver
{
    /**
     * @return array{url: ?string, source: ?string, warning: ?string, error: ?string}
     */
    public function resolveForLocation(Location $location, ?ReviewRequestAsset $asset = null, ?string $manualOverride = null): array
    {
        if (filled($manualOverride)) {
            if (! filter_var($manualOverride, FILTER_VALIDATE_URL)) {
                return $this->error('Advanced review link override must be a valid URL.');
            }

            return $this->success((string) $manualOverride, 'manual_override');
        }

        if ($asset !== null) {
            if ($asset->tenant_id !== $location->tenant_id || $asset->location_id !== $location->id) {
                return $this->error('The selected review request asset is not available for this location.');
            }

            if (filled($asset->review_link)) {
                return $this->success((string) $asset->review_link, 'asset');
            }
        }

        $defaultAsset = $location->reviewRequestAssets()
            ->where('status', ReviewRequestAssetStatus::ACTIVE)
            ->where('is_default', true)
            ->whereNotNull('review_link')
            ->latest('id')
            ->first();

        if ($defaultAsset !== null && filled($defaultAsset->review_link)) {
            return $this->success((string) $defaultAsset->review_link, 'asset');
        }

        $locationReviewUrl = $this->locationReviewUrl($location);

        if (filled($locationReviewUrl)) {
            return $this->success($locationReviewUrl, 'location');
        }

        return [
            'url' => null,
            'source' => null,
            'warning' => 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.',
            'error' => 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.',
        ];
    }

    private function locationReviewUrl(Location $location): ?string
    {
        foreach (['google_review_url', 'review_url', 'google_maps_url'] as $field) {
            if (isset($location->{$field}) && filled($location->{$field})) {
                return (string) $location->{$field};
            }
        }

        return null;
    }

    /**
     * @return array{url: string, source: string, warning: null, error: null}
     */
    private function success(string $url, string $source): array
    {
        return [
            'url' => $url,
            'source' => $source,
            'warning' => null,
            'error' => null,
        ];
    }

    /**
     * @return array{url: null, source: null, warning: string, error: string}
     */
    private function error(string $message): array
    {
        return [
            'url' => null,
            'source' => null,
            'warning' => $message,
            'error' => $message,
        ];
    }
}
