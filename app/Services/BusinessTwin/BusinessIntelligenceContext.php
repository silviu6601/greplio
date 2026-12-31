<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessFact;
use App\Models\BusinessPublicReview;
use App\Models\BusinessTwinVersion;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * One classified view of a business for every AI feature. It only reads what is
 * already stored: what Google holds, what the public sees, what the owner said and
 * what is merely suggested are never mixed.
 */
class BusinessIntelligenceContext
{
    /** Changing how evidence is classified makes earlier analyses stale. */
    public const VERSION = 4;

    public function __construct(
        private readonly BusinessTwinService $twin,
        private readonly BusinessCategoryResolver $categories,
        private readonly BusinessMarketResolver $market,
    ) {}

    /** @return array<string, mixed> */
    public function build(Location $location): array
    {
        $version = $this->twin->latest($location);
        $public = (array) $version?->public_profile;
        $snapshot = $this->connectedSnapshot($location);
        $authorized = (array) $snapshot?->normalized;
        $owner = $this->ownerConfirmed($location);
        $reviews = (array) $version?->review_summary;
        // A part of the connected read that failed is unknown, never an empty list or zero.
        $read = fn (string $part): bool => $snapshot !== null && in_array(data_get($snapshot->capability_matrix, $part, 'available'), ['available', 'not_set'], true);
        // What the connected profile holds is what is configured, also when it is empty.
        $current = fn (string $ours, ?string $theirs = null): mixed => $snapshot !== null
            ? (blank(data_get($authorized, $ours)) ? null : data_get($authorized, $ours))
            : ($theirs === null ? null : data_get($public, $theirs));

        $configured = $read('service_list') ? $this->names((array) data_get($authorized, 'service_items', [])) : [];
        $website = $this->websiteEvidence($location);
        $suggested = $this->names((array) data_get($authorized, 'primary_category.serviceTypes', []));
        $observed = $this->names((array) data_get($public, 'extra_allowed_fields.services', []));
        $confirmed = $this->confirmedServices($location, $owner);
        $mentioned = $this->mentionedInReviews($location, [...$suggested, ...$observed]);
        $onWebsite = array_values((array) data_get($website, 'services_mentioned', []));
        // What the owner said yes to is never treated as another name for what they said no to.
        $declinedTerms = $this->without(app(ServiceAliases::class)->terms($location, $confirmed['declined']), $confirmed['offered']);
        $known = array_map(mb_strtolower(...), [...$configured, ...$confirmed['offered'], ...$declinedTerms]);
        $offered = $this->without([...$configured, ...$confirmed['offered']], $declinedTerms);
        $declinedButListed = array_values(array_diff($configured, $this->without($configured, $declinedTerms)));
        $unconfirmed = array_values(array_filter(
            array_unique([...$suggested, ...$observed, ...$mentioned, ...$onWebsite]),
            fn (string $name): bool => ! in_array(mb_strtolower($name), $known, true) && $this->without([$name], $declinedTerms) !== [],
        ));

        $contact = [
            'phone' => $current('primary_phone', 'contact.phone'),
            'public_phone' => data_get($public, 'contact.phone'),
            'additional_phones' => array_values((array) data_get($authorized, 'additional_phones', [])),
            'website' => $current('website', 'contact.website'),
            'public_website' => data_get($public, 'contact.website'),
            'booking_links' => $snapshot !== null
                ? collect((array) data_get($authorized, 'place_actions', []))->pluck('uri')->filter()->values()->all()
                : array_values(array_filter([data_get($public, 'contact.booking_url')])),
            'public_booking_link' => data_get($public, 'contact.booking_url'),
            'contact_url' => data_get($public, 'contact.contact_url'),
        ];
        $discrepancies = $this->discrepancies($authorized, $public);
        $resolved = $this->categories->resolve($location);
        $market = $this->market->resolve($location);
        $primaryLabel = $resolved['primary']['localized_label']
            ?? $resolved['primary']['original_label']
            ?? $current('primary_category.displayName', 'categories.primary');
        $additionalLabels = collect($resolved['additional'])
            ->map(fn (array $identity): string => (string) ($identity['localized_label'] ?? $identity['original_label'] ?? ''))
            ->filter()
            ->values()
            ->all();

        $context = [
            'identity' => [
                'name' => data_get($authorized, 'business_name') ?: data_get($public, 'name') ?: $location->name,
                'place_id' => $version?->identity['place_id'] ?? null,
            ],
            'business_information' => [
                'description' => $current('description', 'description'),
                'public_description' => data_get($public, 'description'),
                'address' => $snapshot !== null ? $this->address((array) data_get($authorized, 'address', [])) : data_get($public, 'location.address'),
                'public_address' => data_get($public, 'location.address'),
                'coordinates' => data_get($public, 'location.latitude') === null ? null
                    : ['latitude' => data_get($public, 'location.latitude'), 'longitude' => data_get($public, 'location.longitude')],
                'service_area' => data_get($authorized, 'service_area'),
                'country' => data_get($authorized, 'address.regionCode') ?: data_get($public, 'location.address_info.country_code'),
                'language' => data_get($authorized, 'address.languageCode') ?: data_get($authorized, 'field_observations.languageCode.value'),
                'open_status' => data_get($authorized, 'open_status'),
                'publicly_claimed' => data_get($public, 'operations.is_claimed'),
                'connection_status' => $location->googleStatus()->value,
            ],
            'contact' => $contact,
            'categories' => [
                'primary' => $primaryLabel !== null && $primaryLabel !== '' ? $primaryLabel : null,
                'additional' => $additionalLabels !== [] ? $additionalLabels : ($snapshot !== null
                    ? $this->names((array) data_get($authorized, 'secondary_categories', []))
                    : array_values((array) data_get($public, 'categories.additional', []))),
                'public_primary' => data_get($public, 'categories.primary'),
                'public_additional' => array_values((array) data_get($public, 'categories.additional', [])),
                'canonical' => $resolved,
            ],
            'market' => $market,
            'services' => [
                // Null means the connected profile has not been read; an empty list means none is set.
                'configured' => $read('service_list') ? $configured : null,
                'offered' => $offered,
                'declined_but_listed' => $declinedButListed,
                'category_suggestions' => $suggested,
                'publicly_observed' => $observed,
                'website_supported' => $onWebsite,
                'owner_confirmed' => $confirmed['offered'],
                'owner_declined' => $confirmed['declined'],
                'declined_terms' => $declinedTerms,
                'review_mentioned_candidates' => $mentioned,
                'unconfirmed_candidates' => $unconfirmed,
            ],
            'website' => $website === null ? null : Arr::only($website, ['url', 'observed_at', 'services_mentioned', 'service_page_headings', 'emails', 'booking_links', 'phones', 'languages']),
            'operations' => [
                'regular_hours' => $snapshot !== null
                    ? $this->authorizedHours((array) data_get($authorized, 'regular_hours', []))
                    : $this->publicHours((array) data_get($public, 'operations.work_time', [])),
                'public_hours' => $this->publicHours((array) data_get($public, 'operations.work_time', [])),
                'special_hours' => data_get($authorized, 'special_hours'),
                'open_status' => data_get($authorized, 'open_status'),
                'food_menus' => array_values((array) data_get($authorized, 'food_menus', [])),
                'products_owner_supplied' => data_get($owner, 'owner_list:products.value.value', []),
            ],
            'attributes' => [
                'set_on_google' => array_values((array) data_get($authorized, 'current_attributes', [])),
                'public' => data_get($public, 'operations.attributes'),
                'available_for_category_count' => count((array) data_get($authorized, 'available_attributes', [])),
            ],
            'media' => [
                'owner_uploaded_count' => $read('media') && is_numeric(data_get($authorized, 'media_count')) ? (int) data_get($authorized, 'media_count') : null,
                'public_photo_count' => data_get($public, 'media.photo_count'),
            ],
            'reputation' => [
                'rating' => data_get($public, 'reputation.rating'),
                'public_review_total' => data_get($reviews, 'provider_total') ?? data_get($public, 'reputation.review_total'),
                'public_reviews_held' => BusinessPublicReview::query()->where('location_id', $location->getKey())->count(),
                'review_coverage' => $reviews === [] ? 'not_collected' : $reviews['coverage'],
                'connected_reviews_held' => $location->businessReviews()->count(),
                'connected_reviews_unanswered' => $location->businessReviews()->where('reply_status', 'unanswered')->count(),
                'reply_drafts_waiting' => $location->businessReviews()->where('reply_status', 'awaiting_approval')->count(),
            ],
            'search_intelligence' => ['google_search_terms' => array_values((array) data_get($authorized, 'search_keywords', []))],
            'objectives' => $location->businessAiState?->objectives ?? [],
            'operational_constraints' => $location->businessAiState?->operational_constraints ?? [],
            'owner_confirmed_facts' => (object) collect($owner)->map(fn (array $fact): array => ['value' => $fact['value'], 'confirmed_at' => $fact['confirmed_at']])->all(),
            'uncertain_facts' => array_values(array_filter([
                data_get($reviews, 'coverage') === 'unknown' ? 'review_total' : null,
                $unconfirmed !== [] ? 'services_offered' : null,
            ])),
            'source_discrepancies' => $discrepancies,
            'evidence' => ['twin_version' => $version?->version, 'connected_profile' => $snapshot?->uuid],
            'freshness' => [
                'public_profile_observed_at' => $version?->profile_observed_at?->toIso8601String(),
                'connected_profile_observed_at' => $snapshot?->captured_at?->toIso8601String(),
                'public_reviews_observed_at' => data_get($reviews, 'observed_at'),
                'website_observed_at' => data_get($website, 'observed_at'),
            ],
        ];
        $context['provenance'] = $this->provenance($context, $version, $snapshot, $website, $owner, $read);
        $context['fingerprint'] = $this->fingerprint($context);

        return $context;
    }

