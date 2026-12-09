# DataForSEO JSON field inventory

Status: live-verified inventory derived from the retained Section 03B US pilot
responses (`greplio-section-03b-live-us-dataforseo-pilot/evidence/`) and the
Section 03C/03C.1/03C.2 keyword evidence. Documented-only fields are marked
separately and are never presented as live capability.

Date: 2026-12-09.

## Rules of the inventory

Every endpoint below distinguishes:

- **Live-verified** — the exact field appeared in a retained sanitized response.
- **Documented** — described by current DataForSEO documentation but not yet
  observed in retained evidence.
- **Observed value** — the field was present with a meaningful value.
- **Confirmed empty** — the provider returned an explicit `null`/empty value.
- **Unknown** — the field was absent from the normalized payload and no claim
  can be made.

A missing or null provider property is never automatically converted into a
confirmed empty value or a profile defect. Zero is distinct from missing.

## Shared task envelope (all endpoints)

| JSON path | Type | Meaning | Null/empty semantics |
| --- | --- | --- | --- |
| `version` | string | API version | always present |
| `status_code` | int | 20000 = ok, 20100 = task created | error code otherwise |
| `status_message` | string | human message | present |
| `time` | string | provider processing time | present |
| `cost` | number | task fee in USD | present; `0` for task_get polls |
| `tasks[].id` | string | task identifier | present on task_post |
| `tasks[].status_code` | int | task status | 20100 = queued, 20000 = done |
| `tasks[].data` | object | echoed request parameters | present |
| `tasks[].result` | array | result rows | `null` when task still queued |

## 1. business_data/google/my_business_info/live

Live. Cost observed: $0.0054/task. One result per task.

| JSON path | Type | Meaning | Observed / null-empty semantics |
| --- | --- | --- | --- |
| `result[0].items[].title` | string | public business name | observed |
| `result[0].items[].original_title` | string\|null | unedited title | null when same |
| `result[0].items[].description` | string | public description | observed; can be absent for some businesses |
| `result[0].items[].category` | string | primary category label | observed |
| `result[0].items[].category_ids` | array\|null | category identifiers | null in observed data — not a defect |
| `result[0].items[].additional_categories[]` | string[] | additional category labels | observed (9 for Downtown Dental) |
| `result[0].items[].cid` | string | customer id | observed |
| `result[0].items[].feature_id` | string | hex feature id | observed |
| `result[0].items[].address` | string | full address | observed |
| `result[0].items[].address_info.{borough,address,city,zip,region,country_code}` | object | structured address | observed |
| `result[0].items[].place_id` | string | place id | observed |
| `result[0].items[].phone` | string | public phone | observed |
| `result[0].items[].url` | string | public website | observed; DataForSEO key is `url`, not `website` |
| `result[0].items[].contact_url` | string | booking/contact link | observed |
| `result[0].items[].book_online_url` | string | booking link | observed |
| `result[0].items[].domain` | string | normalized domain | observed |
| `result[0].items[].logo` | string\|null | logo image url | observed or null |
| `result[0].items[].main_image` | string\|null | primary image url | observed or null |
| `result[0].items[].total_photos` | int | public photo count | observed (explicit zero is possible) |
| `result[0].items[].snippet` | string | address snippet | observed |
| `result[0].items[].latitude` / `longitude` | float | coordinates | observed |
| `result[0].items[].is_claimed` | bool | claimed flag | observed |
| `result[0].items[].questions_and_answers_count` | int\|null | Q&A count | null in observed data |
| `result[0].items[].attributes.available_attributes` | object | grouped available attributes (e.g. `accessibility[]`) | observed; previously ignored by normalizer |
| `result[0].items[].attributes.unavailable_attributes` | object\|null | unavailable attributes | null in observed data |
| `result[0].items[].place_topics` | object | review-derived topic counts | observed but not yet consumed |
| `result[0].items[].rating.{rating_type,value,votes_count,rating_max}` | object | rating + review count | observed |
| `result[0].items[].rating_distribution.{1..5}` | object | star distribution | observed |
| `result[0].items[].people_also_search` | object\|null | related searches | null in observed data |
| `result[0].items[].work_time.work_hours.timetable.{day}[].{open,close}.{hour,minute}` | object | opening hours | observed; day keys are `null` when closed |
| `result[0].items[].work_time.current_status` | string | current open/closed | observed |
| `result[0].items[].popular_times` | object\|null | busy hours | null in observed data |
| `result[0].items[].local_business_links` | object\|null | profile links | null in observed data |
| `result[0].items[].services` | array\|null | public services | null in observed data — not a defect |

Discarded or under-used fields with deterministic value: `place_topics`,
`popular_times`, `local_business_links`, `people_also_search`,
`questions_and_answers_count`, `logo`, `main_image`, `rating_distribution`,
`book_online_url`, `contact_url`, `is_claimed`.

