# GROWTH-04.1.4 requirement and acceptance matrix

Statuses are implementation/test/live verification only. Independent acceptance is a separate
reviewer decision.

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Separate canonical identity, original label, localized label, country, locality, languages, geography | Implemented; tested | `BusinessCategoryResolver`, `BusinessMarketResolver`, `MARKET-LANGUAGE-MATRIX.md`, unit tests |
| 2 | Official bundle.social localized labels via exact names | Implemented; live-verified | location 106 resolved `Clinică de stomatologie` (RO/ro), `BEFORE-AFTER.md` |
| 3 | No substring category matching; no hardcoded multilingual dictionary as authority | Implemented; tested | `categoryKey` exact match only; dictionary demoted to documented hints |
| 4 | Market resolver never falls back to US/en | Implemented; tested | `test_market_resolver_reports_an_unresolved_country_without_a_us_fallback` |
| 5 | Location-level search-language preference | Implemented; tested | Business Profile header action + `search_language` column |
| 6 | Business Twin shares canonical categories and market | Implemented; live-verified | `BusinessIntelligenceContext` + Twin JSON/overview |
| 7 | API-first discovery reads canonical/localized categories | Implemented; fixture-tested | `ApiKeywordDiscovery`, `ContinuousIntelligenceService` enrichment |
| 8 | Provider geography and language kept per API family | Implemented; existing | DataForSEO per-family resolvers reused; market passed explicitly |
| 9 | Competitor category identifiers preserved | Implemented | `CompetitorProfiles::category_ids`, `ObservationBuilder::scan` |
| 10 | Keyword eligibility, relevance and service identity unchanged in spirit | Implemented; regression-tested | `KeywordRelevanceTest`, `KeywordLifecycleTest`, `ApiFirstKeywordDiscoveryTest` |
| 11 | International generalization fixtures | Implemented; tested | `industryFixtures` data provider (10 cases) |
| 12 | Historical evidence revalidated, nothing deleted | Attempted; provider-side failure | fresh cycle recorded in FRESH-CYCLE.md; retained data untouched |
| 13 | Full automated suite green | Verified | 1564 tests, 9137 assertions, 0 failures |
| 14 | Authenticated DEV walkthrough at 4 widths | Sign-in verified; new UI absent on DEV | `dev-walkthrough/walkthrough.json`; DEV still runs the pre-package revision |
| 15 | Independent acceptance | Pending | separate reviewer required |

## Open items

- Deploy this revision to DEV, then run the authenticated Playwright walkthrough at
  1440/768/390/320 for the new search-language preference, Keyword Research market display and
  Business Twin category/market fields.
- Separate authorization before any paid DataForSEO live cycle.
- Admin-credential browser pass (no admin credential available to this implementer).
- MapLibre/OpenFreeMap basemap dependency decision remains with the owner.