    /**
     * Source, observation time and state of each fact an AI feature may rely on.
     * States: known, empty, zero, stale, conflicting, not_returned, unknown.
     *
     * @param  array<string, mixed>  $context
     * @param  callable(string): bool  $read
     * @return array<string, array<string, mixed>>
     */
    private function provenance(array $context, ?BusinessTwinVersion $version, ?ProfileSnapshot $snapshot, ?array $website, array $owner, callable $read): array
    {
        $conflicts = array_column($context['source_discrepancies'], 'field');
        $public = (array) data_get($version?->public_profile, 'field_status', []);
        $connected = ['source' => 'connected_profile', 'ref' => $snapshot?->uuid, 'observed_at' => $snapshot?->captured_at?->toIso8601String(), 'expires_at' => $snapshot?->expires_at?->toIso8601String()];
        $listing = ['source' => 'public_listing', 'ref' => $version === null ? null : 'twin:'.$version->version, 'observed_at' => $version?->profile_observed_at?->toIso8601String(), 'expires_at' => null];
        $rows = [];
        // Path in the context => [connected read part, public field, owner answer key].
        $fields = [
            'name' => ['identity.name', 'location', 'name', 'business_name'],
            'description' => ['business_information.description', 'location', 'description', 'business_description'],
            'address' => ['business_information.address', 'location', 'location.address', 'address'],
            'phone' => ['contact.phone', 'location', 'contact.phone', 'primary_phone'],
            'website' => ['contact.website', 'location', 'contact.website', 'website'],
            'booking_links' => ['contact.booking_links', 'place_actions', 'contact.booking_url', 'booking'],
            'primary_category' => ['categories.primary', 'location', 'categories.primary', 'primary_category'],
            'additional_categories' => ['categories.additional', 'location', 'categories.additional', 'additional_categories'],
            'services' => ['services.configured', 'service_list', null, 'services'],
            'regular_hours' => ['operations.regular_hours', 'location', 'operations.work_time', 'opening_hours'],
            'owner_photos' => ['media.owner_uploaded_count', 'media', null, null],
            'public_photos' => ['media.public_photo_count', null, 'media.photo_count', null],
            'rating' => ['reputation.rating', null, 'reputation.rating', null],
            'public_review_total' => ['reputation.public_review_total', null, 'reputation.review_total', null],
        ];

        foreach ($fields as $name => [$path, $part, $publicField, $ownerKey]) {
            $value = data_get($context, $path);
            $fromConnected = $snapshot !== null && $part !== null;
            $status = match (true) {
                $fromConnected && ! $read($part) => 'unknown',
                $value === 0 => 'zero',
                $value === [] || ($value === null && $fromConnected) => 'empty',
                $value === null => ($public[$publicField] ?? null) === 'not_returned' ? 'not_returned' : 'unknown',
                default => 'known',
            };

            if ($status !== 'unknown' && $status !== 'not_returned') {
                $stale = $fromConnected ? (bool) $snapshot->expires_at?->isPast()
                    : ($public[$publicField] ?? null) === 'retained';
                $status = $stale ? 'stale' : (in_array($name === 'regular_hours' ? 'opening_hours' : $name, $conflicts, true) ? 'conflicting' : $status);
            }
            $rows[$name] = ($fromConnected ? $connected : $listing) + ['status' => $status]
                + ($ownerKey !== null && isset($owner[$ownerKey]) ? ['owner_confirmed_at' => $owner[$ownerKey]['confirmed_at']] : []);
        }
        $rows['website_services'] = ['source' => 'business_website', 'ref' => data_get($website, 'url'), 'observed_at' => data_get($website, 'observed_at'), 'expires_at' => data_get($website, 'fresh_until'),
            'status' => $website === null ? 'unknown' : ($context['services']['website_supported'] === [] ? 'empty' : 'known')];

        return $rows;
    }

