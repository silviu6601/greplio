# GROWTH-04.1.1 — requirement and acceptance matrix

DEV only. Not an independent acceptance. Statuses are implementation/test/live
verification status, never self-awarded acceptance. Tested revisions
`48adbfa8` and `f148d15e`; live cycle on connected location 106 (report 676).

| # | Acceptance requirement | Status | Evidence and remaining gap |
|---|---|---|---|
| 1 | Connected-business research runs without opening a browser page | Implemented; scheduled | `LocationAnalysisService::startInBackground` + `greplio:start-connected-analyses` (every 5 min) start from the Business Twin identity with no page visit. Live cycle was triggered the same way (report 676). |
| 2 | Romanian business produces useful Romanian research | Verified live | Keyword Research renders 40 Romanian rows, e.g. `cabinet stomatologic` (590/mo), `dentist` (590/mo); 28 competitors in Competitor Intelligence. |
| 3 | Country, language and geographic targeting correct throughout | Verified live | Every provider row for report 676 records `Romania`/`ro`; demand is `Romania/ro/Iași`; Maps uses `location_code=1011828` (Iași). |
| 4 | Business research language independent of interface language | Implemented; tested | `SearchIntelligenceService::resolveContext` + `tests/Unit/SearchIntelligenceServiceTest`. |
| 5 | No mandatory prospect report dependency | Partial | Business Twin is the identity/geography source and research auto-starts without a customer report. The report store is still reused internally as the retained-evidence carrier; full decoupling remains a follow-up. |
| 6 | API-generated keyword discovery without AI-generated keyword lists | Verified live | 1633 deterministic API/competitor keywords (`keywords_for_keywords` 1618, `autocomplete` 10, `competitor_category` 5) vs 8 AI fallback rows (0.5%). |
| 7 | Competitor-derived evidence contributes to discovery | Verified live | 19 Maps competitors; 5 competitor categories feed discovery; competitor categories are visible in Competitor Intelligence. |
| 8 | Structured GBP terms mapped correctly | Implemented; tested | `tests/Feature/ContinuousIntelligenceTest::test_structured_google_search_terms_are_read_without_array_to_string_warnings`. |
| 9 | Language-specific normalization correct | Implemented; tested | `KeywordNormalizer` + `tests/Unit/KeywordNormalizerTest` (Romanian diacritics, plurals, stopwords). |
| 10 | No accidental double-counting of keyword variants | Implemented; tested | `variantKey` grouping + existing discovery dedupe tests. |
| 11 | Owner-confirmed and declined services respected | Implemented; tested | Confirmed services seed discovery; declined work filtered; existing ContinuousIntelligence tests. |
| 12 | Zero reviews and sparse profiles supported | Verified live | The clinic has no reviews and an empty service list; the cycle completed and surfaced "Tell patients which dental services you offer". |
| 13 | Duplicate purchases prevented | Implemented; tested; live | PurchaseLedger answered reused requests from the record; 102 rows, 0 failures, no duplicate charges. |
| 14 | Previously successful results survive partial failures | Implemented; tested | `ContinuousIntelligenceService::run` partial handling; full suite. |
| 15 | Cross-tenant isolation maintained | Implemented; tested | Full suite. |
| 16 | Existing prospect report functionality remains working | Implemented; tested | Full suite incl. `GrowthReportTest`. |
| 17 | Admin task configuration and execution history match reality | Implemented; verified | New admin "Provider operations" page; `provider-operations.json` shows endpoint, business, country, language, task id, duration, records, status, cost. |
| 18 | Customer screens pass 1440/768/390/320 checks | Verified live | Home, Keyword Research, Competitor Intelligence, Growth Opportunities and Business Twin captured at all four widths with 0 overflow and 0 console/network errors. |

## Live verification (section 12)

One owner-authorized live cycle ran on connected location 106 (Dental Clinic Demo
Postify) producing report 676. Resolved market: Romania / `ro` / Iași. 1638 API
keywords + 5 competitor categories discovered, 20 demand rows measured, 8 map
scans, 19 competitors. Provider spend for the cycle: USD 0.2558 across 102
requests, all completed. AI keyword contribution: 8 of 1641 discovered rows
(0.5%). Raw redacted evidence: `docs/ai-gbp-manager/evidence/growth-04-1-1/`.

## Test baseline

- Full PHPUnit suite on `f148d15e`: 1537 tests, 9064 assertions, 0 failures
  (recorded before the final small test-expectation edits; re-run at handoff).
- Pint passed on all changed files.
