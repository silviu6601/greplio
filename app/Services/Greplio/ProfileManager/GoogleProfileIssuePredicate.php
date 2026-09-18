<?php

namespace App\Services\Greplio\ProfileManager;

use App\Models\Location;
use App\Services\Greplio\GoogleProfileHealthService;
use Illuminate\Support\Str;

/**
 * Step 28B.1.1 — the deterministic factual condition behind every Profile
 * Health issue.
 *
 * The AI plan decides what matters most, why and how to fix it. It never
 * decides whether a problem still exists: that answer comes from the verified
 * Google profile facts only, through one small predicate table that reuses the
 * approved thresholds of the legacy health service.
 *
 * A predicate returns:
 *   true  → the condition is still present in the verified facts
 *   false → the condition is factually gone
 *   null  → Greplio cannot verify it from the current facts (never auto-resolve)
 */
class GoogleProfileIssuePredicate
{
    public const RESULT_PRESENT = 'still_present';

    public const RESULT_FIXED = 'verified_fixed';

    public const RESULT_UNKNOWN = 'unknown';

    public function __construct(
        private readonly GoogleProfileFactsBuilder $facts,
    ) {}

    /**
     * The bounded, human-readable predicate table (provenance for the artifact).
     *
     * @return array<string, string>
     */
    public static function catalog(): array
    {
        return [
            'missing_phone' => 'verified profile phone is absent',
            'missing_website' => 'verified profile website is absent',
            'missing_hours' => 'regular opening hours are absent',
            'missing_special_hours' => 'no special hours are published',
            'missing_description' => 'description is absent, under 40 characters, or still only the address',
            'missing_logo' => 'verified logo is absent',
            'missing_cover_photo' => 'verified cover photo is absent',
            'weak_photos' => 'verified photo count is below the approved minimum of '.(string) GoogleProfileHealthService::PHOTO_MINIMUM,
            'missing_primary_category' => 'primary category is empty',
            'missing_services' => 'no services are listed',
            'missing_attributes' => 'no attributes are listed',
            'missing_booking_link' => 'no booking link is published',
            'unclaimed_profile' => 'provider snapshot does not show owner verification (medium trust, conditional wording)',
            'publish_google_post' => 'no visible post, or the last visible post is older than '.(string) GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD.' days',
        ];
    }

