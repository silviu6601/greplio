# Package 08: Continuous Growth Intelligence

Status: implemented on DEV, awaiting owner review. Not deployed to production. Roadmap release: R4 (weekly service).

## Summary

A managed location now has an AI Manager view: ranked opportunities with evidence, prepared wording,
owner answers and approvals, changes since the previous check, and the freshness of each kind of
evidence. It extends the weekly manager cycle and the Growth Opportunity Engine. No new scheduler,
opportunity engine, table or migration. No new AI call and no DataForSEO purchase.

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
2. `CollectionPlanner`: what is stale, its estimated cost, and why it is or is not allowed.
3. `EvidenceProvider` renews only stale, allowed items; a failed item keeps the old value and is retried.
4. `OpportunityCandidates` (deterministic, rules `ci-1.0`) → `GrowthOpportunityEngine::monitor` (score, priority, confidence, decisions, resolution).
5. `ObservationChanges`: compares like with like (`RankingComparisonService`); otherwise says it cannot compare.
6. Result stored in `weekly_manager_cycles.summary.intelligence`; shown on `/locations/{location}/weekly`.

The link from a location to its evidence is a `business_facts` row (`intelligence.source_report`).
The frozen Business Growth Report and its evidence files are never written.

## Requirement traceability

Proof names are tests in `tests/Feature/ContinuousIntelligenceTest.php` unless stated.

| ID | Brief | Behavior | Status | Proof |
|---|---|---|---|---|
| CI-01 | §5 | Keywords, demand, intent from retained evidence; no AI estimate replaces a measurement | Implemented | check_prioritizes; DEV outputs |
| CI-02 | §5.3 | Repair demand is not attributed to installation | Implemented | check_prioritizes |
| CI-03 | §5.5 | Gap, strength, confirmation, unmeasured, trend, season, profile, trust, operating | Implemented | check_prioritizes; DEV outputs |
| CI-04 | §6 | Engine weights; priority shown, never a revenue or ranking promise | Implemented | DEV outputs |
| CI-05 | §7 | Only comparable categories are competitors | Implemented | check_prioritizes |
| CI-06 | §7 | Category, hours, services, posts, website changes of competitors | NOT IMPLEMENTED | Needs new paid observations |
| CI-07 | §8 | Baseline, scheduled, manual, comparison, partial failure, retry, duplicates, pause, tenant | Implemented | scheduled_cycle, later_check, running_again, paused, page_is_tenant_scoped |
| CI-08 | §8 | Freshness per kind; a schedule never buys on its own | Implemented | stale_evidence |
| CI-09 | §9 | Confirm → prepare → approve; approval publishes nothing and is tied to the wording | Implemented | service_is_prepared, declined_service; DEV lifecycle |
| CI-10 | §9 | Connected location hands a confirmed service to the existing approval flow | Implemented, NOT VERIFIED (no connected QA profile) | existing bridge tests |
| CI-11 | §10 | Opportunities, changes, work, next actions; 1440/768/390/320 | Implemented | DEV browser checks |
| CI-12 | §11 | Four missing modules with versioned prompts; scheduled research off | Implemented | `AiBrainTest`; admin pages not opened in a browser |
| CI-13 | §12 | No purchase while paused | Verified | stale_evidence; ledger unchanged on DEV |
| CI-14 | §12 | Live paid renewal | NOT VERIFIED (needs approval) | Test plan below |
| CI-15 | §14 | Ten businesses, no cross-industry services, S&D held until confirmed | Implemented | DEV outputs; operating test |
| CI-16 | §14 | Historical comparison on genuine repeats | NOT AVAILABLE: no business has two comparable measurements yet | Comparison shown with simulated data in tests only; demand history is genuine |

## Cost and unit economics

Measured on DEV from the purchase ledger: queued map point $0.0006; search-volume batch $0.09;
listing $0.0054; reviews $0.0015; posts $0.00225. Ten report builds cost $0.16 to $0.25 each in
provider data, including wider-area checks and repeats. Report AI cost per business: $0.013 to $0.035.
This package's checks cost $0 in provider data and AI (rules only).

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

Competitor observations come from the same map results, at no extra charge. Server, storage (about
46 KB per check, about 2.4 MB per location per year), support and Google API effort are not measured
and not included. The configured defaults are positions 30 days, demand 90, listing 30, with a
$0.50 monthly cap per location; the intensive schedule would exceed that cap. Larger or
multi-location businesses may justify a different schedule.

## Live renewal test (not executed; needs owner approval)

One DEV business, one search. Endpoints: `v3/serp/google/maps/task_post` (9 requests) and
`v3/business_data/google/my_business_info/live` (1 request). Estimated $0.011; maximum $0.02.
Purpose: prove a renewed measurement is comparable with the retained one and appears under
"What changed". Evidence: the new ledger rows, a comparable result, unchanged report files.

## Admin AI Brain modules

Each has versioned research and synthesis prompts, sources, schedule, costs and proposal approval
in the registry at `/admin/ai-brain/{key}`. The recurring check applies deterministic rules and
calls no model, so approved module knowledge does not yet change its output.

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

## Verification (DEV, 28 December 2026)

- Application tests: 1,325 passed (7,835 assertions).
- Browser: 409 checks, 0 failed, ten locations at 1440, 768, 390 and 320 px, plus confirm, approve,
  decline, pause, resume, manual check, reload and keyboard use.
- Ledger 1,544 rows (last id 1544) and AI executions 2,772, unchanged by this package's checks.
  Provider balance USD 48.1322. Spending paused.

## Independent review

A separate read-only agent reviewed the code and the ten outputs. It found no tenant-isolation or
default spending hole and reported six blockers, all corrected: review complaints asserted where none
were found; a business's own second listing shown as its rival; review replies offered as wording;
monitoring rows becoming content topics; declined or failed changes shown as waiting; an unrelated
answer making a prepared profile change stale. Also corrected: operating-status answers, answers while
paused, city and phrase wording, competitor categories on renewal, tiny-volume trends and repeated
posts. The corrected version was not reviewed again. Deferred items are in `BACKLOG.md`.

## Known limitations

- The ten locations are a labeled DEV QA workspace with no Google connection and no subscription, so
  no scheduled run happened on DEV; the scheduled trigger is covered by tests.
- Renewal covers positions, competitors in those results, search demand and listing rating/review
  count. It does not renew review text, posts, website content or own categories.
- Discovery of new keywords between report builds is not part of this package.
- Product listings on Google are not observable for an unconnected profile.
- Prepared wording is a template or wording already drafted in the report; wording that names several
  services still needs the owner to check each.
- AI quality evaluation: not applicable to the recurring check, which calls no model.
