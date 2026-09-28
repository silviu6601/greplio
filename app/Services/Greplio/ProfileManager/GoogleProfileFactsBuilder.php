<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\SocialPlatform;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 28A — deterministic, verified profile facts.
 *
 * The AI never invents profile state: this builder reads the stored profile
 * snapshot (provider verified), the Greplio SEO snapshot, observed business
 * posts and review state, then reports exactly what is known. Conflicting or
 * untrusted data is surfaced as a warning so the customer is never told to act
 * on uncertain information.
 */
class GoogleProfileFactsBuilder
{
    public const STALE_SNAPSHOT_DAYS = 7;

    /**
     * @return array{
     *     facts: array<string, mixed>,
     *     warnings: array<int, array<string, string>>,
     *     conflicts: array<int, array<string, string>>,
     *     fact_keys: array<int, string>,
     *     fingerprint: string,
     *     snapshot_synced_at: string|null
     * }
     */
    public function build(Location $location, int|string|null $playbookHash = null, ?string $promptVersion = null): array
    {
        $profile = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            /*
             * Step 45B — two snapshots can share the same synced_at second; the
             * newest row must win deterministically, otherwise a stale profile
             * could be read as the current facts.
             */
            ->latest('id')
            ->first();

        $seo = LocationSeoSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->latest('id')
            ->first();

        $facts = [
            'location' => $this->locationFacts($location),
            'verified_profile' => $this->profileFacts($profile),
            'greplio_observed' => $this->observedFacts($location, $seo),
            'review_state' => $this->reviewFacts($location),
            'capabilities' => $this->capabilityFacts($location),
        ];

        $conflicts = $this->conflicts($location, $profile, $seo);
        $warnings = $this->warnings($profile, $seo, $conflicts);

        return [
            'facts' => $facts,
            'warnings' => $warnings,
            'conflicts' => $conflicts,
            'fact_keys' => $this->factKeys($facts),
            'fingerprint' => $this->fingerprint($facts, $conflicts, $playbookHash, $promptVersion),
            'snapshot_synced_at' => $this->iso($profile?->synced_at) ?? $this->iso($seo?->synced_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function locationFacts(Location $location): array
    {
        return [
            'name' => (string) $location->name,
            'city' => $location->city,
            'state' => $location->state,
            'country' => $location->country,
            'timezone' => $location->timezone,
            'stored_phone' => filled($location->phone) ? (string) $location->phone : null,
            'stored_website' => filled($location->website_url) ? (string) $location->website_url : null,
            'stored_address' => $location->formatted_address ?: $location->address_line_1,
            'has_google_maps_url' => filled($location->google_maps_url),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileFacts(?BusinessProfileSnapshot $profile): array
    {
        if ($profile === null) {
            return [
                'available' => false,
                'reason' => 'no_verified_provider_snapshot',
            ];
        }

        $raw = (array) ($profile->raw_payload ?? []);
        $timetable = (array) data_get($profile->work_hours ?? [], 'timetable', []);
        $services = $this->names($raw['services'] ?? []);
        /*
         * Step 35B — the provider returns attributes as a nested map of
         * groups (available_attributes / unavailable_attributes). Reading it as
         * a flat list reported every real profile as having zero attributes,
         * which turned a provider fact into a false "add features" task.
         */
        $attributes = $this->attributeNames($raw);

        return [
            'available' => true,
            'provider' => (string) $profile->provider_slug,
            'synced_at' => $this->iso($profile->synced_at),
            'business_name' => $profile->business_name,
            'is_claimed' => $profile->is_claimed,
            'primary_category' => $profile->primary_category,
            'additional_categories' => array_values((array) ($profile->additional_categories ?? [])),
            'phone' => filled($profile->phone) ? (string) $profile->phone : null,
            'website' => filled($profile->website) ? (string) $profile->website : null,
            'address' => $profile->address,
            'description' => filled($profile->description) ? (string) $profile->description : null,
            'description_length' => $profile->description !== null ? mb_strlen((string) $profile->description) : null,
            'hours_present' => $timetable !== [],
            'hours_days_covered' => count($timetable),
            'special_hours_present' => (bool) (data_get($profile->work_hours ?? [], 'special_hours')
                ?? data_get($raw, 'special_hours')
                ?? data_get($raw, 'work_time.special_hours')),
            'total_photos' => $profile->total_photos,
            'main_image_present' => filled($profile->main_image_url),
            'logo_present' => (bool) data_get($raw, 'logo'),
            'services' => array_slice($services, 0, 20),
            'services_count' => count($services),
            'attributes' => array_slice($attributes, 0, 20),
            'attributes_count' => count($attributes),
            'book_online_url' => filled(data_get($raw, 'book_online_url')) ? (string) data_get($raw, 'book_online_url') : null,
            'contact_url' => filled(data_get($raw, 'contact_url')) ? (string) data_get($raw, 'contact_url') : null,
            'price_level' => data_get($raw, 'price_level'),
            'place_topics' => $this->names($raw['place_topics'] ?? []),
            'questions_and_answers_count' => data_get($raw, 'questions_and_answers_count'),
            'popular_times_present' => filled(data_get($raw, 'popular_times')),
            'local_business_links_count' => is_array(data_get($raw, 'local_business_links')) ? count((array) data_get($raw, 'local_business_links')) : 0,
            'rating' => $profile->rating,
            'review_count' => $profile->review_count,
            /*
             * Anonymous owner-verification state. The provider field is the
             * only evidence: it is a daily third-party snapshot, so the trust
             * level is medium and customer wording must stay conditional.
             */
            'claimed_state' => match (true) {
                $profile->is_claimed === true => 'claimed',
                $profile->is_claimed === false => 'not_claimed',
                default => 'unknown',
            },
            'claimed_evidence' => [
                'source_table' => 'business_profile_snapshots',
                'source_column' => 'is_claimed',
                'provider_field' => 'raw_payload.is_claimed',
                'provider' => (string) $profile->provider_slug,
                'provider_meaning' => 'Provider reports whether the entity is verified by its owner on Google Maps.',
                'value' => $profile->is_claimed,
                'synced_at' => $this->iso($profile->synced_at),
                'trust' => $profile->is_claimed === null ? 'unknown' : 'medium',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function observedFacts(Location $location, ?LocationSeoSnapshot $seo): array
    {
        $postsCount = (int) LocationBusinessPost::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->count();
        $latestPostAt = LocationBusinessPost::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->max('post_date');
        $latestPostAt = $latestPostAt !== null ? Carbon::parse($latestPostAt) : null;

        return [
            'seo_snapshot_present' => $seo !== null,
            'seo_snapshot_at' => $this->iso($seo?->synced_at),
            'posts_observed_count' => $postsCount,
            'latest_observed_post_at' => $latestPostAt?->toIso8601String(),
            'days_since_latest_post' => $latestPostAt !== null ? (int) $latestPostAt->diffInDays(now()) : null,
            'profile_completeness_score' => $seo?->profile_completeness_score,
            'reported_missing_fields' => array_values((array) ($seo->missing_profile_fields ?? [])),
            'greplio_published_posts_count' => $this->publishedGreplioPosts($location),
            'other_greplio_workflow' => [
                'reviews_awaiting_reply' => $this->reviewFacts($location)['awaiting_reply'],
                'note' => 'Reviews and replies are handled by the Reviews workflow and are never a Profile Manager customer action.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewFacts(Location $location): array
    {
        $base = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id);

        return [
            'synced_reviews' => (int) $base->clone()->count(),
            'awaiting_reply' => (int) $base->clone()
                ->where(fn ($query) => $query->whereNull('owner_reply_text')->orWhere('owner_reply_text', ''))
                ->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilityFacts(Location $location): array
    {
        return [
            'can_publish_google_post' => $this->canPublishGooglePost($location),
            'can_edit_profile_fields' => false,
            'notes' => 'Greplio can draft and publish Google Posts through the connected Business Profile workflow; profile fields (hours, phone, categories, photos) are edited by the customer in Google.',
        ];
    }

    private function canPublishGooglePost(Location $location): bool
    {
        try {
            app(LocationSocialDestinationResolver::class)
                ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function publishedGreplioPosts(Location $location): int
    {
        if (! class_exists(LocationSeoSuggestion::class)) {
            return 0;
        }

        return (int) LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('published_at')
            ->count();
    }

    /**
     * Stored (Greplio) vs verified (provider) disagreements. The customer must
     * never be told to act on uncertain information.
     *
     * Every conflict carries its provenance and a deterministic class so the
     * plan can never turn an internal Greplio data-quality problem into a
     * "fix Google" customer task.
     *
     * @return array<int, array<string, mixed>>
     */
    private function conflicts(Location $location, ?BusinessProfileSnapshot $profile, ?LocationSeoSnapshot $seo): array
    {
        $conflicts = [];

        if ($profile === null) {
            return $conflicts;
        }

        foreach ([
            'phone' => [$location->phone, $profile->phone],
            'website' => [$location->website_url, $profile->website],
            'address' => [$location->formatted_address ?: $location->address_line_1, $profile->address],
        ] as $field => [$stored, $verified]) {
            if ($this->differs($field, $stored, $verified)) {
                $analysis = $this->conflictAnalysis($field, $stored, $verified, $location, $profile);
                $conflicts[] = [
                    'code' => 'stored_vs_verified_'.$field,
                    'field' => $field,
                    'stored_value' => is_scalar($stored) ? (string) $stored : null,
                    'verified_value' => is_scalar($verified) ? (string) $verified : null,
                    'stored_source' => $analysis['stored_source'],
                    'verified_source' => $analysis['verified_source'],
                    'class' => $analysis['class'],
                    'customer_action_safe' => $analysis['customer_action_safe'],
                    'message' => $analysis['message'],
                ];
            }
        }

        $missing = array_map('strtolower', (array) ($seo->missing_profile_fields ?? []));

        foreach (['phone' => $profile->phone, 'website' => $profile->website, 'hours' => $profile->work_hours] as $field => $value) {
            if (in_array($field, $missing, true) && filled($value)) {
                $conflicts[] = [
                    'code' => 'reported_missing_but_present_'.$field,
                    'field' => $field,
                    'stored_value' => null,
                    'verified_value' => is_scalar($value) ? 'present' : null,
                    'stored_source' => 'greplio location_seo_snapshots.missing_profile_fields',
                    'verified_source' => 'business_profile_snapshots.'.$field,
                    'class' => 'greplio_record_needs_review',
                    'customer_action_safe' => false,
                    'message' => __(':field is reported missing in one source and present in the verified profile snapshot.', ['field' => $field]),
                ];
            }
        }

        return $conflicts;
    }

    /**
     * @return array{stored_source: string, verified_source: string, class: string, customer_action_safe: bool, message: string}
     */
    private function conflictAnalysis(string $field, mixed $stored, mixed $verified, Location $location, BusinessProfileSnapshot $profile): array
    {
        $storedSource = 'greplio location record (locations.'.($field === 'address' ? 'formatted_address' : $field).')';
        $verifiedSource = 'verified Google profile snapshot ('.(string) $profile->provider_slug.', '.($this->iso($profile->synced_at) ?? 'unknown').')';

        if ($field === 'address' && $this->storedAddressComesFromGooglePlaces($location)) {
            /*
             * Both sides came from Google data, and only the provider snapshot
             * is refreshed. That makes this a Greplio location-record problem,
             * not a customer Google Profile task: never tell the customer to
             * change their Google address from this evidence alone.
             */
            return [
                'stored_source' => $storedSource.' derived from Google address components, last updated '.($this->iso($location->updated_at) ?? 'unknown'),
                'verified_source' => $verifiedSource,
                'class' => 'greplio_record_needs_review',
                'customer_action_safe' => false,
                'message' => __('Greplio\'s saved location address differs from the current Google profile. This is an internal location-record question, not a Google Profile Health task: confirm the correct address before changing either system.'),
            ];
        }

        return [
            'stored_source' => $storedSource,
            'verified_source' => $verifiedSource,
            'class' => 'unverified',
            'customer_action_safe' => false,
            'message' => __('The saved :field and the current Google profile do not match. Confirm which value is correct before changing anything.', ['field' => $field]),
        ];
    }

    private function storedAddressComesFromGooglePlaces(Location $location): bool
    {
        $components = (array) ($location->address_components ?? []);

        if ($components === []) {
            return false;
        }

        $types = [];

        foreach ($components as $component) {
            if (is_array($component)) {
                foreach ((array) ($component['types'] ?? []) as $type) {
                    if (is_string($type)) {
                        $types[] = $type;
                    }
                }
            }
        }

        return in_array('route', $types, true) && in_array('locality', $types, true);
    }

    private function differs(string $field, mixed $stored, mixed $verified): bool
    {
        if (! is_scalar($stored) || ! is_scalar($verified)) {
            return false;
        }

        $stored = trim((string) $stored);
        $verified = trim((string) $verified);

        if ($stored === '' || $verified === '') {
            return false;
        }

        return match ($field) {
            /*
             * Formatting differences are not conflicts: compare the local part
             * of the number so "+40 232 464 632" and "0232 464 632" agree.
             */
            'phone' => $this->phoneTail($stored) !== $this->phoneTail($verified),
            'website' => $this->host($stored) !== $this->host($verified),
            /*
             * The provider address often adds or omits the country name; only a
             * real difference (a different street or number) is a conflict.
             */
            default => ! $this->addressesAgree($stored, $verified),
        };
    }

    private function phoneTail(string $value): string
    {
        $digits = (string) preg_replace('/\D+/', '', $value);

        return strlen($digits) > 9 ? substr($digits, -9) : $digits;
    }

    /**
     * Timestamps are date-cast at runtime but typed as strings by static
     * analysis, so both shapes are normalized here.
     */
    private function iso(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function carbon(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        return is_string($value) && $value !== ''
            ? rescue(fn (): Carbon => Carbon::parse($value), null, false)
            : null;
    }

    private function addressesAgree(string $stored, string $verified): bool
    {
        $normalize = fn (string $value): string => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/i', ' ', mb_strtolower($value))));
        $a = $normalize($stored);
        $b = $normalize($verified);

        if ($a === '' || $b === '') {
            return true;
        }

        return str_contains($a, $b) || str_contains($b, $a);
    }

    private function host(string $url): string
    {
        $host = parse_url(Str::start($url, 'https://'), PHP_URL_HOST);

        return mb_strtolower((string) Str::of((string) $host)->replaceStart('www.', ''));
    }

    /**
     * @param  array<int, array<string, string>>  $conflicts
     * @return array<int, array<string, string>>
     */
    private function warnings(?BusinessProfileSnapshot $profile, ?LocationSeoSnapshot $seo, array $conflicts): array
    {
        $warnings = [];

        foreach ($conflicts as $conflict) {
            $warnings[] = [
                'code' => (string) $conflict['code'],
                'message' => (string) $conflict['message'],
                'tone' => ($conflict['class'] ?? '') === 'greplio_record_needs_review' ? 'context' : 'conflict',
                'class' => (string) ($conflict['class'] ?? 'unverified'),
                'customer_action_safe' => (bool) ($conflict['customer_action_safe'] ?? false),
            ];
        }

        if ($profile === null) {
            $warnings[] = [
                'code' => 'no_verified_profile_snapshot',
                'message' => __('No verified Google profile snapshot is available yet, so Greplio cannot confirm the profile state.'),
                'tone' => 'unknown',
            ];
        } elseif ($this->carbon($profile->synced_at)?->lt(now()->subDays(self::STALE_SNAPSHOT_DAYS)) === true) {
            $warnings[] = [
                'code' => 'stale_verified_snapshot',
                'message' => __('The verified profile snapshot is more than :days days old; refresh it before acting on details.', ['days' => self::STALE_SNAPSHOT_DAYS]),
                'tone' => 'stale',
            ];
        }

        if ($seo === null) {
            $warnings[] = [
                'code' => 'no_greplio_observations',
                'message' => __('Greplio has no stored profile observations for this location yet.'),
                'tone' => 'unknown',
            ];
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, string>
     */
    private function factKeys(array $facts): array
    {
        $keys = [];

        foreach (['verified_profile', 'greplio_observed', 'review_state', 'capabilities'] as $group) {
            foreach (array_keys((array) ($facts[$group] ?? [])) as $key) {
                $keys[] = $group.'.'.$key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<int, array<string, string>>  $conflicts
     */
    private function fingerprint(array $facts, array $conflicts, int|string|null $playbookHash, ?string $promptVersion): string
    {
        return hash('sha256', json_encode([
            'facts' => $facts,
            'conflicts' => array_column($conflicts, 'code'),
            'playbook_hash' => $playbookHash,
            'prompt_version' => $promptVersion,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int, string>
     */
    private function names(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $names = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $names[] = trim($item);

                continue;
            }

            if (is_array($item)) {
                $name = $item['name'] ?? $item['title'] ?? $item['value'] ?? null;

                if (is_string($name) && trim($name) !== '') {
                    $names[] = trim($name);
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Attribute names from the provider payload.
     *
     * The real shape is a map of groups:
     *   attributes.available_attributes.{group} => [keys]
     *   attributes.unavailable_attributes.{group} => [keys]
     * Older snapshots may still carry a flat list, which keeps working.
     *
     * @param  array<string, mixed>  $raw
     * @return array<int, string>
     */
    private function attributeNames(array $raw): array
    {
        $attributes = $raw['attributes'] ?? null;

        if (is_array($attributes)) {
            $available = (array) ($attributes['available_attributes'] ?? []);
            $flat = [];

            foreach ($available as $group => $values) {
                foreach ((array) $values as $value) {
                    $label = is_string($value) ? trim($value) : '';

                    if ($label !== '') {
                        $flat[] = (string) $group.': '.Str::headline(str_replace('_', ' ', $label));
                    }
                }
            }

            if ($flat !== []) {
                return array_values(array_unique($flat));
            }
        }

        return $this->names($attributes ?? ($raw['attributes_available'] ?? []));
    }
}
