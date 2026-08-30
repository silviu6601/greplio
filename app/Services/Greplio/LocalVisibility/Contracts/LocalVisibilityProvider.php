<?php

namespace App\Services\Greplio\LocalVisibility\Contracts;

use App\Dto\LocalVisibilitySearchData;

/**
 * Provider abstraction for measured local Google visibility (Step 4A).
 *
 * Business/domain services receive normalized LocalVisibilitySearchData and
 * never depend on a provider's raw response shape. The provider adapter owns
 * endpoint, auth, request format, response normalization, and provider
 * errors. Rank/visibility is deterministic provider evidence — no AI ever
 * decides a position.
 */
interface LocalVisibilityProvider
{
    public function providerSlug(): string;

    /**
     * @param  array<string, mixed>  $options
     */
    public function search(string $term, float $latitude, float $longitude, array $options = []): LocalVisibilitySearchData;
}
