# GROWTH-04.1.2 acceptance matrix

DEV status on `feature/customer-dashboard`, tested revision `6fb7790b`.
Statuses are implementation/test/live verification only; independent
acceptance is a separate owner/reviewer decision.

| # | Acceptance requirement | Status | Evidence and remaining gap |
|---|---|---|---|
| 1 | Hosting keywords no longer active for the dental clinic | Implemented; live-verified | `KeywordRelevanceService::prune` removed `hosting space`, `cpanel hosting`, `manage hosting` from the persisted cycle 99 demand and ranking; browser checks found none on Rankings/Keywords/Competitors. |
| 2 | Rejected terms cannot trigger another ranking purchase | Implemented; fixture-tested | `DataForSeoEvidenceProvider` revalidates relevance before keyword/ranking operations; `CollectionPlanner` works from the pruned observation. |
| 3 | Historical evidence retained | Implemented | Report 676 evidence files untouched; excluded terms are recorded in `rejected` going forward. |
| 4 | Romanian language and geography correct | Implemented; live-verified | Resolved market Romania/ro/Iași; no English or US fallback in the live Ranking view. |
| 5 | Genuine secondary-language searches have supporting evidence | Implemented; fixture-tested | Provider rows keep their source; `dentist` is treated as a Romanian dental business-type term. |
| 6 | Original search-volume measurements survive AI interpretation | Implemented; fixture-tested | `withStoredDemand` re-attaches measured local volumes to every portfolio group; regression test added. |
| 7 | Unconfirmed services remain unconfirmed | Implemented; fixture-tested | AI discovery can no longer confirm services; prior demand is not confirmation. |
| 8 | Owner-declined services stay excluded | Implemented; existing tests | Existing owner-decision filtering unchanged. |
| 9 | Business-type searches do not become service questions | Implemented; live-verified | `clinica dentara`/`cabinet stomatologic`/`medic stomatolog` no longer appear as unconfirmed-service questions. |
| 10 | Competitor website information mapped correctly | Implemented; fixture-tested | Maps mapping now reads `url`/`domain`; test added. |
| 11 | Competitor-derived terms can enter discovery | Implemented; fixture-tested | `ApiKeywordDiscovery` and `SearchDiscovery` accept `competitor_*` sources as unconfirmed seeds. |
| 12 | Ranking visualization uses actual geographic points | Implemented; metric units live-verified | Ranking page renders a lat/lng-projected point map plus top3/top10/best summary and metric units; the map SVG compiles, but the live screenshot predates that SVG deploy. |
| 13 | Measurement failures are not presented as poor visibility | Implemented; existing tests | `provider_failure` points render as Unavailable, distinct from Not shown. |
| 14 | Metric units correct for Romania | Implemented; live-verified | km shown for Romania; no `miles` in the ranking page. |
| 15 | Provider execution history complete for new operations | Implemented; fixture-tested; historical backfill | Async Maps completion now records market/duration; `dataforseo:backfill-provider-metadata` reconstructed 1837 rows. |
| 16 | Existing retained evidence reused | Implemented | No new purchase made; ledger reuse paths untouched. |
| 17 | Background scheduling without opening pages | Implemented; existing tests | `greplio:start-connected-analyses` every 5 minutes; free cycle ran headless. |
| 18 | Connected-business authorization intact | Implemented; existing tests | Full suite includes cross-tenant isolation tests. |
| 19 | No Google profile writes | Implemented | No publishing path exercised or enabled. |
| 20 | Full decoupling from internal prospect-report carrier | Partially implemented | Business Twin remains the identity/context source; the internal report store is still the retained-evidence carrier (documented follow-up). |
| 21 | Recurring API-first discovery exercised live | Implemented; not live-paid | Wired behind `continuous_intelligence.paid_refresh_enabled`; not run live to avoid an unnecessary purchase. |
| 22 | Admin provider page verified in browser | Partially verified | `ProviderHistory` page and `canAccess()` enforce admin; no admin credential was available for an authenticated admin capture. |
| 23 | Independent acceptance | Not awarded here | Reviewer must inspect code, screenshots, mapping and measurements; implementer does not self-accept. |

## Open items

- Complete decoupling of recurring intelligence from the internal
  `ProspectReport` evidence carrier.
- Owner approval for any prompt wording changes (none were activated in this
  package).
- DataForSEO/DeepSeek retention and processor-term decisions.
- Admin credential for an authenticated admin browser pass.
- Independent visual and functional review.
