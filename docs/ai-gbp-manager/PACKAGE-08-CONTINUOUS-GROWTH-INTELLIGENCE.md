# Package 08: Continuous Growth Intelligence

Status: implemented on DEV, awaiting owner review. Not deployed to production. Roadmap release: R4 (weekly service).

## Summary

A managed location has an AI Manager view: ranked opportunities with evidence, searches discovered
since the report, comparable businesses field by field, prepared wording, owner answers and
approvals, changes since the previous check and the freshness of each kind of evidence. It extends
the weekly manager cycle and the Growth Opportunity Engine. No new opportunity engine, table or
migration. No DataForSEO purchase. AI (DeepSeek Flash) is used for discovery and for advice.

## Existing functionality inventory (before this package)

| Area | Already present | Gap closed here |
|---|---|---|
| Weekly cycle, job, Monday dispatch, entitlement | Yes | No intelligence in the cycle |
| Growth Opportunity Engine, scores, owner decisions | Yes | Not fed by the current report evidence; nothing resolved items |
| Keyword demand, intent taxonomy, map measurements, competitors | Yes (report pipeline) | No recurring reuse or comparison |
| Action lifecycle for connected profiles | Yes (`GrowthActionBridge`, approvals) | No entry from monitoring |
| Purchase ledger, spending pause, queued mode, adaptive grid | Yes | Reused unchanged |
| AI Brain registry, prompts, versions, costs | Yes | No Category, Service, Product or Action Planning module |
| Weekly summary page | Yes, but it failed once any cycle existed (two summary keys it read were never written) | Fixed |

## Architecture and data flow

