# GROWTH-04.1.3 acceptance matrix

DEV status on `feature/customer-dashboard`, tested revision `f8e4076c`.
Statuses are implementation/test/live verification only; independent
acceptance is a separate owner/reviewer decision.

| # | Acceptance requirement | Status | Evidence and remaining gap |
|---|---|---|---|
| 1 | Historical baseline keywords are relevance-validated, never exempt | Implemented; fixture + live | `KeywordRelevanceService::prune`; live cycle removed `array`, `demo`, `centru medical de diagnostic imagistic`. |
| 2 | Provider provenance alone does not imply business relevance | Implemented; fixture | `state()` separates business-seeded candidates from vocabulary-only sources. |
| 3 | Malformed objects are never cast into keyword strings | Implemented; fixture | `looksLikeSearch` and `KeywordSeedDiscovery::looksLikeSearch`. |
| 4 | Rejected terms cannot return through historical observations | Implemented; fixture + live | `rejected` is preserved across `ObservationMerge`; live cycle confirmed. |
| 5 | Recurring discovery never falls back to US/en | Implemented; fixture | `ApiKeywordDiscovery::discover` throws on unresolved market; `DataForSeoEvidenceProvider` requires country/language. |
| 6 | Individual API failures are not marked refreshed | Implemented; fixture | Discovery returns completed/partial/failed; freshness advances only on completed. |
| 7 | Owner questions use a service identity, not the raw search phrase | Implemented; live | `detartraj pret` -> `detartraj`; `preturi implant dentar` -> `implant dentar`. |
| 8 | Search-intent recognition covers Romanian | Implemented; fixture | `SearchQuality::intent` extended for ro price/emergency/repair/installation/information. |
| 9 | Ranking map has real points, metric units and non-covering marker | Implemented; partial | SVG uses lat/lng projection and metric units; a licensed basemap with streets is still open. |
| 10 | Recurring intelligence runs without a page visit | Implemented; existing tests | Free manual cycles and the 5-minute start command still run headless. |
| 11 | Paid recurring discovery obeys the same spending safety | Partially implemented | DataForSEO client spending stop and paid switch apply; monthly-cap planning parity is still a follow-up. |
| 12 | Connected intelligence independent of ProspectReport | Partially implemented | Business Twin remains the identity/context source; internal report store is still the retained-evidence carrier. |
| 13 | Competitor evidence foundation for GROWTH-04.2 | Partially implemented | Competitor categories no longer auto-confirm; Top-3 definition and gap evidence remain for GROWTH-04.2. |
| 14 | Full automated suite green | Verified | 1545 tests, 9092 assertions, 0 failures. |
| 15 | Independent acceptance | Pending | Reviewer must inspect code, screenshots and measurement mapping. |

## Open items

- Licensed basemap for the geographic ranking view (dependency decision).
- Full decoupling from the internal `ProspectReport` evidence carrier.
- Monthly-cap consistency between API discovery and the collection planner.
- Admin browser pass with an admin credential.
- Competitor gap intelligence remains GROWTH-04.2.
