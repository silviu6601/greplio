# GROWTH-05.1 — reuse matrix

| Existing component | Reused for |
| --- | --- |
| `OpportunityCandidates`, `KeywordNormalizer`, `ServiceIdentity` | One owner question per clustered offering |
| `BusinessIntelligenceContext`, `GrowthOpportunityDecision` | Canonical service decisions and inventory states |
| `GrowthActionBridge`, `BusinessAction`, `ProfileChangeExecutionService` | Confirmed service -> prepared, approved, verified change |
| `ProfileOpportunityService`, `BundleSocialClient`, `ProfileChangePayloadBuilder` | Category/service/description read, validation and write payloads |
| `ProfileQuestionService`, `OwnerAttention`, `BusinessRecommendations` | Deduplicated owner notifications |
| `WeeklyManagerService`, scheduler, purchase ledger | Continued measurement and monitoring |

No new intelligence engine, notification subsystem or database table was added.
