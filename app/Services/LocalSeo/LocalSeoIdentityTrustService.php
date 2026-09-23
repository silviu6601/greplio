<?php

namespace App\Services\LocalSeo;

use App\Models\Location;

/**
 * Step 36B — identity/geography trust before any provider spend.
 *
 * A trusted identifier (cid or place_id) plus a geography check decides whether
 * Greplio may spend on this location or on a competitor match. Fuzzy name
 * binding is never treated as trusted.
 */
class LocalSeoIdentityTrustService
{
    public const TRUSTED = 'trusted';

    public const CONFLICT = 'conflict';

    public const INSUFFICIENT = 'insufficient';

    /** Degrees of latitude/longitude tolerance (~11 km) when coordinates exist. */
    private const COORDINATE_TOLERANCE = 0.1;

    /**
     * @param  array<string, mixed>  $facts
     * @return array{state: string, identifier: string|null, reason: string|null}
     */
    public function forOwnerProfile(Location $location, array $facts): array
    {
        $identity = (array) ($facts['identity'] ?? []);
        $geography = (array) ($facts['geography'] ?? []);

        $identifier = filled($identity['cid'] ?? null)
            ? 'cid'
            : (filled($identity['place_id'] ?? null) ? 'place_id' : null);

        if ($identifier === null) {
            return ['state' => self::INSUFFICIENT, 'identifier' => null, 'reason' => 'no_trusted_identifier'];
        }

        return $this->geographyVerdict($location, $geography, $identifier);
    }

    /**
     * Competitor match trust: identifier present AND the returned profile looks
     * like the recurring business we asked for, in the right locality.
     *
     * @param  array<string, mixed>  $facts
     */
    public function forCompetitorMatch(Location $location, string $expectedName, array $facts): array
    {
        $identity = (array) ($facts['identity'] ?? []);
        $identifier = filled($identity['cid'] ?? null)
            ? 'cid'
            : (filled($identity['place_id'] ?? null) ? 'place_id' : null);

        if ($identifier === null) {
            return ['state' => self::INSUFFICIENT, 'identifier' => null, 'reason' => 'no_trusted_identifier'];
        }

        $title = (string) ($identity['title'] ?? '');

        if ($title !== '' && ! $this->namesLookAlike($title, $expectedName)) {
            return ['state' => self::CONFLICT, 'identifier' => $identifier, 'reason' => 'name_mismatch'];
        }

        return $this->geographyVerdict($location, (array) ($facts['geography'] ?? []), $identifier);
    }

    /**
     * @param  array<string, mixed>  $geography
     * @return array{state: string, identifier: string|null, reason: string|null}
     */
    private function geographyVerdict(Location $location, array $geography, string $identifier): array
    {
        $latitude = $geography['latitude'] ?? null;
        $longitude = $geography['longitude'] ?? null;

        if (is_numeric($latitude) && is_numeric($longitude) && $location->latitude !== null && $location->longitude !== null) {
            $nearby = abs((float) $latitude - (float) $location->latitude) <= self::COORDINATE_TOLERANCE
                && abs((float) $longitude - (float) $location->longitude) <= self::COORDINATE_TOLERANCE;

            return $nearby
                ? ['state' => self::TRUSTED, 'identifier' => $identifier, 'reason' => null]
                : ['state' => self::CONFLICT, 'identifier' => $identifier, 'reason' => 'geography_mismatch'];
        }

        $address = strtolower((string) ($geography['address'] ?? ''));
        $city = strtolower(trim((string) $location->city));

        if ($address !== '' && $city !== '' && str_contains($address, $city)) {
            return ['state' => self::TRUSTED, 'identifier' => $identifier, 'reason' => null];
        }

        if ($address !== '' && $city !== '') {
            return ['state' => self::CONFLICT, 'identifier' => $identifier, 'reason' => 'geography_mismatch'];
        }

        return ['state' => self::INSUFFICIENT, 'identifier' => $identifier, 'reason' => 'geography_unknown'];
    }

    private function namesLookAlike(string $left, string $right): bool
    {
        $normalize = fn (string $value): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower($value));

        $a = $normalize($left);
        $b = $normalize($right);

        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }
}
