# GROWTH-04.4 — reuse matrix

| Existing component | Reused for |
| --- | --- |
| `ObservationBuilder` | Normalize raw scan results into observations |
| `CompetitorProfiles` | One shared, identity-normalized competitor collection |
| `ObservationMerge` | Newer-valid-wins field merge across readings |
| `KeywordNormalizer`, `KeywordRelevanceService`, `SearchInterpretation`, `SearchQuality`, `SearchDiscovery`, `KeywordLifecycle` | One industry-agnostic keyword contract |
| `OpportunityCandidates`, `GrowthOpportunityEngine`, `GrowthOpportunityDecision` | One canonical owner-answer lifecycle |
| `BusinessIntelligenceContext`, `BusinessTwinService` | Business facts for the service inventory |
| `PurchaseLedger` / `dataforseo:recover-tasks` | Free recovery of paid Maps tasks |
| `ProfileOptimization` pages | Services screen rendering and statuses |

No new intelligence engine, notification subsystem or provider integration was added.
