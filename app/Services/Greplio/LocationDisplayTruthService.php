<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextTrustService;
use Illuminate\Support\Facades\DB;

/**
 * Step 25C.1.1 — customer-visible location display truth.
 *
 * The location row is customer/product-maintained and can disagree with the
 * verified Google/provider profile (for example the QA location
 * "Berăria Veche" stores city "Miami" while every verified profile snapshot
 * places the business in Iași). Customer-visible geography must never show a
 * known-wrong value and must never be guessed:
 *
 * - when a verified profile address exists, the displayed area (city and
 *   postal code) is derived from that address, so a conflicting stored city is
 *   suppressed instead of rendered;
 * - when there is nothing verified to compare against, the customer-maintained
 *   values are shown unchanged (no contradiction, no invention);
 * - the business name follows the verified profile name when it differs.
 *
 * The trust decision itself reuses ReviewReplyContextTrustService, the same
 * service the reply engine uses, so the UI and the generated reply never
 * disagree about what is true.
 */
final class LocationDisplayTruthService
{
    public const SOURCE_NONE = 'none';

    public const SOURCE_STORED = 'stored';

    public const SOURCE_VERIFIED_PROFILE = 'verified_profile';

    public const SOURCE_VERIFIED_PROFILE_CONFLICT = 'verified_profile_conflict';

    /**
     * @var array<int, array{name: ?string, locality: ?string, address: ?string, source: string, conflicting: bool, profile_locality: ?string}>
     */
    private static array $cache = [];

    public function __construct(
        private readonly ReviewReplyContextTrustService $trust = new ReviewReplyContextTrustService,
    ) {}

    /**
     * Clear the per-request memo (used by tests that mutate locations).
     */
    public static function forget(): void
    {
        self::$cache = [];
    }

    /**
     * @return array{name: ?string, locality: ?string, address: ?string, source: string, conflicting: bool, profile_locality: ?string}
     */
    public function display(?Location $location): array
    {
        if ($location === null) {
            return [
                'name' => null,
                'locality' => null,
                'address' => null,
                'source' => self::SOURCE_NONE,
                'conflicting' => false,
                'profile_locality' => null,
            ];
        }

        $key = (int) $location->getKey();

        if ($key !== 0 && isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $profile = $this->verifiedProfile($location);
        $profileAddress = trim((string) ($profile['address'] ?? ''));

        $trust = $this->trust->evaluate([
            'name' => $location->name,
            'city' => $location->city,
            'state' => $location->state,
            'country' => $location->country,
        ], $profile);

        $profileName = trim((string) ($trust['business_name'] ?? ''));
        $name = $profileName !== '' ? $profileName : (filled($location->name) ? (string) $location->name : null);

        if ($profileAddress === '') {
            // Nothing verified to compare against: show what the customer has.
            return $this->remember($key, [
                'name' => $name,
                'locality' => $this->storedLocality($location),
                'address' => $this->storedAddress($location),
                'source' => self::SOURCE_STORED,
                'conflicting' => false,
                'profile_locality' => null,
            ]);
        }

        $conflicting = ($trust['level'] ?? null) === ReviewReplyContextTrustService::LEVEL_CONFLICTING;
        $profileLocality = $this->trust->canonicalLocalities($profileAddress)[0] ?? null;

        // Trusted geography comes from the verified address; the trust service
        // already replaced a conflicting stored city with the canonical one.
        $locality = collect([
            $trust['city'] ?? null,
            $profileLocality,
        ])
            ->filter(fn (mixed $part): bool => filled($part))
            ->unique()
            ->first();

        $postal = self::postalCodeFromAddress($profileAddress);
        $locality = collect([$locality, $postal])
            ->filter(fn (mixed $part): bool => filled($part))
            ->unique()
            ->implode(' ');

        return $this->remember($key, [
            'name' => $name,
            'locality' => $locality !== '' ? $locality : null,
            'address' => $profileAddress,
            'source' => $conflicting ? self::SOURCE_VERIFIED_PROFILE_CONFLICT : self::SOURCE_VERIFIED_PROFILE,
            'conflicting' => $conflicting,
            'profile_locality' => $profileLocality,
        ]);
    }

    public function locality(?Location $location): string
    {
        return (string) ($this->display($location)['locality'] ?? '');
    }

    /**
     * The most recent verified provider profile snapshot for the location.
     *
     * @return array<string, mixed>|null
     */
    private function verifiedProfile(Location $location): ?array
    {
        $locationId = $location->getKey();

        if ($locationId === null) {
            return null;
        }

        $row = DB::table('business_profile_snapshots')
            ->where('location_id', $locationId)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->first(['business_name', 'address']);

        if ($row === null) {
            return null;
        }

        return [
            'business_name' => $row->business_name,
            'address' => $row->address,
        ];
    }

    private function storedLocality(Location $location): ?string
    {
        $locality = collect([
            $location->city,
            $location->postal_code,
        ])
            ->filter(fn (mixed $part): bool => filled($part))
            ->unique()
            ->implode(' ');

        return $locality !== '' ? $locality : null;
    }

    private function storedAddress(Location $location): ?string
    {
        if (filled($location->formatted_address)) {
            return (string) $location->formatted_address;
        }

        $address = collect([
            $location->address_line_1,
            $location->address_line_2,
            $location->city,
            $location->state,
            $location->postal_code,
            $location->country,
        ])
            ->filter(fn (mixed $part): bool => filled($part))
            ->unique()
            ->implode(', ');

        return $address !== '' ? $address : null;
    }

    /**
     * The postal code as written in the verified address (the last numeric
     * token of four or more digits); never taken from unverified data.
     */
    public static function postalCodeFromAddress(string $address): ?string
    {
        if (preg_match_all('/(?<![0-9])([0-9]{4,6})(?![0-9])/u', $address, $matches) === 0) {
            return null;
        }

        $candidates = array_values(array_filter($matches[1], fn (string $candidate): bool => $candidate !== ''));

        return $candidates === [] ? null : (string) end($candidates);
    }

    /**
     * @param  array{name: ?string, locality: ?string, address: ?string, source: string, conflicting: bool, profile_locality: ?string}  $display
     * @return array{name: ?string, locality: ?string, address: ?string, source: string, conflicting: bool, profile_locality: ?string}
     */
    private function remember(int $key, array $display): array
    {
        if ($key !== 0) {
            self::$cache[$key] = $display;
        }

        return $display;
    }
}