    /**
     * Evaluate every requested issue key against one facts snapshot.
     *
     * @param  array<int, string>  $issueKeys
     * @return array<string, array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}>
     */
    public function evaluateMany(Location $location, array $issueKeys): array
    {
        $context = $this->facts->build(
            $location,
            null,
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        $facts = (array) ($context['facts'] ?? []);
        $results = [];

        foreach ($issueKeys as $issueKey) {
            $results[$issueKey] = $this->evaluate($issueKey, $facts);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    public function evaluate(string $issueKey, array $facts): array
    {
        $verified = (array) ($facts['verified_profile'] ?? []);
        $observed = (array) ($facts['greplio_observed'] ?? []);

        if (($verified['available'] ?? false) !== true) {
            return $this->unknown('no_verified_profile_snapshot');
        }

        $condition = match ($issueKey) {
            'missing_phone' => $this->condition($verified['phone'] === null, 'verified_profile.phone', 'high', 'No phone number is published on the profile.'),
            'missing_website' => $this->condition($verified['website'] === null, 'verified_profile.website', 'high', 'No website is published on the profile.'),
            'missing_hours' => $this->condition(($verified['hours_present'] ?? false) !== true, 'verified_profile.hours_present', 'high', 'Regular opening hours are missing.'),
            'missing_special_hours' => $this->condition(($verified['special_hours_present'] ?? false) !== true, 'verified_profile.special_hours_present', 'high', 'No special hours are published.'),
            'missing_description' => $this->descriptionCondition($verified),
            'missing_logo' => $this->condition(($verified['logo_present'] ?? null) === false, 'verified_profile.logo_present', 'high', 'No logo is published on the profile.'),
            'missing_cover_photo' => $this->condition(($verified['main_image_present'] ?? null) === false, 'verified_profile.main_image_present', 'high', 'No cover photo is published on the profile.'),
            'weak_photos' => $this->photosCondition($verified),
            'missing_primary_category' => $this->condition(blank($verified['primary_category'] ?? null), 'verified_profile.primary_category', 'high', 'No primary category is set.'),
            'missing_services' => $this->condition(((int) ($verified['services_count'] ?? 0)) === 0, 'verified_profile.services_count', 'high', 'No services are listed.'),
            'missing_attributes' => $this->condition(((int) ($verified['attributes_count'] ?? 0)) === 0, 'verified_profile.attributes_count', 'high', 'No attributes are listed.'),
            'missing_booking_link' => $this->condition(blank($verified['book_online_url'] ?? null), 'verified_profile.book_online_url', 'high', 'No booking link is published.'),
            'unclaimed_profile' => $this->claimCondition($verified),
            'publish_google_post' => $this->postFreshnessCondition($observed),
            default => null,
        };

        return $condition ?? $this->unknown('no_deterministic_condition');
    }

    /**
     * The description condition: missing, too short to inform customers, or
     * still only the address.
     *
     * @param  array<string, mixed>  $verified
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function descriptionCondition(array $verified): array
    {
        $description = is_string($verified['description'] ?? null) ? trim((string) $verified['description']) : null;
        $length = (int) ($verified['description_length'] ?? 0);
        $address = mb_strtolower(trim((string) ($verified['address'] ?? '')));
        $normalized = mb_strtolower(trim((string) $description));
        $addressOnly = $description !== null && $address !== '' && Str::contains($normalized, $address);

        $exists = $description === null || $length < 40 || $addressOnly;

        return $this->condition(
            $exists,
            'verified_profile.description',
            'high',
            $description === null
                ? 'The profile has no business description.'
                : ($addressOnly
                    ? 'The description still only repeats the address.'
                    : 'The description is still too short to inform customers.'),
        );
    }

    /**
     * @param  array<string, mixed>  $verified
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function photosCondition(array $verified): array
    {
        $photos = $verified['total_photos'] ?? null;

        if ($photos === null) {
            return $this->unknown('no_photo_count');
        }

        return $this->condition(
            ((int) $photos) < GoogleProfileHealthService::PHOTO_MINIMUM,
            'verified_profile.total_photos',
            'high',
            'The profile still has very few photos.',
        );
    }

    /**
     * Owner access stays medium-trust third-party evidence: the predicate only
     * reports what the provider says, never an absolute ownership claim.
     *
     * @param  array<string, mixed>  $verified
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function claimCondition(array $verified): array
    {
        return match ($verified['claimed_state'] ?? 'unknown') {
            'not_claimed' => $this->condition(
                true,
                'business_profile_snapshots.is_claimed',
                'medium',
                'The provider snapshot does not show the profile as verified by an owner.',
            ),
            'claimed' => $this->condition(
                false,
                'business_profile_snapshots.is_claimed',
                'medium',
                'The provider snapshot shows the profile as verified by an owner.',
            ),
            default => $this->unknown('claim_state_unknown'),
        };
    }

    /**
     * Post freshness reuses the approved cadence threshold.
     *
     * @param  array<string, mixed>  $observed
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function postFreshnessCondition(array $observed): array
    {
        $days = $observed['days_since_latest_post'] ?? null;

        if ($days === null) {
            return $this->condition(
                true,
                'greplio_observed.latest_observed_post_at',
                'medium',
                'No post is visible on the profile.',
            );
        }

        return $this->condition(
            ((int) $days) >= GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD,
            'greplio_observed.days_since_latest_post',
            'medium',
            'The last visible post is older than the approved cadence.',
        );
    }

    /**
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function condition(bool $exists, string $source, string $trust, string $detail): array
    {
        return [
            'result' => $exists ? self::RESULT_PRESENT : self::RESULT_FIXED,
            'exists' => $exists,
            'source' => $source,
            'trust' => $trust,
            'detail' => $detail,
        ];
    }

    /**
     * @return array{result: string, exists: bool|null, source: string|null, trust: string, detail: string}
     */
    private function unknown(string $detail): array
    {
        return [
            'result' => self::RESULT_UNKNOWN,
            'exists' => null,
            'source' => null,
            'trust' => 'unknown',
            'detail' => $detail,
        ];
    }
}
