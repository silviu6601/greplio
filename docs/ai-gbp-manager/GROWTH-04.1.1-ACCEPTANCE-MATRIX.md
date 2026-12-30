# GROWTH-04.1.1 — requirement and acceptance matrix

DEV only. Not an independent acceptance. This matrix maps the 18 acceptance
requirements in the GROWTH-04.1.1 brief to what exists and what remains.
Statuses are implementation/test status, not self-awarded acceptance.

| # | Acceptance requirement | Status | Evidence and remaining gap |
|---|---|---|---|
| 1 | Connected-business research runs without opening a browser page | Implemented; DEV-observed | `LocationAnalysisService::start` queues analysis from the connected location; checkpoint `evidence/growth-04-1` documents location 106 starting without a "Start research" control. No independent acceptance. |
| 2 | Romanian business produces useful Romanian research | Implemented; DEV-observed | `SearchIntelligenceService` resolves `RO` -> Romania/`ro`; prior DEV run produced 17 demand rows and 8 map searches for the connected clinic. No independent acceptance. |
| 3 | Country, language and geographic targeting correct throughout the pipeline | Partial | `SearchIntelligenceService::resolveContext` + `MeasurementPreflight` gate country/language/query/coordinates. `DataForSeoClient` now has separate resolvers per API family. City-level fallback labelling is documented. End-to-end proof remains DEV-only. |
| 4 | Business research language independent of interface language | Implemented; tested | `resolveContext` uses business evidence and never the UI locale; `tests/Unit/SearchIntelligenceServiceTest`. |
| 5 | No mandatory prospect report dependency | Implemented; internal reuse only | Research starts from Business Twin context and the connected identity; the public report is reused internally as retained evidence, not required from the customer. No click / no public audit needed. |
| 6 | API-generated keyword discovery without AI-generated keyword lists | Partial | Deterministic seeds (`KeywordSeedDiscovery`) and DataForSEO `keyword_ideas`/`suggestions`/`related` already run without AI. New `keywords_for_keywords`, `keywords_for_site` and `autocomplete` client methods are added but not yet wired into the connected pipeline; AI discovery remains the fallback, not the only source. |
| 7 | Competitor-derived evidence contributes to discovery | Gap | `CompetitorProfiles` observes competitor services/topics; those are not yet fed back as discovery seeds. Documented as the next wiring step. |
| 8 | Structured GBP terms are mapped correctly | Implemented; tested | `SearchDiscovery` reads structured bundle.social search-term records; `tests/Feature/ContinuousIntelligenceTest::test_structured_google_search_terms_are_read_without_array_to_string_warnings`. |
| 9 | Language-specific normalization is correct | Implemented; tested | New `KeywordNormalizer` (NFC, diacritic folding, per-language stopwords and light plurals); `tests/Unit/KeywordNormalizerTest`. |
| 10 | No accidental double-counting of keyword variants | Implemented; tested | `SearchDiscovery::merge` groups with `variantKey` (diacritic-insensitive, stopword and plural aware); `tests/Unit/KeywordNormalizerTest` and the existing discovery dedupe tests. |
| 11 | Owner-confirmed and declined services consistently respected | Implemented; tested | Confirmed services seed discovery deterministically; declined work is filtered by `BusinessIntelligenceContext::mentionsAny` and `SearchQuality`; existing `test_discovery_never_brings_back_a_search_for_declined_work`. |
| 12 | Zero reviews and sparse profiles supported | Implemented; tested | `BusinessIntelligenceContext` treats null review totals as null; `KeywordSeedDiscovery` still yields category-based seeds from a sparse profile. Sparse-profile category seeds are not yet wired into discovery (see #6). |
| 13 | Duplicate purchases prevented | Implemented; tested | `PurchaseLedger` + `KeywordIntelligenceService::once` + `DataForSeoClient` claim/reuse; `tests/Feature/DataForSeoPurchaseLedgerTest`, `DataForSeoConcurrencyTest`, `test_unchanged_business_context_does_not_pay_for_a_second_discovery_run`. |
| 14 | Previously successful results survive partial failures | Implemented; tested | `ContinuousIntelligenceService::run` catches per-item failures and returns `partial`; older evidence is retained; `tests/Feature/ContinuousIntelligenceTest`. |
| 15 | Cross-tenant isolation maintained | Implemented; tested | Opportunities, facts and discoveries are tenant/location scoped; `test_a_check_prioritizes_evidence_backed_opportunities_and_buys_nothing` asserts tenant uniqueness. |
| 16 | Existing prospect report functionality remains working | Implemented; tested | Prospect pipeline unchanged; full suite incl. `SearchIntelligenceServiceTest` and `ContinuousIntelligenceTest` passes. |
| 17 | Admin task configuration and execution history match reality | Partial | Prompt drafts for `local_ranking`/`competitor_intelligence` corrected and inactive (owner approval pending); AI History root cause fixed in the prior closure. Keyword API calls are not yet an admin-visible task row. |
| 18 | Customer screens pass 1440/768/390/320 desktop and mobile checks | Implemented; DEV-observed at 1440/390 | Prior DEV captures show Keyword Research, Growth Opportunities and Home at 1440 and 390 px with 0 overflow; 320/768 were covered by earlier QA scripts, not in this pass. |

## Live verification (section 12)

One controlled Romanian live research run was previously completed on DEV and
is documented under `evidence/growth-04-1` (17 demand rows, 8 map searches,
`location_code=1011828`, language `ro`). A further live paid run is not
performed in this pass: provider spend is owner-governed and the DataForSEO
skill prohibits starting paid runs without separate approval.

## Test baseline (this pass)

- Targeted suites green: `KeywordNormalizerTest` (5), `KeywordSeedDiscoveryTest`
  (2), `DataForSeoClientTest` (6 incl. 3 new endpoints),
  `ContinuousIntelligenceTest` + `KeywordLifecycleTest` +
  `SearchIntelligenceServiceTest` (55).
- Pint passed on all changed files.
- Full suite on tested revision `d463cf26`: 1534 tests, 9036 assertions,
  0 failures.
