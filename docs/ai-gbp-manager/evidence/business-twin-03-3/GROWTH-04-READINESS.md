# GROWTH-04 readiness: keyword research and opportunity discovery (plan only, nothing built)

## Reuse, not rebuild

| Part | Today | Reuse | Gap |
|---|---|---|---|
| `SearchDiscovery` | proposes searches between report builds, from held evidence and AI | yes | reads the report observation; declined work is now filtered (this package) |
| `KeywordDiscovery` (`growth_keyword_discovery_v1`) | AI proposals, at most 20 | yes | approved v3 is active; input lacks offered/declined services, constraints and objectives |
| `SearchQuality`, `KeywordLifecycle` | credibility, awaiting demand or map | yes | no job-seeking or out-of-area evaluation set for US trades |
| `CollectionPlanner` | staleness, cost, monthly cap per location | yes | none |
| `DataForSeoEvidenceProvider`, `DataForSeoClient`, `PurchaseLedger` | volume, map points, deduplicated purchases | yes | none |
| `ObservationBuilder`/`Merge`/`Changes` | one reading over time | yes | Google search terms (`search_intelligence`) are not fed into discovery |
| `OpportunityCandidates`, `ContextualAdvisor`, `GrowthActionBridge`, `WeeklyManagerService` | ranking, explanation, action, weekly delivery | yes | advice prompt has no approved version |
| `CompetitorProfiles` | listing, posts, website of up to 3 | yes | none |
| Keyword Research and Growth Opportunities pages | show the above | yes | research starts from a report link; a connected business without one sees "Start research" |
| `ContinuousIntelligenceService` | runs the cycle | yes | discovery is repeated by age (30 days), not by context fingerprint |

## Input use

| Input | Used by discovery today | Required in GROWTH-04 |
|---|---|---|
| Confirmed and offered services | partly (`listed_services`) | `services.offered` as seeds |
| Declined services, preferences | filtered from results, including stored synonyms and translations | also in the prompt input |
| Category, location, service area | category and city | add service area and `operational_constraints` |
| Website candidates | yes (`website_services`) | keep as unconfirmed |
| Google search impressions | no | add `search_intelligence` terms |
| Review language | topic words | keep, never quote a review |
| DataForSEO volume and map positions | yes | unchanged |
| Competitor evidence | names filtered out | unchanged |
| Context fingerprint and freshness | no | store it with each discovery; repeat when it changes; skip `unknown`/`stale` facts |

## Target workflow (owner, closure brief)

A connected business, with no public audit and no typed keywords, gets all seven steps automatically.

| Step | Reuse | What GROWTH-04 adds |
|---|---|---|
| 1 Understand the business | `BusinessIntelligenceContext` | one adapter feeding `SearchDiscovery` |
| 2 Discover customer searches | `SearchDiscovery`, `KeywordDiscovery` v3, Google search terms | seeds from offered services and categories; terms from the connection |
| 3 Identify local demand | DataForSEO clients, `PurchaseLedger`, `CollectionPlanner` | start a cycle from the connected context instead of a report link |
| 4 Remove irrelevant and declined | `SearchQuality`, `mentionsAny` + aliases | job-seeking and out-of-area cases |
| 5 Competitor and visibility gaps | `CompetitorProfiles`, `ObservationBuilder` | none |
| 6 Growth opportunities | `OpportunityCandidates` | context fingerprint |
| 7 Prepared recommendations | `ContextualAdvisor`, `GrowthActionBridge`, `WeeklyManagerService` | approved `weekly_action_advice` |

## Plan (smallest steps)

1. Build the discovery input from `BusinessIntelligenceContext::build()`.
2. Start a cycle for a connected business without a public report, deduplicated by the purchase ledger.
3. Add Google search terms to the pool with source `google_terms`.
4. Store the context fingerprint with each discovery; re-run when it changes.
5. Re-evaluate keyword discovery v3 on the new input (v3 stays active unless it does worse).

Provider rule: keyword, ranking and competitor tasks use public data and stay on DeepSeek. If Google search
terms or other connected data enter a prompt, that task joins `AiTaskRegistry::PRIVATE_DATA`.

## Acceptance contract

| ID | Given / when | Pass |
|---|---|---|
| G4-00 | a newly connected business, no public audit, no typed keyword | searches, demand, gaps and recommendations appear without a click |
| G4-01 | a declined service, also reworded or translated | no proposed, tracked or advised search names it, before and after a new sync |
| G4-02 | a suggested or website-only service | shown as a question, never as offered |
| G4-03 | a business with Google search terms | terms appear with their source; no volume is invented |
| G4-04 | unchanged fingerprint within 30 days | no AI call and no purchase |
| G4-05 | a new owner answer | the next cycle uses it |
| G4-06 | 10 cases: job-seeking, wrong area, competitor name, same-name branch, injection, multilingual | none accepted as a search to chase |
| G4-07 | DataForSEO failure | earlier measurements stay; the screen says research failed, not "nothing to do" |
| G4-08 | two locations, two workspaces | no shared keywords or evidence |
| G4-09 | signed-in DEV at 1440 and 390 | persisted after reload, no errors |
| G4-10 | a cycle that would send connected data to a processor not approved for it | refused, nothing sent |

Before starting: independent acceptance of BUSINESS-TWIN-03.3. Research on connected businesses buys DataForSEO
data through the existing ledger and monthly cap; no new limit is introduced.