    /** Changes only when the business, the owner's answers or the state of a fact changes, never with a timestamp. */
    private function fingerprint(array $context): string
    {
        $stable = Arr::except($context, ['evidence', 'freshness', 'provenance', 'fingerprint']);
        $stable['states'] = array_map(fn (array $row): string => $row['status'], $context['provenance']);
        $stable['website'] = Arr::except((array) $stable['website'], ['observed_at']);
        // Preparing a draft is Greplio's own work, not a change in the business.
        unset($stable['reputation']['reply_drafts_waiting'], $stable['reputation']['connected_reviews_unanswered']);
        $stable['owner_confirmed_facts'] = array_map(fn (array $fact): mixed => $fact['value'], (array) $stable['owner_confirmed_facts']);

        return hash('sha256', (string) json_encode($this->ordered($stable)));
    }

    private function ordered(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map($this->ordered(...), $value);
        array_is_list($value) ? sort($value) : ksort($value);

        return $value;
    }

    /** Only a connected business has a configured profile. */
    public function connectedSnapshot(Location $location): ?ProfileSnapshot
    {
        return $location->isGoogleConnected()
            ? $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first()
            : null;
    }

    /** @return ?array<string, mixed> the newest website reading, while it may still be used */
    public function websiteEvidence(Location $location): ?array
    {
        $fact = BusinessFact::query()->whereBelongsTo($location)->where('key', WebsiteEvidenceService::FACT)->current()->first();

        return $fact === null || $fact->retention_expires_at?->isPast() ? null : (array) $fact->value + ['fresh_until' => $fact->fresh_until?->toIso8601String()];
    }

