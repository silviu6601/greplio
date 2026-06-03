<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\Tenant;
use chillerlan\QRCode\QRCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReviewRequestAssetService
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function createForLocation(Tenant $tenant, Location $location, array $data): ReviewRequestAsset
    {
        $this->ensureLocationBelongsToTenant($tenant, $location);

        return DB::transaction(function () use ($tenant, $location, $data): ReviewRequestAsset {
            $data = $this->normalizeData($tenant, $location, $data);
            $this->deactivateExistingDefaultIfNeeded($data);

            return ReviewRequestAsset::query()->create($data);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function updateAsset(Tenant $tenant, ReviewRequestAsset $asset, array $data): ReviewRequestAsset
    {
        $asset->loadMissing('location');
        $this->ensureLocationBelongsToTenant($tenant, $asset->location);

        return DB::transaction(function () use ($tenant, $asset, $data): ReviewRequestAsset {
            $location = Location::query()->where('tenant_id', $tenant->id)->findOrFail($data['location_id'] ?? $asset->location_id);
            $data = $this->normalizeData($tenant, $location, array_merge($asset->only([
                'asset_type',
                'status',
                'is_default',
                'review_link',
                'custom_message',
            ]), $data));

            $this->deactivateExistingDefaultIfNeeded($data, $asset);
            $asset->update($data);

            return $asset->refresh();
        });
    }

    public function safeMessage(?string $message): string
    {
        if (! filled($message)) {
            return ReviewRequestAsset::SAFE_DEFAULT_MESSAGE;
        }

        $normalizedMessage = trim((string) $message);
        $lowerMessage = Str::lower($normalizedMessage);

        foreach ($this->unsafePhrases() as $unsafePhrase) {
            if (str_contains($lowerMessage, $unsafePhrase)) {
                return ReviewRequestAsset::SAFE_DEFAULT_MESSAGE;
            }
        }

        return $normalizedMessage;
    }

    public function qrPayload(string $reviewLink): string
    {
        return json_encode([
            'review_link' => $reviewLink,
            'svg_data_uri' => (new QRCode)->render($reviewLink),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalizeData(Tenant $tenant, Location $location, array $data): array
    {
        $reviewLink = trim((string) ($data['review_link'] ?? ''));
        $customMessage = $this->safeMessage($data['custom_message'] ?? null);

        return [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'asset_type' => (string) $data['asset_type'],
            'status' => $data['status'] ?? ReviewRequestAssetStatus::ACTIVE,
            'is_default' => (bool) ($data['is_default'] ?? false),
            'review_link' => $reviewLink,
            'custom_message' => $customMessage,
            'qr_format' => 'svg',
            'qr_payload' => $this->qrPayload($reviewLink),
            'metadata' => [
                'safe_wording_applied' => $customMessage !== trim((string) ($data['custom_message'] ?? '')),
            ],
        ];
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureLocationBelongsToTenant(Tenant $tenant, ?Location $location): void
    {
        if ($location === null || $location->tenant_id !== $tenant->id) {
            throw new AuthorizationException('You are not authorized to manage review request assets for this location.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function deactivateExistingDefaultIfNeeded(array $data, ?ReviewRequestAsset $currentAsset = null): void
    {
        if (! $data['is_default'] || $data['status'] !== ReviewRequestAssetStatus::ACTIVE) {
            return;
        }

        ReviewRequestAsset::query()
            ->where('tenant_id', $data['tenant_id'])
            ->where('location_id', $data['location_id'])
            ->where('asset_type', $data['asset_type'])
            ->where('status', ReviewRequestAssetStatus::ACTIVE)
            ->where('is_default', true)
            ->when($currentAsset !== null, fn ($query) => $query->whereKeyNot($currentAsset->id))
            ->update([
                'status' => ReviewRequestAssetStatus::INACTIVE,
                'is_default' => false,
            ]);
    }

    /**
     * @return array<int, string>
     */
    private function unsafePhrases(): array
    {
        return [
            'leave us a 5-star review',
            'leave us a five-star review',
            '5-star review',
            'five-star review',
            'positive review',
            'good review',
            'discount for a review',
            'free gift for a review',
            'gift card for a review',
            'incentive',
            'incentivize',
            'incentivise',
        ];
    }
}
