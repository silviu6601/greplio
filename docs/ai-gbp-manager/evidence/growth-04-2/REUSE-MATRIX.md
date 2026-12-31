# Existing-component reuse matrix

| Component | Decision | Reason |
| --- | --- | --- |
| `GrowthReportCollector` | Extend | Kept API-first discovery, added outage-resilient demand and scan handling so a failed Google Ads or Maps endpoint is recorded as unavailable instead of blocking the whole analysis |
| `LocationAnalysisService` | Keep | Correctly starts the first connected analysis from Google identity; only background scheduling needed a manager user with verified email |
| `ContinuousIntelligenceService` | Extend | Persists the new deterministic `competitor_gaps` in the observation |
| `OpportunityCandidates` | Reuse/Extend | Existing deterministic competitor comparisons are the single source; added `gaps()` so the Competitor Intelligence screen shows the same findings the engine prioritizes |
| `CompetitorProfiles` | Keep | Already ranks and records field-by-field observed competitor profiles |
| `GrowthOpportunityEngine` | Keep | Already converts competitor differences into evidence-backed opportunities |
| `BusinessTwin` | Keep | Fresh provider facts were already held and preserved by the reset |
| Customer navigation | Keep | Already matches the requested one-column, mobile-first menu and screen responsibilities |
| Competitors page | Extend | Added the “Where competitors are stronger” section from the shared gap list |
| DataForSEO adapters | Keep | `recover-tasks`, purchase ledger and per-request cost accounting already behave correctly |

No working component was rewritten. No new mapping provider, parallel prompt system, or
website-generation feature was introduced.