### Services, attributes, people-also-search and pricing (owner example, 2026-12-09)

The owner-supplied live example confirmed these additional structures:

- `services[]` is an array of `{category, title, snippet, price}` where `price`
  is `{current, regular, max_value, currency, is_price_range, displayed_price}`.
  `category` is the service category label, `title` the service name, `snippet`
  the business-provided description.
- `attributes.available_attributes` is a nested object grouped by section
  (`from_the_business`, `service_options`, `accessibility`, `planning`, ...);
  `attributes.unavailable_attributes` is `null` when none are reported.
- `people_also_search[]` is `{cid, feature_id, title, rating}` — informational
  related searches, not verified competitors.
- `place_topics` is review-mention keyword counts — informational customer
  themes, not verified services.
- `rating_distribution` is `{1..5}` star counts; reconcile against
  `rating.votes_count`.
- `popular_times`, `local_business_links`, `contact_url`, `book_online_url`,
  `feature_id`, `price_level`, `hotel_rating` and `datetime` are also returned.

Normalization now persists these fields on the canonical public observation
(`normalizedBusiness` and `PublicBusinessObservationService`) and exposes them
to the deterministic evaluator as `profile.services`, `profile.services.price`,
`profile.services_missing_description`, `profile.services.currency_inconsistent`,
`profile.rating.distribution_reconciles`, `profile.people_also_search`,
`profile.popular_times`, `profile.contact_url`, `profile.book_online_url`,
`profile.feature_id`, `profile.main_image` and `profile.logo`.

`people_also_search` entries are never promoted to competitor evidence, and
`place_topics` entries are never promoted to services.

## 2. business_data/google/reviews/task_post + task_get

Live. task_post cost observed: $0.00075/task; task_get cost: $0. Poll transient
40601/40602 until ready.

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].rating.{rating_type,value,votes_count,rating_max}` | object | aggregate rating | observed |
| `result[0].reviews_count` | int | total reviews | observed |
| `result[0].items[].review_text` | string | review text | observed |
| `result[0].items[].original_review_text` | string\|null | untranslated text | null |
| `result[0].items[].original_language` | string | review language | observed |
| `result[0].items[].time_ago` | string | relative time | observed |
| `result[0].items[].timestamp` | string | review timestamp (UTC) | observed |
| `result[0].items[].rating.value` | int | star rating | observed |
| `result[0].items[].photos_count` | int\|null | attached photos | null in observed data |
| `result[0].items[].local_guide` | bool | Local Guide flag | observed |
| `result[0].items[].profile_name` | string | reviewer name | observed |
| `result[0].items[].profile_url` | string | reviewer url | observed |
| `result[0].items[].review_url` | string | review url | observed |
| `result[0].items[].profile_image_url` | string\|null | avatar | observed |
| `result[0].items[].owner_answer` | string\|null | owner reply | observed or null |
| `result[0].items[].owner_time_ago` | string | reply relative time | observed or null |
| `result[0].items[].owner_timestamp` | string | reply timestamp | observed or null |
| `result[0].items[].review_id` | string | stable review id | observed; dedupe key |
| `result[0].items[].images` | array\|null | review images | null in observed data |
| `result[0].items[].review_highlights` | array\|null | highlights | null in observed data |

Deterministic metrics derivable: review count, sampled response rate, sampled
response delay, latest review age, duplicate review ids, unanswered review count.
Completeness: a depth-10 sample does not establish the complete response rate.

## 3. business_data/google/my_business_updates/task_post + task_get

Live. task_post cost observed: $0.00225/task. No-result responses are status
40102 with `result` present (a valid not-found, not a failure).

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].items[].type` | string | `google_business_post` | observed |
| `result[0].items[].author` | string | business name | observed |
| `result[0].items[].snippet` | string | short text | observed |
| `result[0].items[].post_text` | string | full post text | observed |
| `result[0].items[].url` | string | post url | observed |
| `result[0].items[].images_url` | string\|null | image url | observed or null |
| `result[0].items[].post_date` | string | display date | observed |
| `result[0].items[].timestamp` | string | post timestamp (UTC) | observed |
| `result[0].items[].links[]` | array | link elements with title/url | observed |

Deterministic metrics derivable: post count, latest post age, repeated post
text, missing images/links. "No posts returned" does not prove the business
never posted.

## 4. serp/google/maps/live/advanced

