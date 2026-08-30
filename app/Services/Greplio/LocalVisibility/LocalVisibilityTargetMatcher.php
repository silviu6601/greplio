<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Dto\LocalVisibilityResultData;
use App\Dto\LocalVisibilitySearchData;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use Illuminate\Support\Str;

/**
 * Deterministic matching of the user's own location inside provider results
 * (Step 4A).
 *
 * Match hierarchy:
 *   1. exact Google place/profile identifier (place_id),
 *   2. other verified provider identity (feature_id / cid),
 *   3. deterministic fallback using a sufficiently strong combination of
 *      name + address or name + coordinates.
 *
 * NEVER matches on business name alone.
 */
class LocalVisibilityTargetMatcher
{
    private const FALLBACK_DISTANCE_KM = 0.5;

    /**
     * @return array{
     *     target_found: bool,
     *     target_position: ?int,
     *     match_method: ?string,
     *     results: array<int, LocalVisibilityResultData>
     * }
     */
    public function match(Location $location, LocalVisibilitySearchData $search): array
    {
        $identity = $this->googleIdentity($location);
        $results = $search->localSearchResults();

        foreach ($results as $result) {
            $method = $this->exactIdentityMethod($result, $identity);
            if ($method !== null) {
                return $this->outcome($results, $result, $method);
            }
        }

        foreach ($results as $result) {
            if ($this->strongFallbackMatch($location, $result)) {
                return $this->outcome($results, $result, 'name_and_address_or_coordinates');
            }
        }

        return $this->outcome($results, null, null);
    }

    /**
     * @param  array<int, LocalVisibilityResultData>  $results
     * @return array{
     *     target_found: bool,
     *     target_position: ?int,
     *     match_method: ?string,
     *     results: array<int, LocalVisibilityResultData>
     * }
     */
    private function outcome(array $results, ?LocalVisibilityResultData $target, ?string $method): array
    {
        $flagged = array_map(
            fn (LocalVisibilityResultData $result): LocalVisibilityResultData => $target !== null && $result->position === $target->position
                ? $result->withTarget(true)
                : $result,
            $results,
        );

        return [
            'target_found' => $target !== null,
            'target_position' => $target?->position,
            'match_method' => $method,
            'results' => $flagged,
        ];
    }

    private function exactIdentityMethod(LocalVisibilityResultData $result, ?ExternalLocationIdentity $identity): ?string
    {
        if ($identity === null) {
            return null;
        }

        if (
            filled($identity->place_id)
            && filled($result->placeId)
            && strtolower((string) $result->placeId) === strtolower((string) $identity->place_id)
        ) {
            return 'exact_place_id';
        }

        if (
            filled($identity->feature_id)
            && filled($result->featureId)
            && strtolower((string) $result->featureId) === strtolower((string) $identity->feature_id)
        ) {
            return 'exact_feature_id';
        }

        return null;
    }

    private function googleIdentity(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->orderByDesc('last_verified_at')
            ->first();
    }

    private function strongFallbackMatch(Location $location, LocalVisibilityResultData $result): bool
    {
        $locationName = $this->normalize((string) $location->name);
        $resultName = $this->normalize($result->businessName);

        if ($locationName === '' || $resultName === '' || $locationName !== $resultName) {
            return false;
        }

        $addressMatch = $this->addressOverlaps($location, $result);
        $coordinateMatch = $this->coordinatesClose($location, $result);

        // Name + strong address evidence OR name + close coordinates only.
        return $addressMatch || $coordinateMatch;
    }

    private function addressOverlaps(Location $location, LocalVisibilityResultData $result): bool
    {
        $known = $this->normalize(implode(' ', array_filter([
            $location->address_line_1,
            $location->formatted_address,
        ])));
        $observed = $this->normalize((string) $result->address);

        if ($known === '' || $observed === '') {
            return false;
        }

        $knownTokens = array_values(array_filter(explode(' ', $known), fn (string $token): bool => strlen($token) > 2));
        $observedTokens = array_values(array_filter(explode(' ', $observed), fn (string $token): bool => strlen($token) > 2));

        if ($knownTokens === [] || $observedTokens === []) {
            return false;
        }

        $shared = array_intersect($knownTokens, $observedTokens);

        // At least one strong street-level token must match (street name or
        // number), not just a common city/region word.
        return count($shared) >= 1
            && collect($shared)->contains(fn (string $token): bool => $this->isStreetLevelToken($token));
    }

    private function isStreetLevelToken(string $token): bool
    {
        $generic = [
            'street', 'st', 'avenue', 'ave', 'road', 'rd', 'boulevard', 'blvd',
            'drive', 'dr', 'lane', 'ln', 'way', 'place', 'plaza', 'square',
            'city', 'town', 'state', 'county', 'usa', 'united', 'states',
            'new', 'york', 'jersey', 'johannesburg', 'london', 'paris',
            'north', 'south', 'east', 'west', 'suite', 'floor', 'floor',
        ];

        $lower = strtolower($token);

        return ! in_array($lower, $generic, true)
            && (preg_match('/^\d+[a-z]?$/i', $token) === 1 || strlen($token) >= 4);
    }

    private function coordinatesClose(Location $location, LocalVisibilityResultData $result): bool
    {
        if ($location->latitude === null || $location->longitude === null || $result->latitude === null || $result->longitude === null) {
            return false;
        }

        return $this->haversineKm(
            (float) $location->latitude,
            (float) $location->longitude,
            $result->latitude,
            $result->longitude,
        ) <= self::FALLBACK_DISTANCE_KM;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function normalize(string $value): string
    {
        return Str::of($value)
            ->lower()
            ->replaceMatches('/[^a-z0-9 ]/', ' ')
            ->replace(['&', ' and ', ' the ', ' at ', ' of '], ' ')
            ->squish()
            ->trim()
            ->toString();
    }
}