    /**
     * The newest thing the owner said under each key, while it still holds. A later
     * provider reading supersedes the current fact but never removes this answer.
     *
     * @return array<string, array{value: mixed, confirmed_at: ?string}>
     */
    public function ownerConfirmed(Location $location): array
    {
        return BusinessFact::query()->whereBelongsTo($location)->where('source_type', BusinessFact::CUSTOMER_CONFIRMED)
            ->orderByDesc('version')->get()->unique('key')
            ->filter(fn (BusinessFact $fact): bool => $fact->fresh_until === null || $fact->fresh_until->isFuture())
            ->filter(fn (BusinessFact $fact): bool => ! in_array(data_get($fact->value, 'value'), ['later', 'not_sure'], true) && ! str_starts_with($fact->key, 'intelligence'))
            ->mapWithKeys(fn (BusinessFact $fact): array => [$fact->key => ['value' => $fact->value, 'confirmed_at' => $fact->confirmed_at?->toIso8601String()]])
            ->all();
    }

    /** Services the business can safely be said to offer. @return array<int, string> */
    public function offeredServices(Location $location): array
    {
        $configured = $this->names((array) data_get($this->connectedSnapshot($location)?->normalized, 'service_items', []));
        $confirmed = $this->confirmedServices($location, $this->ownerConfirmed($location));

        return $this->without([...$configured, ...$confirmed['offered']], $confirmed['declined']);
    }

    /** @return array<int, string> services the owner said they do not offer */
    public function declinedServices(Location $location): array
    {
        $confirmed = $this->confirmedServices($location, $this->ownerConfirmed($location));

        return $this->without(app(ServiceAliases::class)->terms($location, $confirmed['declined']), $confirmed['offered']);
    }

