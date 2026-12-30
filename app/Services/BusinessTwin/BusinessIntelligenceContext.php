<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessFact;
use App\Models\BusinessPublicReview;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use Illuminate\Support\Str;

/**
 * One classified view of a business for every AI feature. It only reads what is
 * already stored: what Google holds, what the public sees, what the owner said and
 * what is merely suggested are never mixed.
 */
class BusinessIntelligenceContext
{
    /** Changing how evidence is classified makes earlier analyses stale. */
    public const VERSION = 2;

    public function __construct(private readonly BusinessTwinService $twin) {}

    /** @return array<string, mixed> */
    public function build(Location $location): array
    {
        $version = $this->twin->latest($location);
        $public = (array) $version?->public_profile;
        $snapshot = $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first();
        $authorized = (array) $snapshot?->normalized;
        $owner = $this->ownerConfirmed($location);
        $reviews = (array) $version?->review_summary;

        $configured = $this->names((array) data_get($authorized, 'service_items', []));
        $suggested = $this->names((array) data_get($authorized, 'primary_category.serviceTypes', []));
        $observed = $this->names((array) data_get($public, 'extra_allowed_fields.services', []));
        $confirmed = $this->confirmedServices($location, $owner);
        $mentioned = $this->mentionedInReviews($location, [...$suggested, ...$observed]);
        $known = array_map(mb_strtolower(...), [...$configured, ...$confirmed['offered'], ...$confirmed['declined']]);
        $unconfirmed = array_values(array_filter(
            array_unique([...$suggested, ...$observed, ...$mentioned]),
            fn (string $name): bool => ! in_array(mb_strtolower($name), $known, true),
        ));

        $contact = [
            'phone' => data_get($authorized, 'primary_phone') ?: data_get($public, 'contact.phone'),
            'public_phone' => data_get($public, 'contact.phone'),
            'additional_phones' => array_values((array) data_get($authorized, 'additional_phones', [])),
            'website' => data_get($authorized, 'website') ?: data_get($public, 'contact.website'),
            'booking_links' => collect((array) data_get($authorized, 'place_actions', []))->pluck('uri')->filter()->values()->all()
                ?: array_values(array_filter([data_get($public, 'contact.booking_url')])),
            'contact_url' => data_get($public, 'contact.contact_url'),
        ];

        return [
            'identity' => [
                'name' => data_get($authorized, 'business_name') ?: data_get($public, 'name') ?: $location->name,
                'place_id' => $version?->identity['place_id'] ?? null,
            ],
            'business_information' => [
                'description' => data_get($authorized, 'description') ?: data_get($public, 'description'),
                'address' => data_get($public, 'location.address') ?: $this->address((array) data_get($authorized, 'address', [])),
                'coordinates' => data_get($public, 'location.latitude') === null ? null
                    : ['latitude' => data_get($public, 'location.latitude'), 'longitude' => data_get($public, 'location.longitude')],
                'service_area' => data_get($authorized, 'service_area'),
                'country' => data_get($authorized, 'address.regionCode') ?: data_get($public, 'location.address_info.country_code'),
            ],
            'contact' => $contact,
            'categories' => [
                'primary' => data_get($authorized, 'primary_category.displayName') ?: data_get($public, 'categories.primary'),
                'additional' => $this->names((array) data_get($authorized, 'secondary_categories', [])) ?: array_values((array) data_get($public, 'categories.additional', [])),
            ],
            'services' => [
                // Null means the connected profile has not been read; an empty list means none is set.
                'configured' => $snapshot === null ? null : $configured,
                'category_suggestions' => $suggested,
                'publicly_observed' => $observed,
                'owner_confirmed' => $confirmed['offered'],
                'owner_declined' => $confirmed['declined'],
                'review_mentioned_candidates' => $mentioned,
                'unconfirmed_candidates' => $unconfirmed,
            ],
            'operations' => [
                'regular_hours' => $this->authorizedHours((array) data_get($authorized, 'regular_hours', [])),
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
                'owner_uploaded_count' => is_numeric(data_get($authorized, 'media_count')) ? (int) data_get($authorized, 'media_count') : null,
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
            'owner_confirmed_facts' => (object) collect($owner)->map(fn (array $fact): array => ['value' => $fact['value'], 'confirmed_at' => $fact['confirmed_at']])->all(),
            'uncertain_facts' => array_values(array_filter([
                data_get($reviews, 'coverage') === 'unknown' ? 'review_total' : null,
                $unconfirmed !== [] ? 'services_offered' : null,
            ])),
            'source_discrepancies' => $this->discrepancies($authorized, $public),
            'evidence' => ['twin_version' => $version?->version, 'connected_profile' => $snapshot?->uuid],
            'freshness' => [
                'public_profile_observed_at' => $version?->profile_observed_at?->toIso8601String(),
                'connected_profile_observed_at' => $snapshot?->captured_at?->toIso8601String(),
                'public_reviews_observed_at' => data_get($reviews, 'observed_at'),
            ],
        ];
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
        $snapshot = $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first();

        return array_values(array_unique([
            ...$this->names((array) data_get($snapshot?->normalized, 'service_items', [])),
            ...$this->confirmedServices($location, $this->ownerConfirmed($location))['offered'],
        ]));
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

        return [
            'offered' => array_values(array_unique(array_filter([
                ...$this->names($listed),
                ...(is_string($text) ? array_map(trim(...), preg_split('/[,;\n]+/', $text)) : []),
                ...$decisions->filter->confirmsService()->pluck('subject_key')->all(),
            ]))),
            'declined' => $decisions->filter->declinesService()->pluck('subject_key')->values()->all(),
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
