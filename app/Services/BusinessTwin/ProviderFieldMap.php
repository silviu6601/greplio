<?php

namespace App\Services\BusinessTwin;

/**
 * Where every provider field ends up. A field not listed here is kept with the
 * original response and reported as unmapped, never silently dropped.
 *
 * States: fact (normalized and used), evidence (kept, not used as a business fact),
 * sensitive (kept, restricted), ignored (transport or ranking noise), unmapped.
 */
class ProviderFieldMap
{
    public const VERSION = 1;

    /** Retention of each source. */
    public const RETENTION = [
        'dataforseo' => 'Original envelope 30 days (BUSINESS_TWIN_RAW_RETENTION_DAYS); parsed results and Twin versions kept until the location is removed. Open: provider terms not reviewed.',
        'bundle_social' => 'Google content: snapshots, facts and connected reviews expire within 30 days unless read again.',
    ];

    /**
     * @return array<string, array<string, array{0: string, 1: ?string, 2: string}>> source => provider path => [state, context path, note]
     */
    public function all(): array
    {
        $fact = fn (string $path, string $note = ''): array => ['fact', $path, $note];
        $kept = fn (string $note = ''): array => ['evidence', null, $note];
        $noise = ['ignored', null, 'Search result position, not about the business'];

        return [
            'dataforseo:my_business_info' => [
                'title' => $fact('identity.name'), 'description' => $fact('business_information.public_description'), 'category' => $fact('categories.public_primary'),
                'additional_categories' => $fact('categories.public_additional'), 'category_ids' => $kept(), 'phone' => $fact('contact.public_phone'),
                'url' => $fact('contact.public_website'), 'domain' => $kept(), 'contact_url' => $fact('contact.contact_url'), 'book_online_url' => $fact('contact.public_booking_link'),
                'address' => $fact('business_information.public_address'), 'address_info' => $fact('business_information.country', 'Country only; city and postal code kept'),
                'latitude' => $fact('business_information.coordinates'), 'longitude' => $fact('business_information.coordinates'),
                'rating' => $fact('reputation.rating', 'Also the review total'), 'rating_distribution' => $kept(), 'work_time' => $fact('operations.public_hours'),
                'is_claimed' => $fact('business_information.publicly_claimed', 'Not the same as verification or management'), 'attributes' => $fact('attributes.public'),
                'total_photos' => $fact('media.public_photo_count'), 'services' => $fact('services.publicly_observed'), 'place_id' => $fact('identity.place_id'),
                'cid' => $kept('Twin identity'), 'feature_id' => $kept('Twin identity'), 'original_title' => $kept(), 'snippet' => $kept(), 'logo' => $kept(), 'main_image' => $kept(),
                'popular_times' => $kept(), 'place_topics' => $kept('Review topics, not yet used'), 'people_also_search' => $kept('Competitor candidates, not yet used'),
                'price_level' => $kept(), 'hotel_rating' => $kept('Hotels only'), 'local_business_links' => $kept('Ordering and menu links, not yet used'),
                'questions_and_answers_count' => $kept(), 'contributor_url' => ['sensitive', null, 'Contributor profile link'], 'directory' => $kept(), 'is_directory_item' => $kept(),
                'type' => $noise, 'rank_group' => $noise, 'rank_absolute' => $noise, 'position' => $noise, 'xpath' => $noise,
            ],
            'dataforseo:reviews' => [
                'review_id' => $fact('reputation.public_reviews_held'), 'rating' => $fact('reputation.rating'), 'review_text' => $kept('Review evidence table'),
                'original_review_text' => $kept(), 'original_language' => $kept(), 'timestamp' => $kept('Publication time'), 'owner_answer' => $kept('Public owner reply'),
                'original_owner_answer' => $kept(), 'owner_timestamp' => $kept(), 'review_highlights' => $kept(), 'profile_name' => ['sensitive', null, 'Reviewer name, not copied to the Twin'],
                'profile_url' => ['sensitive', null, 'Not copied'], 'profile_image_url' => ['sensitive', null, 'Not copied'], 'local_guide' => ['sensitive', null, 'Not copied'],
                'reviews_count' => ['sensitive', null, "The reviewer's own review count"], 'photos_count' => ['sensitive', null, 'Not copied'], 'review_url' => $kept(),
                'time_ago' => $noise, 'type' => $noise, 'rank_group' => $noise, 'rank_absolute' => $noise, 'position' => $noise, 'xpath' => $noise, 'images' => $kept(),
            ],
            'bundle_social:profile' => [
                'business_name' => $fact('identity.name'), 'description' => $fact('business_information.description'), 'website' => $fact('contact.website'),
                'primary_phone' => $fact('contact.phone'), 'additional_phones' => $fact('contact.additional_phones'), 'address' => $fact('business_information.address'),
                'coordinates' => $kept('Public coordinates are used'), 'service_area' => $fact('business_information.service_area'), 'opening_date' => $kept(),
                'relationship_data' => $kept(), 'primary_category' => $fact('categories.primary', 'serviceTypes are suggestions'), 'secondary_categories' => $fact('categories.additional'),
                'regular_hours' => $fact('operations.regular_hours'), 'special_hours' => $fact('operations.special_hours'), 'more_hours' => $kept(),
                'current_attributes' => $fact('attributes.set_on_google'), 'available_attributes' => $fact('attributes.available_for_category_count', 'Availability is not a fact about the business'),
                'available_attributes_lookup' => $noise, 'available_attributes_next_page_token' => $noise, 'attribute_catalog_complete' => $noise,
                'service_items' => $fact('services.configured'), 'media_items' => $kept(), 'media_count' => $fact('media.owner_uploaded_count'), 'media_next_page_token' => $noise,
                'food_menus' => $fact('operations.food_menus'), 'category_validation' => $kept(), 'search_keywords' => $fact('search_intelligence.google_search_terms'),
                'place_actions' => $fact('contact.booking_links'), 'open_status' => $fact('business_information.open_status'), 'metadata' => $kept('Place ID, maps link and editing permissions'),
                'reviews' => $kept('Imported separately'), 'performance' => $kept('Used by Performance'), 'field_observations' => $kept('Presence of each requested field'),
            ],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $row  one item as received
     * @return array<int, array{path: string, state: string, maps_to: ?string, returned: string, note: string}>
     */
    public function coverage(string $source, array $row): array
    {
        $known = $this->all()[$source] ?? [];
        $paths = array_values(array_unique([...array_keys($known), ...array_keys($row)]));

        return array_map(function (string|int $path) use ($known, $row): array {
            [$state, $target, $note] = $known[$path] ?? ['unmapped', null, 'Kept with the original response; needs investigation'];
            $value = $row[$path] ?? null;

            return [
                'path' => (string) $path, 'state' => $state, 'maps_to' => $target,
                'returned' => ! array_key_exists($path, $row) || $value === null ? 'not_returned' : ($value === [] || $value === '' ? 'empty' : 'returned'),
                'note' => $note,
            ];
        }, $paths);
    }
}
