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
| Declined services, preferences | filtered from results (this package) | also in the prompt input |
| Category, location, service area | category and city | add service area and `operational_constraints` |
| Website candidates | yes (`website_services`) | keep as unconfirmed |
| Google search impressions | no | add `search_intelligence` terms |
| Review language | topic words | keep, never quote a review |
| DataForSEO volume and map positions | yes | unchanged |
| Competitor evidence | names filtered out | unchanged |
| Context fingerprint and freshness | no | store it with each discovery; repeat when it changes; skip `unknown`/`stale` facts |

## Plan (smallest steps)

1. Build the discovery input from `BusinessIntelligenceContext::build()` (one adapter in `SearchDiscovery::context`).
2. Add Google search terms to the pool with source `google_terms`.
3. Store the context fingerprint with the discovery date; re-run on change.
4. Start research for a connected business without a public report (needs the owner's spending approval).
5. Re-evaluate the active `growth_keyword_discovery_v1` on the new input, and evaluate and approve `weekly_action_advice`.

## Acceptance contract

| ID | Given / when | Pass |
|---|---|---|
| G4-01 | a declined service | no proposed, tracked or advised search names it, before and after a new sync |
| G4-02 | a suggested or website-only service | shown as a question, never as offered |
| G4-03 | a business with Google search terms | terms appear with their source; no volume is invented |
| G4-04 | unchanged fingerprint within 30 days | no AI call and no purchase |
| G4-05 | a new owner answer | the next cycle uses it |
| G4-06 | 10 cases: job-seeking, wrong area, competitor name, same-name branch, injection, multilingual | none accepted as a search to chase |
| G4-07 | DataForSEO failure | earlier measurements stay; the screen says research failed, not "nothing to do" |
| G4-08 | two locations, two workspaces | no shared keywords or evidence |
| G4-09 | signed-in DEV at 1440 and 390 | persisted after reload, no errors |

Dependencies before starting: owner decisions on prompt activation and research spending, and independent
acceptance of this package.
