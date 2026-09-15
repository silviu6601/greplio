<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use Illuminate\Support\Str;

/**
 * Step 25B.3 (productionised in 25C) — context truth before context usage.
 *
 * "Present in the database" does not mean "safe to use in prose". This service
 * compares the location record against the canonical verified Google/provider
 * profile snapshot and decides what the reply writer may safely use:
 *
 * - verified: profile exists and the location fields agree with it
 * - unverified: no profile snapshot to compare against (no contradiction, but
 *   no independent confirmation either)
 * - conflicting: the location fields contradict the verified profile; the
 *   conflicting fields are withheld from reply context and a warning is
 *   recorded. Nothing is guessed or corrected, and no customer data is mutated.
 */
final class ReviewReplyContextTrustService
{
    public const LEVEL_VERIFIED = 'verified';

    public const LEVEL_UNVERIFIED = 'unverified';

    public const LEVEL_CONFLICTING = 'conflicting';

    /**
     * @param  array<string, mixed>  $location
     * @param  array<string, mixed>|null  $profile
     * @return array<string, mixed>
     */
    public function evaluate(array $location, ?array $profile): array
    {
        $city = trim((string) ($location['city'] ?? ''));
        $state = trim((string) ($location['state'] ?? ''));
        $country = trim((string) ($location['country'] ?? ''));
        $name = trim((string) ($location['name'] ?? ''));

        $profileAddress = trim((string) ($profile['address'] ?? ''));
        $profileName = trim((string) ($profile['business_name'] ?? ''));
        $canonicalCities = $this->canonicalLocalities($profileAddress);

        $warnings = [];
        $level = self::LEVEL_UNVERIFIED;

        if ($profile === null || $profileAddress === '') {
            $warnings[] = 'no_verified_profile_snapshot';
        } else {
            $level = self::LEVEL_VERIFIED;

            if ($city !== '' && $canonicalCities !== [] && ! $this->matchesAnyLocality($city, $canonicalCities)) {
                $warnings[] = 'city_conflicts_with_verified_profile:'.$city.'≠'.implode('|', $canonicalCities);
                $level = self::LEVEL_CONFLICTING;
                $city = '';
            }

            if ($state !== '' && $this->looksLikePostalOrRegionCode($state) === false) {
                $warnings[] = 'state_field_not_a_region_code:'.$state;
            }

            if ($profileName !== '' && $name !== '' && ! $this->sameText($profileName, $name)) {
                $warnings[] = 'business_name_differs_from_verified_profile';
            }
        }

        if ($city === '' && trim((string) ($profile['address'] ?? '')) !== '') {
            $city = $canonicalCities[0] ?? '';
        }

        return [
            'level' => $level,
            'trusted' => $level !== self::LEVEL_CONFLICTING,
            'warnings' => $warnings,
            'business_name' => $profileName !== '' ? $profileName : ($name !== '' ? $name : null),
            'city' => $city !== '' ? $city : null,
            'state' => $state !== '' ? $state : null,
            'country' => $country !== '' ? $country : null,
            'primary_category' => $profile['primary_category'] ?? null,
            'additional_categories' => $profile['additional_categories'] ?? [],
            'verified_profile_address' => $profileAddress !== '' ? $profileAddress : null,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function canonicalLocalities(string $address): array
    {
        if ($address === '') {
            return [];
        }

        $segments = array_map('trim', explode(',', $address));
        $candidates = [];

        foreach ($segments as $segment) {
            $cleaned = trim(preg_replace('/\b\d{4,6}\b/u', '', $segment) ?? '');
            $cleaned = trim(preg_replace('/\b(RO|US|Romania|United States)\b/u', '', $cleaned) ?? '');

            if ($cleaned === '' || preg_match('/^\d/u', $cleaned) === 1) {
                continue;
            }

            // Region/state codes ("NY", "NJ") and street-like segments are not localities.
            if (preg_match('/^[A-Z]{2}$/u', $cleaned) === 1) {
                continue;
            }

            // Street, block and building segments are not localities.
            if (preg_match('/\b(strada|bulevardul|bulevard|bloc|street|avenue|ave|road|boulevard|blvd|entrance|plaza|building)\b/iu', $cleaned) === 1) {
                continue;
            }

            $candidates[] = $cleaned;
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @param  array<int, string>  $localities
     */
    private function matchesAnyLocality(string $city, array $localities): bool
    {
        foreach ($localities as $locality) {
            if ($this->sameText($city, $locality) || Str::contains(Str::lower($locality), Str::lower($city))) {
                return true;
            }
        }

        return false;
    }

    private function sameText(string $a, string $b): bool
    {
        return $this->normalize($a) === $this->normalize($b);
    }

    private function normalize(string $value): string
    {
        return Str::of($value)->lower()->ascii()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->value();
    }

    private function looksLikePostalOrRegionCode(string $value): bool
    {
        return preg_match('/^[A-Za-z]{1,3}$/u', $value) === 1;
    }
}
