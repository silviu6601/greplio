# DataForSEO keyword API capability inventory

GROWTH-04.1.1. Maintained inventory of the DataForSEO keyword endpoints Greplio
uses or may use. Every paid call goes through `DataForSeoClient` and
`PurchaseLedger`; nothing here authorizes a live purchase. Costs below are the
client-side hold estimates used only until the provider returns the real
`tasks[].cost`; the ledger records the actual billed amount.

## Primary discovery

| Endpoint | Method in `DataForSeoClient` | Wired in | Geography | Language | Result shape | Cost estimate |
|---|---|---|---|---|---|---|
| `POST /v3/keywords_data/google_ads/keywords_for_keywords/live` | `keywordsForKeywordsLive()` | wired in `GrowthReportCollector::apiKeywordDiscovery` | Google Ads `location_code` (city or country) | `language_code` | flat keyword ideas with `search_volume`, `competition_index`, `cpc`, `monthly_searches` | 0.01 hold |
| `POST /v3/keywords_data/google_ads/search_volume/live` | `keywordSearchVolumeLive()` | `KeywordIntelligenceService::attachLocalDemand` | city-level Google Ads location | `language_code` | keyword + `search_volume` | 0.09 hold |
| `POST /v3/dataforseo_labs/google/keyword_ideas/live` | `keywordIdeasLive()` | prospect keyword portfolio + `SearchIntelligenceService::searchDemand` | country (`dataforseo_labs`) | `language_code` | `keyword_data` objects | 0.02 hold |
| `POST /v3/dataforseo_labs/google/keyword_suggestions/live` | `keywordSuggestionsLive()` | prospect keyword portfolio | country (`dataforseo_labs`) | `language_code` | `keyword_data` objects | 0.02 hold |
| `POST /v3/dataforseo_labs/google/related_keywords/live` | `relatedKeywordsLive()` | prospect keyword portfolio | country (`dataforseo_labs`) | `language_code` | `keyword_data` objects | 0.02 hold |

## Website enrichment

| Endpoint | Method in `DataForSeoClient` | Wired in | Notes |
|---|---|---|---|
| `POST /v3/keywords_data/google_ads/keywords_for_site/live` | `keywordsForSiteLive()` | wired with a relevance gate | `target` (domain or URL) + `target_type` (`site`/`page`), Google Ads `location_code`, `language_code`; off-topic template/hosting terms are dropped |

## Natural search language

| Endpoint | Method in `DataForSeoClient` | Wired in | Notes |
|---|---|---|---|
| `POST /v3/serp/google/autocomplete/live/advanced` | `autocompleteLive()` | wired in `GrowthReportCollector::apiKeywordDiscovery` | uses the shared SERP `v3/serp/google/locations` catalogue; returns flattened `suggestion` records |

## Supplementary Labs endpoints (evaluated, not implemented)

- `POST /v3/dataforseo_labs/google/keyword_overview/live`
- `POST /v3/dataforseo_labs/google/keyword_ideas/live` (already present)
- `POST /v3/dataforseo_labs/google/keyword_suggestions/live` (already present)
- `POST /v3/dataforseo_labs/google/related_keywords/live` (already present)

`keyword_overview` has not been added because the existing Labs `keyword_ideas`
and Google Ads `search_volume` already provide the volume and trend fields the
product needs; adding it would risk purchasing redundant measurements.

## Trend enrichment

- `POST /v3/keywords_data/google_trends/explore/live` — not implemented. The
  Google Ads `monthly_searches` history already carried by `keywords_for_keywords`
  and `search_volume` covers the monthly history requirement; Google Trends is
  reserved for a later decision.

## Geography and language resolution

The provider requires separate location resolution per API family:

- Google Ads keyword endpoints: `v3/keywords_data/google_ads/locations`
  (`resolveAdsLocationCode` for a city, `resolveAdsCountryLocationCode` for a
  country).
- DataForSEO Labs: `v3/dataforseo_labs/locations_and_languages`
  (`resolveLabsLocationCode`, country scope only).
- SERP Maps: `v3/serp/google/locations` (`resolveLocationCode`).
- SERP Autocomplete: `v3/serp/google/autocomplete/locations`
  (`resolveAutocompleteLocationCode`).

All resolvers are cached for 30 days and keyed on the normalized location
name. The market/language gate is `MeasurementPreflight`: a request whose
country, language, coordinates and query disagree is refused before purchase.

## Cost and duplicate-purchase control

- `PurchaseLedger` records billed, reserved, failed and settled amounts and
  answers an identical request from its record, so retries, concurrent jobs
  and repeated UI visits cannot buy the same DataForSEO request twice.
- `KeywordIntelligenceService::once()` caches identical prospect keyword
  requests; `keywordSearchVolumeLive` reuses already-held volumes.
- New endpoint holds are added to `DataForSeoClient::ESTIMATES`; the real cost
  is always read back from `tasks[].cost`.
