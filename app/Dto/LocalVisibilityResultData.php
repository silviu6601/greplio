<?php

namespace App\Dto;

/**
 * One normalized Google Maps local search result (Step 4A).
 *
 * Business/domain code consumes this value object; the DataForSEO response
 * shape never leaks past the provider adapter. Fields are nullable-safe:
 * identifiers, coordinates, rating, and review counts are only present when
 * the provider reported them.
 */
class LocalVisibilityResultData
{
    public function __construct(
        public readonly int $position,
        public readonly string $businessName,
        public readonly ?string $placeId = null,
        public readonly ?string $featureId = null,
        public readonly ?string $address = null,
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly ?float $ratingValue = null,
        public readonly ?int $ratingMax = null,
        public readonly ?int $votesCount = null,
        public readonly bool $isTarget = false,
        public readonly string $resultType = 'local_search_result',
        public readonly ?string $checkUrl = null,
    ) {}

    /**
     * Copy with the target flag set by the deterministic matcher.
     */
    public function withTarget(bool $isTarget): self
    {
        return new self(
            position: $this->position,
            businessName: $this->businessName,
            placeId: $this->placeId,
            featureId: $this->featureId,
            address: $this->address,
            latitude: $this->latitude,
            longitude: $this->longitude,
            ratingValue: $this->ratingValue,
            ratingMax: $this->ratingMax,
            votesCount: $this->votesCount,
            isTarget: $isTarget,
            resultType: $this->resultType,
            checkUrl: $this->checkUrl,
        );
    }
}
