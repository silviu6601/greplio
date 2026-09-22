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

    public const TRUTH_PRESENT = 'still_detected';

    public const TRUTH_FIXED = 'no_longer_detected';

    public const TRUTH_UNKNOWN = 'not_checked';

    /**
     * Step 35B — the customer-facing truth for a verified-fixed condition. A
     * fixed issue must never keep problem-worded text.
     *
     * @var array<string, string>
     */
    private const FIXED_DETAILS = [
        'missing_phone' => 'A phone number is now published on the profile.',
        'missing_website' => 'A website is now published on the profile.',
        'missing_hours' => 'Regular opening hours are now published on the profile.',
        'missing_special_hours' => 'Special hours are now published on the profile.',
        'missing_description' => 'The profile now has a customer-facing description.',
        'missing_logo' => 'A logo is now published on the profile.',
        'missing_cover_photo' => 'A cover photo is now published on the profile.',
        'weak_photos' => 'The profile now has enough photos.',
        'missing_primary_category' => 'A primary category is now set on the profile.',
        'missing_services' => 'Services are now listed on the profile.',
        'missing_attributes' => 'Attributes are now listed on the profile.',
        'missing_booking_link' => 'A booking link is now published on the profile.',
        'unclaimed_profile' => 'The provider snapshot now shows the profile as verified by an owner.',
        'publish_google_post' => 'A recent post is visible on the profile.',
    ];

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
            $results[$issueKey] = $this->evaluate($issueKey, $facts) + [
                'signature' => $this->signature($issueKey, $facts),
                'material_state' => $this->materialState($issueKey, $facts),
            ];
        }

        return $results;
    }

    /**
     * Step 35B — the material underlying condition behind an issue.
     *
     * It is built from verified facts only, so it changes when the real
     * condition changes (a phone appears, the description becomes meaningful,
     * the photo count crosses the threshold) and never because the AI plan
     * changed its wording or because a timestamp moved.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function materialState(string $issueKey, array $facts): array
    {
        $verified = (array) ($facts['verified_profile'] ?? []);
        $observed = (array) ($facts['greplio_observed'] ?? []);
        $available = ($verified['available'] ?? false) === true;

        return match ($issueKey) {
            'missing_phone' => [
                'snapshot_available' => $available,
                'phone_present' => $available ? $verified['phone'] !== null : null,
                'phone_hash' => $this->valueHash($verified['phone'] ?? null),
            ],
            'missing_website' => [
                'snapshot_available' => $available,
                'website_present' => $available ? $verified['website'] !== null : null,
                'website_hash' => $this->valueHash($verified['website'] ?? null),
            ],
            'missing_hours' => [
                'snapshot_available' => $available,
                'hours_present' => $available ? ($verified['hours_present'] ?? null) : null,
                'hours_hash' => $this->valueHash($verified['work_hours'] ?? null),
            ],
            'missing_special_hours' => [
                'snapshot_available' => $available,
                'special_hours_present' => $available ? ($verified['special_hours_present'] ?? null) : null,
            ],
            'missing_description' => [
                'snapshot_available' => $available,
                'description_present' => $available ? ($verified['description'] ?? null) !== null : null,
                'meets_length_threshold' => $available ? ((int) ($verified['description_length'] ?? 0)) >= 40 : null,
                'address_only' => $this->descriptionIsAddressOnly($verified),
            ],
            'missing_logo' => [
                'snapshot_available' => $available,
                'logo_present' => $available ? ($verified['logo_present'] ?? null) : null,
            ],
            'missing_cover_photo' => [
                'snapshot_available' => $available,
                'main_image_present' => $available ? ($verified['main_image_present'] ?? null) : null,
            ],
            'weak_photos' => [
                'snapshot_available' => $available,
                'total_photos' => $available ? ($verified['total_photos'] ?? null) : null,
                'meets_minimum' => $available && ($verified['total_photos'] ?? null) !== null
                    ? ((int) $verified['total_photos']) >= GoogleProfileHealthService::PHOTO_MINIMUM
                    : null,
            ],
            'missing_primary_category' => [
                'snapshot_available' => $available,
                'primary_category' => $available ? ($verified['primary_category'] ?? null) : null,
            ],
            'missing_services' => [
                'snapshot_available' => $available,
                'services_count' => $available ? (int) ($verified['services_count'] ?? 0) : null,
                'meets_minimum' => $available ? ((int) ($verified['services_count'] ?? 0)) > 0 : null,
            ],
            'missing_attributes' => [
                'snapshot_available' => $available,
                'attributes_count' => $available ? (int) ($verified['attributes_count'] ?? 0) : null,
                'meets_minimum' => $available ? ((int) ($verified['attributes_count'] ?? 0)) > 0 : null,
            ],
            'missing_booking_link' => [
                'snapshot_available' => $available,
                'booking_link_present' => $available ? ($verified['book_online_url'] ?? null) !== null : null,
            ],
            'unclaimed_profile' => [
                'snapshot_available' => $available,
                'claimed_state' => $verified['claimed_state'] ?? 'unknown',
                'claim_source' => 'business_profile_snapshots.is_claimed',
            ],
            'publish_google_post' => [
                'latest_post_at' => $observed['latest_observed_post_at'] ?? null,
                'cadence_met' => ($observed['days_since_latest_post'] ?? null) !== null
                    ? ((int) $observed['days_since_latest_post']) < GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD
                    : false,
            ],
            default => ['unsupported' => true],
        };
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function signature(string $issueKey, array $facts): string
    {
        return hash('sha256', (string) json_encode(
            [$issueKey, $this->materialState($issueKey, $facts)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * @param  array<int, string>  $issueKeys
     * @return array<string, string>
     */
    public function signatures(Location $location, array $issueKeys): array
    {
        $context = $this->facts->build(
            $location,
            null,
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        $facts = (array) ($context['facts'] ?? []);
        $signatures = [];

        foreach ($issueKeys as $issueKey) {
            $signatures[$issueKey] = $this->signature($issueKey, $facts);
        }

        return $signatures;
    }

    private function valueHash(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr(hash('sha256', (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $verified
     */
    private function descriptionIsAddressOnly(array $verified): ?bool
    {
        if (($verified['available'] ?? false) !== true) {
            return null;
        }

        $description = is_string($verified['description'] ?? null) ? trim((string) $verified['description']) : null;
        $address = mb_strtolower(trim((string) ($verified['address'] ?? '')));

        if ($description === null || $address === '') {
            return false;
        }

        return Str::contains(mb_strtolower($description), $address);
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

        if ($condition === null) {
            return $this->unknown('no_deterministic_condition');
        }

        return $this->withTruthDetail($issueKey, $condition);
    }

    /**
     * Force the stored detail to describe the current truth for this issue key.
     *
     * @param  array{result: string, exists: bool|null, source: string|null, trust: string, detail: string, problem_detail?: string, truth_label?: string}  $condition
     * @return array<string, mixed>
     */
    private function withTruthDetail(string $issueKey, array $condition): array
    {
        $exists = $condition['exists'] === true;
        $problemDetail = (string) ($condition['problem_detail'] ?? $condition['detail']);

        return array_merge($condition, [
            'problem_detail' => $problemDetail,
            'detail' => $exists ? $problemDetail : (self::FIXED_DETAILS[$issueKey] ?? 'No longer detected on Google.'),
            'truth_label' => $exists ? self::TRUTH_PRESENT : self::TRUTH_FIXED,
        ]);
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
            'problem_detail' => $detail,
            'truth_label' => $exists ? self::TRUTH_PRESENT : self::TRUTH_FIXED,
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
            'problem_detail' => $detail,
            'truth_label' => self::TRUTH_UNKNOWN,
        ];
    }
}
