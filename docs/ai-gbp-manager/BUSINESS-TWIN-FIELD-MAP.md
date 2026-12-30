# Business Twin field mapping (version 1)

Generated from `ProviderFieldMap`. Advanced → Business Twin JSON → Field mapping coverage shows the same rows against the newest stored response (administrators only).

States: fact = normalized and usable by AI; evidence = kept, not a business fact; sensitive = restricted; ignored = transport or ranking noise. A field not listed is reported as `unmapped`.

Meaning of values: `not_returned` = the source did not send it (unknown); `empty` = sent and empty; in the connected profile an omitted field that was requested means not set on Google; a failed part of the read is unknown. Authority: the connected profile says what is configured, the public listing says what was observed, the owner says what is offered, the website and reviews only suggest.

## dataforseo:my_business_info

Retention: Original envelope 30 days (BUSINESS_TWIN_RAW_RETENTION_DAYS); parsed results and Twin versions kept until the location is removed. Open: provider terms not reviewed.

| Provider path | State | Context path | Note |
|---|---|---|---|
| `title` | fact | `identity.name` | - |
| `description` | fact | `business_information.public_description` | - |
| `category` | fact | `categories.public_primary` | - |
| `additional_categories` | fact | `categories.public_additional` | - |
| `category_ids` | evidence | - | - |
| `phone` | fact | `contact.public_phone` | - |
| `url` | fact | `contact.public_website` | - |
| `domain` | evidence | - | - |
| `contact_url` | fact | `contact.contact_url` | - |
| `book_online_url` | fact | `contact.public_booking_link` | - |
| `address` | fact | `business_information.public_address` | - |
| `address_info` | fact | `business_information.country` | Country only; city and postal code kept |
| `latitude` | fact | `business_information.coordinates` | - |
| `longitude` | fact | `business_information.coordinates` | - |
| `rating` | fact | `reputation.rating` | Also the review total |
| `rating_distribution` | evidence | - | - |
| `work_time` | fact | `operations.public_hours` | - |
| `is_claimed` | fact | `business_information.publicly_claimed` | Not the same as verification or management |
| `attributes` | fact | `attributes.public` | - |
| `total_photos` | fact | `media.public_photo_count` | - |
| `services` | fact | `services.publicly_observed` | - |
| `place_id` | fact | `identity.place_id` | - |
| `cid` | evidence | - | Twin identity |
| `feature_id` | evidence | - | Twin identity |
| `original_title` | evidence | - | - |
| `snippet` | evidence | - | - |
| `logo` | evidence | - | - |
| `main_image` | evidence | - | - |
| `popular_times` | evidence | - | - |
| `place_topics` | evidence | - | Review topics, not yet used |
| `people_also_search` | evidence | - | Competitor candidates, not yet used |
| `price_level` | evidence | - | - |
| `hotel_rating` | evidence | - | Hotels only |
| `local_business_links` | evidence | - | Ordering and menu links, not yet used |
| `questions_and_answers_count` | evidence | - | - |
| `contributor_url` | sensitive | - | Contributor profile link |
| `directory` | evidence | - | - |
| `is_directory_item` | evidence | - | - |
| `type` | ignored | - | Search result position, not about the business |
| `rank_group` | ignored | - | Search result position, not about the business |
| `rank_absolute` | ignored | - | Search result position, not about the business |
| `position` | ignored | - | Search result position, not about the business |
| `xpath` | ignored | - | Search result position, not about the business |

## dataforseo:reviews

Retention: Original envelope 30 days (BUSINESS_TWIN_RAW_RETENTION_DAYS); parsed results and Twin versions kept until the location is removed. Open: provider terms not reviewed.

| Provider path | State | Context path | Note |
|---|---|---|---|
| `review_id` | fact | `reputation.public_reviews_held` | - |
| `rating` | fact | `reputation.rating` | - |
| `review_text` | evidence | - | Review evidence table |
| `original_review_text` | evidence | - | - |
| `original_language` | evidence | - | - |
| `timestamp` | evidence | - | Publication time |
| `owner_answer` | evidence | - | Public owner reply |
| `original_owner_answer` | evidence | - | - |
| `owner_timestamp` | evidence | - | - |
| `review_highlights` | evidence | - | - |
| `profile_name` | sensitive | - | Reviewer name, not copied to the Twin |
| `profile_url` | sensitive | - | Not copied |
| `profile_image_url` | sensitive | - | Not copied |
| `local_guide` | sensitive | - | Not copied |
| `reviews_count` | sensitive | - | The reviewer's own review count |
| `photos_count` | sensitive | - | Not copied |
| `review_url` | evidence | - | - |
| `time_ago` | ignored | - | Search result position, not about the business |
| `type` | ignored | - | Search result position, not about the business |
| `rank_group` | ignored | - | Search result position, not about the business |
| `rank_absolute` | ignored | - | Search result position, not about the business |
| `position` | ignored | - | Search result position, not about the business |
| `xpath` | ignored | - | Search result position, not about the business |
| `images` | evidence | - | - |

## bundle_social:profile

Retention: Google content: snapshots, facts and connected reviews expire within 30 days unless read again.

| Provider path | State | Context path | Note |
|---|---|---|---|
| `business_name` | fact | `identity.name` | - |
| `description` | fact | `business_information.description` | - |
| `website` | fact | `contact.website` | - |
| `primary_phone` | fact | `contact.phone` | - |
| `additional_phones` | fact | `contact.additional_phones` | - |
| `address` | fact | `business_information.address` | - |
| `coordinates` | evidence | - | Public coordinates are used |
| `service_area` | fact | `business_information.service_area` | - |
| `opening_date` | evidence | - | - |
| `relationship_data` | evidence | - | - |
| `primary_category` | fact | `categories.primary` | serviceTypes are suggestions |
| `secondary_categories` | fact | `categories.additional` | - |
| `regular_hours` | fact | `operations.regular_hours` | - |
| `special_hours` | fact | `operations.special_hours` | - |
| `more_hours` | evidence | - | - |
| `current_attributes` | fact | `attributes.set_on_google` | - |
| `available_attributes` | fact | `attributes.available_for_category_count` | Availability is not a fact about the business |
| `available_attributes_lookup` | ignored | - | Search result position, not about the business |
| `available_attributes_next_page_token` | ignored | - | Search result position, not about the business |
| `attribute_catalog_complete` | ignored | - | Search result position, not about the business |
| `service_items` | fact | `services.configured` | - |
| `media_items` | evidence | - | - |
| `media_count` | fact | `media.owner_uploaded_count` | - |
| `media_next_page_token` | ignored | - | Search result position, not about the business |
| `food_menus` | fact | `operations.food_menus` | - |
| `category_validation` | evidence | - | - |
| `search_keywords` | fact | `search_intelligence.google_search_terms` | - |
| `place_actions` | fact | `contact.booking_links` | - |
| `open_status` | fact | `business_information.open_status` | - |
| `metadata` | evidence | - | Place ID, maps link and editing permissions |
| `reviews` | evidence | - | Imported separately |
| `performance` | evidence | - | Used by Performance |
| `field_observations` | evidence | - | Presence of each requested field |