Live. Cost observed: $0.002/task. Depth 100 returned 100 items.

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].items[].type` | string | `maps_search` | observed |
| `result[0].items[].rank_group` / `rank_absolute` | int | ranking position | observed; used for visibility |
| `result[0].items[].title` | string | listing title | observed |
| `result[0].items[].place_id` / `cid` | string | identifiers | observed; used for identity matching |
| `result[0].items[].address` / `address_info` | string/object | address | observed |
| `result[0].items[].rating.{value,votes_count}` | object | rating | observed |
| `result[0].items[].category` / `additional_categories[]` | string/array | categories | observed |
| `result[0].items[].phone` / `url` | string | contact | observed |
| `result[0].items[].main_image` / `total_photos` | string/int | media | observed |
| `result[0].items[].is_claimed` | bool | claimed | observed |
| `result[0].items[].local_justifications` | array\|null | justifications | observed or null |

Deterministic metrics derivable: target rank_group/rank_absolute, top-3/top-10
coverage across sampled points, competitor discovery and peer statistics.
Observations are sampled coordinates, never a universal ranking.

## 5. dataforseo_labs/google/keyword_ideas/live

Live. Cost observed: $0.0144/task. Country-level dataset.

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].items[].keyword` | string | keyword | observed |
| `result[0].items[].keyword_info.search_volume` | int | national monthly volume | observed; national, not local |
| `result[0].items[].keyword_info.cpc` | float | cost per click | observed |
| `result[0].items[].keyword_info.competition` / `competition_level` | float/string | competition | observed |
| `result[0].items[].keyword_info.monthly_searches[]` | array | 12-month history | observed |
| `result[0].items[].keyword_properties.is_another_language` | bool | language flag | observed |
| `result[0].items[].keyword_properties.detected_language` | string | detected language | observed |
| `result[0].items[].keyword_properties.keyword_difficulty` | number | difficulty | observed |
| `result[0].items[].search_intent_info.main_intent` | string | dominant intent | observed |
| `result[0].items[].serp_info` / `avg_backlinks_info` / `clickstream_keyword_info` | object | extra datasets | observed; not consumed |

The documented `filters` parameter was rejected live ("Invalid Field:
'filters'"), so filtering happens deterministically in application code.

## 6. keywords_data/google_ads/search_volume/live

Live. Cost observed: $0.09/request. City-level when a city code is supplied.

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].items[].keyword` | string | keyword | observed |
| `result[0].items[].search_volume` | int | city-level monthly volume | local demand |
| `result[0].items[].competition` | string/float | competition | observed |
| `result[0].items[].competition_index` | int | competition index | observed |
| `result[0].items[].cpc` | float | cost per click | observed |
| `result[0].items[].monthly_searches[]` | array | history | observed |

Location catalogue: GET `/v3/keywords_data/google_ads/locations`; Chicago city
code 1016367. Labs and Ads catalogues are separate. National Labs volume is
never presented as local demand.

## 7. ai_optimization/llm_mentions/search/live

Live. Cost observed: $0.11/request.

| JSON path | Type | Meaning | Notes |
| --- | --- | --- | --- |
| `result[0].items[].platform` | string | platform (google) | observed |
| `result[0].items[].model_name` | string | `google_ai_overview` | observed |
| `result[0].items[].question` | string | observed query | observed |
| `result[0].items[].answer` | string | AI answer text | observed |
| `result[0].items[].sources[]` / `search_results[]` | array | citations | observed |
| `result[0].items[].ai_search_volume` / `monthly_searches[]` | number/array | demand | observed |
| `result[0].items[].first_response_at` / `last_response_at` | string | timestamps | observed |
| `result[0].items[].brand_entities[]` / `fan_out_queries[]` | array | entities | observed |

## 8. serp/google/organic/task_post + task_get and serp/ai_summary

Retained evidence only: the organic SERP task supplies the task id required by
`serp/ai_summary`. The observed 03B organic retrieval failure and the incorrect
AI Summary extraction remain recorded for a future research milestone; the
complete SERP AI Summary pipeline is not accepted.

## 9. business_data/business_listings/search/live

Implemented in `DataForSeoClient` (cost not re-verified in retained 03B
evidence). Returns keyword-scoped directory listings used for competitor and
peer discovery. Marked documented-until-reverified; do not present its fields
as live-verified.

## Cross-endpoint normalization notes

- DataForSEO uses `url`, not `website`.
- DataForSEO uses `work_time.work_hours.timetable`, not a top-level `work_hours`.
- `rating.value` and `rating.votes_count` are the rating/review-count source.
- `additional_categories` and `attributes.available_attributes` were previously
  ignored and are now mapped.
- `title` is the business name key in maps/my_business_info items.

Mapping corrections (2026-12-09, owner RustyBrick example): connected opening
hours read `work_time.work_hours.timetable`; public review count resolves
`rating.votes_count ?? review_count`; accessibility resolves both
`attributes.available_attributes.accessibility` and
`available_attributes.accessibility`; public and authorized service lists are
kept separate.

Downstream deterministic consumers of this inventory:
`DeterministicAuditEvaluator`, `LocalVisibilityService`,
`ProspectReportService::competitors()`, `ComprehensiveProfileAuditService`,
and `ProfileCapabilityRegistry`. AI consumers receive only the compact
normalized evidence, never the raw provider JSON.