`greplio:dispatch-weekly-cycles` (or the owner's button) → `WeeklyManagerService` →
`ContinuousIntelligenceService`:

1. Newest retained observation (kept with the cycle), or the report snapshot read only.
2. `CompetitorProfiles`: one record per comparable business; a field never observed stays empty.
3. `SearchDiscovery`: searches held in the report evidence, plus the existing `KeywordDiscovery` prompt every 30 days.
4. `CollectionPlanner`: what is stale, its cost, and whether it is allowed. Website reading is free.
5. `EvidenceProvider` renews allowed items; a failed item keeps the old value and is retried.
6. `OpportunityCandidates` (rules `ci-1.1`) → `GrowthOpportunityEngine::monitor` (score, priority, decisions, resolution).
7. `ContextualAdvisor` (`action_planning` / `weekly_action_advice`): reads active knowledge versions,
   explains and orders within a priority level. It cannot change facts or scores. Unchanged input reuses the answer.
8. `ObservationChanges` compares like with like. Stored in `weekly_manager_cycles.summary.intelligence`.

The link from a location to its evidence is a `business_facts` row (`intelligence.source_report`).
The frozen Business Growth Report and its evidence files are never written.

## Requirement traceability

Proof names are tests in `tests/Feature/ContinuousIntelligenceTest.php` unless stated.

| ID | Brief | Behavior | Status | Proof |
|---|---|---|---|---|
| CI-01 | §5 | Keywords, demand, intent from retained evidence; new searches discovered between builds | Implemented | discovered, keeps_finding, includes_discovered; DEV outputs |
| CI-02 | §5.3 | Demand is not borrowed from a different kind of work | Implemented | check_prioritizes, demand_is_not_borrowed |
| CI-03 | §5.5 | Gap, strength, confirmation, unmeasured, trend, season, profile, trust, operating | Implemented | check_prioritizes; DEV outputs |
| CI-04 | §6 | Engine weights; priority shown, never a revenue or ranking promise | Implemented | DEV outputs |
| CI-05 | §7 | Only comparable categories are competitors | Implemented | check_prioritizes |
| CI-06 | §7 | Competitor categories, services, products, hours, reviews, posts, website, visibility | Implemented. Reviews, map visibility and main category from retained report measurements; websites read live. Services, hours, posts: collector written, NOT VERIFIED live. Products: no provider source | changes_are_compared, paid_competitor_collector; DEV simulated rounds |
| CI-07 | §8 | Baseline, scheduled, manual, comparison, partial failure, retry, duplicates, pause, tenant | Implemented | scheduled_cycle, later_check, running_again, paused, page_is_tenant_scoped |
| CI-08 | §8 | Freshness per kind; a schedule never buys on its own | Implemented | stale_evidence |
| CI-09 | §9 | Confirm → prepare → approve; no prepared wording names a pending or declined service that was asked about; approval publishes nothing | Implemented | service_is_prepared, never_claimed; DEV lifecycle |
| CI-10 | §9 | Connected location hands a confirmed service to the existing approval flow | Implemented, NOT VERIFIED (no connected QA profile) | existing bridge tests |
| CI-11 | §10 | Opportunities, changes, work, next actions; 1440/768/390/320 | Implemented | DEV browser checks |
| CI-12 | §11 | Four modules added; approve, activate, roll back | Implemented. Admin pages verified on an isolated local copy, NOT VERIFIED on DEV (no authorized admin sign-in) | `AiBrainTest`; admin browser checks |
| CI-17 | §11 | Approved knowledge influences recommendations, auditably and reversibly | Implemented | approved_knowledge; DEV execution history |
| CI-13 | §12 | No purchase while paused | Verified | stale_evidence; ledger unchanged on DEV |
| CI-14 | §12 | Live paid renewal | NOT VERIFIED (needs approval) | Test plan below |
| CI-15 | §14 | Ten businesses, no cross-industry services, S&D held until confirmed | Implemented | DEV outputs; operating test |
| CI-16 | §14 | Historical comparison on genuine repeats | NOT AVAILABLE: no business has two genuine measurements. Shown with simulated competitor data and simulated passage of time | DEV rounds |

## Cost and unit economics

Measured on DEV from the purchase ledger: queued map point $0.0006; search-volume batch $0.09;
listing $0.0054; reviews $0.0015; posts $0.00225. Ten report builds cost $0.16 to $0.25 each in
provider data, including wider-area checks and repeats. Report AI cost per business: $0.013 to $0.035.
This package's DEV checks cost $0 in provider data and about $0.07 to $0.10 in AI. AI advice costs under
$0.01 per location per changed check; discovery under $0.005 per 30 days.

Forecast per location per month (a typical 136 map points: 8 searches on 3×3, up to 4 on 5×5):

| Schedule | Contents | Provider + AI | With 20% retries/overhead |
|---|---|---|---|
| Conservative | Positions monthly, 3×3 only; demand quarterly; listing monthly; wording refresh quarterly | $0.09 | $0.11 |
| Standard | Positions monthly adaptive; demand quarterly; listing and posts monthly; AI wording monthly | $0.14 | $0.17 |
| Intensive | Positions weekly adaptive; demand monthly; listing and posts weekly; AI wording weekly | $0.58 | $0.70 |

| Locations | Conservative | Standard | Intensive |
|---|---|---|---|
| 100 | $11 | $17 | $70 |
| 1,000 | $110 | $170 | $700 |
| 10,000 | $1,100 | $1,700 | $7,000 |

Competitor positions and reviews come from the same map results. Listing and posts for the three
most visible rivals add $0.023 per location each month they are collected (not in the table above). Server, storage (about
46 KB per check, about 2.4 MB per location per year), support and Google API effort are not measured
and not included. The configured defaults are positions 30 days, demand 90, listing 30, with a
$0.50 monthly cap per location; the intensive schedule would exceed that cap. Larger or
multi-location businesses may justify a different schedule.

## Live verification test plan (not executed; needs one owner approval)

One DEV location (Jerry's Auto Repair), one search, three rivals.

| Endpoint | Requests | Estimated |
|---|---|---|
| `v3/serp/google/maps/task_post` (queued points) | 9 | $0.0054 |
| `v3/business_data/google/my_business_info/live` (own + 3 rivals) | 4 | $0.0216 |
| `v3/business_data/google/my_business_updates/task_post` (3 rivals) | 3 | $0.0068 |

Estimated $0.034, maximum $0.05. It proves a renewed measurement is comparable with the retained one
and that rival services, hours and posts parse from real answers.

## Admin AI Brain modules

Each has versioned research and synthesis prompts, sources, schedule, costs and proposal approval
in the registry at `/admin/ai-brain/{key}`. Only `local_search`, `business_growth` and
`business_manager` have active knowledge today, so only theirs reaches the advice. The new modules have
none until the owner approves a version. The advice prompt is a draft that runs on development only;
production shows no advice until it is approved.

| Brief module | Registry key |
|---|---|
| Business | `business_manager` |
| Keyword | `local_search` |
| Local ranking | `local_ranking` |
| Competitor | `competitor_intelligence` |
| Category (new) | `category_intelligence` |
| Service (new) | `service_intelligence` |
| Product (new) | `product_intelligence` |
| Growth opportunity | `business_growth` |
| Action planning (new) | `action_planning` |

## Runtime evidence (DEV, 28 December 2026)

- The system timer fired the schedule; Horizon and the queue worker ran ten jobs to completion.
- The first attempt failed for eight locations: long-running workers held old settings. Deployments
  need `php artisan queue:restart` as well as a Horizon restart. `greplio-scheduler.timer` fires about
  every 61 seconds, so it can skip a minute (pre-existing; not changed).
- Dispatching twice produced one cycle per location.
- Comparison rounds are **controlled simulation**: the baseline cycles were re-dated one week earlier and
  competitor observations aged 31 days. The four "scheduled" cycles per location were all made on
  28 December.
- Purchase ledger 1,544 rows (last id 1544), balance USD 48.1322, spending paused.

## Verification

- Application tests: 1,337 passed (7,881 assertions).
- Browser: 491 customer checks and 49 admin checks (local copy), 0 failed.

## Independent reviews

First revision: six blockers, all corrected. Revision `52f996e8`: five blockers (hours advice from a
holiday-week reading; wording and searches claiming unconfirmed or declined services; demand borrowed
from another kind of work; discovery stopping after eight; a category addable as a service).
Re-review of `7debc9de`: those five fixed; two new blockers (false "Resolved" lines; competitor services
holding back the owner's wording), both then corrected with the loose matching and volume findings.
The final re-review result is in the review index.

## Known limitations

- Open, minor: on five QA pages "Publish an update of your own" says "Approve a short, factual post" although no wording is prepared.
- The ten locations are a DEV QA workspace with no Google connection or subscription. A development-only
  setting let the schedule reach them; it is removed after verification.
- Ranking, demand and listing renewal by purchase has not been exercised live.
- A discovered search has no map measurement: the schedule re-measures only searches the report measured.
- Hours are not compared when the listing was read in a holiday week, which includes all ten current readings.
- Connected-profile handoff is not verified. Product listings are not observable.
- A prepared description can name features never asked about (for example takeout or parking); the owner checks it before approving.
- Older weekly entries on the QA pages keep wording from earlier code.
- Some discovered searches are near-duplicates or weak ("gear advice by phone near me").
- Competitor services, hours, products and posts on the QA pages are simulated and labeled.
