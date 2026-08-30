<?php

namespace App\Dto;

/**
 * Normalized result of one provider local search (Step 4A).
 *
 * Holds the term, deterministic search origin, provider evidence, and the
 * normalized result set. Position semantics: provider result position in the
 * selected Google Maps local result set (rank_absolute), never organic or
 * local-pack rank and never the GBP profile health score.
 */
class LocalVisibilitySearchData
{
    /**
     * @param  array<int, LocalVisibilityResultData>  $results
     */
    public function __construct(
        public readonly string $term,
        public readonly ?float $originLatitude,
        public readonly ?float $originLongitude,
        public readonly string $provider,
        public readonly array $results,
        public readonly string $originRole = 'near_premises',
        public readonly string $originType = 'location_coordinate',
        public readonly ?string $originLabel = null,
        public readonly ?string $originLocationName = null,
        public readonly ?int $originLocationCode = null,
        public readonly ?string $taskId = null,
        public readonly ?string $checkUrl = null,
        public readonly ?float $cost = null,
        public readonly ?string $searchedAt = null,
        public readonly ?string $status = null,
        public readonly ?string $errorClass = null,
        public readonly ?string $errorSummary = null,
    ) {}

    /**
     * @return array<int, LocalVisibilityResultData>
     */
    public function localSearchResults(): array
    {
        return array_values(array_filter(
            $this->results,
            fn (LocalVisibilityResultData $result): bool => $result->resultType === 'local_search_result',
        ));
    }

    /**
     * @return array<int, LocalVisibilityResultData>
     */
    public function mapsSearchResults(): array
    {
        return $this->localSearchResults();
    }
}
