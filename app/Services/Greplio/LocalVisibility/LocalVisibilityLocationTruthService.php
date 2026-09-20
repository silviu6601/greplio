<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use Illuminate\Support\Str;

/**
 * Step 31B.1 — one canonical trusted measurement geography per location.
 *
 * Local Visibility is only meaningful when Greplio knows which market it is
 * measuring. The verified Google profile address is the strongest signal;
 * coordinates and the stored country corroborate it. A stored city that the
 * verified profile does not support is a CONFLICT, and nothing may be measured
 * against a guessed market.
 *
 * No new identity subsystem: this only reconciles data Greplio already has.
 */
class LocalVisibilityLocationTruthService
{
    public const STATE_TRUSTED = 'TRUSTED';

    public const STATE_CONFLICT = 'CONFLICT';

    public const STATE_INSUFFICIENT = 'INSUFFICIENT';

    /**
     * @return array{state: string, trusted_city: string|null, stored_city: string|null, verified_city: string|null, verified_city_display: string|null, profile_address: string|null, reason: string|null, customer_message: string|null}
     */
    public function forLocation(Location $location): array
    {
        $storedCity = $this->normalize((string) $location->city);
        $profile = $this->latestProfile($location);
        $address = $profile !== null ? trim((string) $profile->address) : '';
        $verifiedCity = $this->cityFromAddress($address);
        $verifiedCityDisplay = $this->cityDisplayFromAddress($address);
        $hasCoordinates = $location->latitude !== null && $location->longitude !== null;
        $country = $this->normalize((string) $location->country);

        $base = [
            'trusted_city' => $storedCity,
            'stored_city' => $storedCity,
            'verified_city' => $verifiedCity,
            'verified_city_display' => $verifiedCityDisplay !== '' ? $verifiedCityDisplay : null,
            'profile_address' => $address !== '' ? $address : null,
        ];

        if ($address === '') {
            /* No verified address: coordinates plus a country are the minimum. */
            return $hasCoordinates && $country !== ''
                ? array_merge($base, ['state' => self::STATE_TRUSTED, 'reason' => 'coordinates_and_country_only', 'customer_message' => null])
                : array_merge($base, [
                    'state' => self::STATE_INSUFFICIENT,
                    'reason' => 'no_verified_profile_address_or_coordinates',
                    'customer_message' => __('Greplio needs a verified address or map location before it can measure this location.'),
                ]);
        }

        if ($verifiedCity === '' && $storedCity === '') {
            return array_merge($base, [
                'state' => self::STATE_INSUFFICIENT,
                'reason' => 'profile_address_without_resolvable_city',
                'customer_message' => __('Greplio could not determine the city from the verified profile address.'),
            ]);
        }

        /*
         * The verified address containing the stored city is the strongest
         * agreement signal (covers "New York, NY 10001" style addresses).
         */
        if ($storedCity !== '' && str_contains($this->normalize($address), $storedCity)) {
            return array_merge($base, ['state' => self::STATE_TRUSTED, 'reason' => null, 'customer_message' => null]);
        }

        /*
         * The verified profile is authoritative for the market. When the stored
         * city is not supported by it, the location is in conflict.
         */
        if ($storedCity === '' || $verifiedCity === '' || ! $this->citiesAgree($storedCity, $verifiedCity)) {
            return array_merge($base, [
                'state' => self::STATE_CONFLICT,
                /* The verified profile wins: this is the market Greplio may measure. */
                'trusted_city' => $verifiedCity,
                'reason' => 'stored_city_contradicts_verified_profile',
                'customer_message' => __('Location information needs review'),
            ]);
        }

        return array_merge($base, ['state' => self::STATE_TRUSTED, 'reason' => null, 'customer_message' => null]);
    }

    public function isTrusted(Location $location): bool
    {
        return $this->forLocation($location)['state'] === self::STATE_TRUSTED;
    }

    /**
     * Measurements whose tracked search belongs to a different market than the
     * trusted one are excluded from the canonical dataset.
     *
     * @return array<int, int> snapshot ids
     */
    public function wrongMarketSnapshotIds(Location $location, ?string $trustedCity = null): array
    {
        $truth = $trustedCity ?? (string) ($this->forLocation($location)['trusted_city'] ?? '');

        if ($truth === '') {
            return [];
        }

        $snapshots = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('invalidated_at')
            ->with('trackedTerm')
            ->get();

        return $snapshots
            ->filter(function (LocationVisibilitySnapshot $snapshot) use ($truth): bool {
                $term = $this->normalize((string) optional($snapshot->trackedTerm)->term);

                if ($term === '') {
                    return false;
                }

                foreach ($this->knownCities($term) as $city) {
                    if (! $this->citiesAgree($city, $truth)) {
                        return true;
                    }
                }

                return false;
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function latestProfile(Location $location): ?BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
    }

    /**
     * The trailing city from a verified address such as
     * "Strada Sărărie 212, 700452 Iași".
     */
    private function cityDisplayFromAddress(string $address): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $address)), fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return '';
        }

        $last = (string) end($parts);

        if (preg_match('/^[A-Z]{2}\s+\d{4,6}/', trim($last)) === 1 && count($parts) >= 2) {
            $last = (string) $parts[count($parts) - 2];
        }

        return trim((string) preg_replace('/^\d{4,6}\s+/', '', $last));
    }

    private function cityFromAddress(string $address): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $address)), fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return '';
        }

        $last = (string) end($parts);
        /* "…, Jersey City, NJ 07302" → the state/zip segment carries no city. */
        if (preg_match('/^[A-Z]{2}\s+\d{4,6}/', trim($last)) === 1 && count($parts) >= 2) {
            $last = (string) $parts[count($parts) - 2];
        }
        /* Drop a leading postal code ("700452 Iași" → "Iași"). */
        $last = trim((string) preg_replace('/^\d{4,6}\s+/', '', $last));

        return $this->normalize($last);
    }

    /**
     * Cities this term appears to target: the words of the term that match a
     * city-like token (used only to detect an established wrong market).
     *
     * @return array<int, string>
     */
    private function knownCities(string $term): array
    {
        $known = ['miami', 'new york', 'jersey city', 'iași', 'iasi', 'bucharest', 'bucurești'];
        $hits = [];

        foreach ($known as $city) {
            if (str_contains($term, $this->normalize($city))) {
                $hits[] = $city;
            }
        }

        return $hits;
    }

    private function citiesAgree(string $left, string $right): bool
    {
        $left = $this->normalize($left);
        $right = $this->normalize($right);

        if ($left === '' || $right === '') {
            return false;
        }

        return $left === $right || str_contains($left, $right) || str_contains($right, $left);
    }

    private function normalize(string $value): string
    {
        return Str::lower(Str::ascii(Str::squish($value)));
    }
}