    /**
     * @param  array<int, string>  $names
     * @param  array<int, string>  $declined
     * @return array<int, string>
     */
    public function without(array $names, array $declined): array
    {
        $declined = array_map($this->wordKey(...), $declined);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => ! in_array($this->wordKey($name), $declined, true))));
    }

    /**
     * The part of the context a task needs to respect what the owner said, without the whole document.
     *
     * @return array{primary_category: ?string, configured_services: array<int, string>, offered_services: array<int, string>, declined_services: array<int, string>, declined_but_listed: array<int, string>, objectives: array<mixed>, operational_constraints: array<mixed>}
     */
    public function ownerProjection(Location $location, ?array $context = null): array
    {
        $context ??= $this->build($location);

        return [
            'primary_category' => $context['categories']['primary'],
            'configured_services' => (array) $context['services']['configured'],
            'offered_services' => $context['services']['offered'],
            'declined_services' => $context['services']['declined_terms'],
            'declined_but_listed' => $context['services']['declined_but_listed'],
            'objectives' => (array) $context['objectives'],
            'operational_constraints' => (array) $context['operational_constraints'],
        ];
    }

    /**
     * Whether wording names one of these services: as a phrase, or with all of its words close
     * together in one sentence ("whiten your teeth" names teeth whitening).
     *
     * @param  array<int, string>  $services
     */
    public function mentionsAny(string $text, array $services): bool
    {
        $sentences = array_values(array_filter(array_map($this->folded(...), preg_split('/[.!?;\n]+/u', $text) ?: [])));

        $exact = array_values(array_filter(array_map(fn (string $s): string => $this->folded($s, verbs: false), preg_split('/[.!?;\n]+/u', $text) ?: [])));

        foreach ($services as $service) {
            $phrase = $this->folded($service);
            $words = $this->significant($phrase);

            // "Cleaning" alone is not "clean": a single word is compared without that shortcut.
            if (count($words) === 1) {
                $single = $this->folded($service, verbs: false);
                if (collect($exact)->contains(fn (string $sentence): bool => str_contains(" {$sentence} ", " {$single} "))) {
                    return true;
                }

                continue;
            }

            if ($words === []) {
                continue;
            }
            foreach ($sentences as $sentence) {
                if (str_contains(" {$sentence} ", " {$phrase} ")) {
                    return true;
                }
                $tokens = explode(' ', $sentence);
                $width = count($words) + 3;

                for ($start = 0; $start < count($tokens); $start++) {
                    if (array_diff($words, array_slice($tokens, $start, $width)) === []) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** One spelling for comparing service wording: accents, punctuation, plurals and "-ing" forms do not matter. */
    public function folded(string $text, bool $verbs = true): string
    {
        $plain = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize(mb_strtolower($text), \Normalizer::FORM_D));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(fn (string $word): string => $this->stem($word, $verbs), $words));
    }

    private function stem(string $word, bool $verbs): string
    {
        $word = ['teeth' => 'tooth', 'feet' => 'foot', 'children' => 'child'][$word] ?? $word;
        $word = match (true) {
            mb_strlen($word) < 4 || str_ends_with($word, 'ss') => $word,
            str_ends_with($word, 'ies') => mb_substr($word, 0, -3).'y',
            preg_match('/(?:ch|sh|x|ss)es$/', $word) === 1 => mb_substr($word, 0, -2),
            str_ends_with($word, 's') => mb_substr($word, 0, -1),
            default => $word,
        };

        return $verbs && mb_strlen($word) >= 7 && str_ends_with($word, 'ing') ? mb_substr($word, 0, -3) : $word;
    }

    /** @return array<int, string> the words that carry the meaning */
    private function significant(string $folded): array
    {
        return array_values(array_diff(explode(' ', $folded), ['', 'a', 'an', 'the', 'of', 'for', 'and', 'your', 'our', 'service', 'de', 'del', 'la', 'el', 'le', 'des', 'di', 'do', 'da']));
    }

    /** The same words in any order are the same service. */
    private function wordKey(string $name): string
    {
        $words = $this->significant($this->folded($name));
        sort($words);

        return implode(' ', $words);
    }

    /**
     * @param  array<string, array{value: mixed, confirmed_at: ?string}>  $owner
     * @return array{offered: array<int, string>, declined: array<int, string>}
     */
    private function confirmedServices(Location $location, array $owner): array
    {
        $decisions = GrowthOpportunityDecision::query()->where('location_id', $location->getKey())->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'service')->whereNull('superseded_at')->get();
        $listed = [...(array) data_get($owner, 'owner_list:services.value.value', []), ...(array) data_get($owner, 'services.value.items', [])];
        $text = data_get($owner, 'services.value.text');

        $declined = $decisions->filter->declinesService()->pluck('subject_key')->values()->all();

        return [
            // A "no" is the later, explicit answer and wins over an earlier list.
            'offered' => $this->without(array_values(array_filter([
                ...$this->names($listed),
                ...(is_string($text) ? array_map(trim(...), preg_split('/[,;\n]+/', $text)) : []),
                ...$decisions->filter->confirmsService()->pluck('subject_key')->all(),
            ])), $declined),
            'declined' => $declined,
        ];
    }

    /**
     * @param  array<int, string>  $candidates
     * @return array<int, string>
     */
    private function mentionedInReviews(Location $location, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }
        $text = mb_strtolower(BusinessPublicReview::query()->where('location_id', $location->getKey())->latest('published_at')->limit(100)->pluck('review_text')->implode("\n"));

        return array_values(array_unique(array_filter($candidates, fn (string $name): bool => $text !== '' && str_contains($text, mb_strtolower($name)))));
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, string>
     */
    private function names(array $rows): array
    {
        return array_values(array_unique(array_filter(array_map(function (mixed $row): string {
            if (is_string($row)) {
                return trim($row);
            }
            $type = (string) data_get($row, 'structuredServiceItem.serviceTypeId');

            return trim((string) (data_get($row, 'displayName')
                ?: data_get($row, 'freeFormServiceItem.label.displayName')
                ?: data_get($row, 'name')
                ?: ($type === '' ? '' : Str::of($type)->after(':')->replace('_', ' ')->ucfirst())));
        }, $rows))));
    }

    /** @param  array<string, mixed>  $address */
    private function address(array $address): ?string
    {
        $parts = array_filter([...(array) ($address['addressLines'] ?? []), $address['locality'] ?? null, $address['postalCode'] ?? null]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * @param  array<string, mixed>  $hours
     * @return array<string, array<int, string>>
     */
    private function authorizedHours(array $hours): array
    {
        $days = [];

        foreach ((array) ($hours['periods'] ?? []) as $period) {
            $days[strtolower((string) data_get($period, 'openDay'))][] = $this->clock((array) data_get($period, 'openTime'), 'hours', 'minutes')
                .'-'.$this->clock((array) data_get($period, 'closeTime'), 'hours', 'minutes');
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $timetable
     * @return array<string, array<int, string>>
     */
    private function publicHours(array $timetable): array
    {
        $days = [];

        foreach ($timetable as $day => $periods) {
            foreach ((array) $periods as $period) {
                $days[strtolower((string) $day)][] = $this->clock((array) data_get($period, 'open'), 'hour', 'minute')
                    .'-'.$this->clock((array) data_get($period, 'close'), 'hour', 'minute');
            }
        }

        return $days;
    }

    /** @param  array<string, mixed>  $time */
    private function clock(array $time, string $hour, string $minute): string
    {
        return sprintf('%02d:%02d', (int) ($time[$hour] ?? 0), (int) ($time[$minute] ?? 0));
    }

    /**
     * Only values both sources hold can disagree; a missing one is not a conflict.
     *
     * @param  array<string, mixed>  $authorized
     * @param  array<string, mixed>  $public
     * @return array<int, array{field: string, connected_profile: mixed, public_listing: mixed}>
     */
    public function discrepancies(array $authorized, array $public): array
    {
        $plain = fn (?string $value): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $value));
        $host = fn (?string $url): string => (string) preg_replace('/^www\./', '', mb_strtolower((string) parse_url((string) $url, PHP_URL_HOST)));
        // Country prefixes differ between the two sources.
        $number = fn (?string $value): string => substr((string) preg_replace('/\D+/', '', (string) $value), -9);
        $rows = [
            'name' => [data_get($authorized, 'business_name'), data_get($public, 'name'), $plain],
            'phone' => [data_get($authorized, 'primary_phone'), data_get($public, 'contact.phone'), $number],
            'website' => [data_get($authorized, 'website'), data_get($public, 'contact.website'), $host],
            'primary_category' => [data_get($authorized, 'primary_category.displayName'), data_get($public, 'categories.primary'), $plain],
        ];
        $found = [];

        foreach ($rows as $field => [$ours, $theirs, $normalize]) {
            if (filled($ours) && filled($theirs) && $normalize((string) $ours) !== $normalize((string) $theirs)) {
                $found[] = ['field' => $field, 'connected_profile' => $ours, 'public_listing' => $theirs];
            }
        }
        $ours = $this->authorizedHours((array) data_get($authorized, 'regular_hours', []));
        $theirs = $this->publicHours((array) data_get($public, 'operations.work_time', []));
        ksort($ours);
        ksort($theirs);

        if ($ours !== [] && $theirs !== [] && $ours !== $theirs) {
            $found[] = ['field' => 'opening_hours', 'connected_profile' => $ours, 'public_listing' => $theirs];
        }

        return $found;
    }
}
