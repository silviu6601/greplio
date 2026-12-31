# GROWTH-04.2.1 — reuse and simplification plan

## Root causes confirmed (from source and the fresh report 677 evidence)

1. **All-or-nothing report build.** `GrowthReportCollector::scan()` throws
   `ProfileOptimizationException('provider_pending')` whenever any Maps task is still queued, so
   `GrowthReportBuilder` never writes `snapshot.json`. `LocationAnalysisService::finish()` needs that
   snapshot before it links the report, and `ContinuousIntelligenceService::run()` returns `null`
   without a linked source report. The whole connected experience therefore waits on Maps.
2. **Unavailable demand is recorded as requested.** `collect()` writes the failed keyword batch into
   `demand.requested` and sets `demand.collected_at`, so failed keywords are never re-priced and the
   demand age reads as fresh.
3. **Empty intent is persisted and never recomputed.** `intent = []` is saved when demand is empty,
   and the later `isset()` check never recomputes it.
4. **Competitor evidence is collected but not surfaced.** `competitor_evidence` is saved by the report
   but `ObservationBuilder::fromReport()` only derives competitors from completed map scans, so the
   Competitor Intelligence screen stays empty until Maps finishes.
5. **English fallback keyword.** `scan()` falls back to `"{category} near me"` using the English
   `facts.category` label when demand is unavailable, ignoring the resolved Romanian search language.
6. **Contradictory Home states.** The page mixes Business Twin progress ("ready"), the analysis status
   ("analyzing"), the empty-opportunities copy ("need a first look") and a hardcoded "has not started"
   research line with no single readiness source.

## Reuse decisions (no replacements)

| Component | Decision |
| --- | --- |
| `GrowthReportCollector` | Extend: persist partial scans, stop throwing on pending Maps, fix demand/intent integrity and the localized fallback |
| `GrowthReportBuilder` / `GenerateGrowthReportJob` | Keep; the throw removal lets the existing snapshot/render/link path finish |
| `ObservationBuilder` | Extend: surface already-held `competitor_evidence` as provider-sourced competitor profiles |
| `ContinuousIntelligenceService` | Keep; it already tolerates partial/pending collection and reconciles later without duplicates |
| `OpportunityCandidates` / `GrowthOpportunityEngine` | Keep as the single opportunity lifecycle |
| `CompetitorProfiles` | Keep; it already merges held profiles with later map-derived visibility |
| Business Twin / `BusinessRecommendations` | Keep as the profile-facts path, independent of growth providers |
| `ResetLocationResearch` | Harden only: dry-run inventory and recovery guidance; no destructive execution |

## Delivery order

1. Remove the report build's all-or-nothing dependency and fix keyword measurement integrity.
2. Surface held competitor evidence and localized fallback keywords.
3. One consistent readiness representation on Home.
4. Competitor gap lifecycle shared with Growth Opportunities.
5. Acceptance tests, full suite, Pint, DEV deploy and signed-in browser verification.
