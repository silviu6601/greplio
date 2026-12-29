# Package 08: Continuous Growth Intelligence

Status: implemented on DEV, awaiting owner review. The latest matrix is "Final operational closure" at the end and supersedes older statuses above it. Not deployed to production. Roadmap release: R4 (weekly service).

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
6. `OpportunityCandidates` (rules `ci-1.2`) → `GrowthOpportunityEngine::monitor` (score, priority, decisions, resolution).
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

## Live verification test plan (approved and executed on 28 December 2026; results below)

One DEV location (Jerry's Auto Repair), one search, three rivals.

| Endpoint | Requests | Estimated |
|---|---|---|
| `v3/serp/google/maps/task_post` (queued points) | 9 | $0.0054 |
| `v3/business_data/google/my_business_info/live` (own + 3 rivals) | 4 | $0.0216 |
| `v3/business_data/google/my_business_updates/task_post` (3 rivals) | 3 | $0.0068 |

Estimated $0.034, maximum $0.05. It proves a renewed measurement is comparable with the retained one
and that rival services, hours and posts parse from real answers.

## Admin AI Brain modules

Each has prompts, knowledge, sources, schedule, costs, evaluations, approval, activation and rollback
at `/admin/ai-brain/{key}`. "In use now" shows the knowledge, prompt, provider and model each
operation runs, and offers another model as a proposal. Re-seeding the registry keeps names,
descriptions, research settings and administrator-approved prompts.

| Brief module | Registry key | State on DEV | Recommended initial version |
|---|---|---|---|
| Action planning (new) | `action_planning` | Proposal 42, evaluation passed | Knowledge v1 with prompt `weekly_action_advice` v2, deepseek-flash |
| Local ranking | `local_ranking` | Proposal 43, passed | Knowledge v1 |
| Competitor | `competitor_intelligence` | Proposal 44, passed | Knowledge v1 |
| Category (new) | `category_intelligence` | Proposal 45, passed | Knowledge v1 |
| Service (new) | `service_intelligence` | Proposal 46, passed | Knowledge v1 |
| Product (new) | `product_intelligence` | Proposal 47, passed | Knowledge v1 |
| Business | `business_manager` | Active | Keep v1 |
| Keyword | `local_search` | Active | Keep v1 |
| Growth opportunity | `business_growth` | Active | Keep v1 |
| Keyword discovery prompt | `profile_optimisation` | `growth_keyword_discovery_v1` v3 recorded as active (admin account, 27 December) | Keep v3 |

Nothing was approved or activated in this work. The proposals were written by the engineering agent
from operating rules, not produced by web research. Until the advice prompt is approved it runs on
development only, and production shows no advice.

The first evaluation run failed three knowledge-only proposals because the check required every test
business to cite their principles. It now requires at least one. The competitor proposal had been
routed to the report's identity-matching test, which does not use it; it now uses the advice test.

### Owner access to the DEV admin

No credential for the DEV admin account was available, so the admin pages were not verified on DEV.
No account was created and no check was bypassed. To verify:

1. Open https://dev.greplio.com/password/reset and enter the email of your administrator account.
2. Follow the emailed link and set your own password. If no email arrives, run
   `php artisan tinker` on the server and set the password yourself.
3. Sign in at https://dev.greplio.com/login and open https://dev.greplio.com/admin/ai-brain.
4. For each new module open the proposal, read its evaluation, then approve and activate it, or leave it.

Do not send the password to anyone. Email delivery for this reset has not been tested.

## Final operational acceptance (28 December 2026)

| ID | Correction or check | Status | Proof |
|---|---|---|---|
| FA-01 | Simulated values never reach a genuine business, including values and dates held from earlier checks | Verified | test `simulated`; DEV ten clean pages |
| FA-02 | A search asks only about the work it names; repair, installation and replacement stay distinct | Verified | work-type test; DEV transmission repair card |
| FA-03 | Unnatural searches rejected; uncertain ones listed apart as unchecked ideas, without invented volume | Verified | keyword quality test; DEV pages |
| FA-04 | Approval is offered only for a prepared artifact; seven distinct states | Verified | test `no approval`; DEV card check |
| FA-05 | Re-seeding keeps administrator settings | Verified | `WeeklyIntelligenceApprovalTest` |
| FA-06 | Draft, evaluate, approve, activate, change model, roll back (including the first activation) | Verified in tests and an isolated local copy; NOT VERIFIED on DEV | `WeeklyIntelligenceApprovalTest`; admin browser checks |
| FA-07 | Live paid renewal | NOT RUN: awaiting owner approval | Plan above. It needs a one-off bounded run; the schedule would not buy evidence that is still fresh |
| FA-08 | Connected Google profile handoff | NOT VERIFIED | See below |

**Connected profile dependency.** The one connected QA profile on DEV (location 76, NeoQRcode) has a
profile snapshot and a plan but no Place ID and no Business Growth Report evidence, so monitoring has
nothing to start from. Verifying needs a connected, authorized profile that also has a report: either
build a report for that business (paid data, owner approval) or connect a profile for a business that
already has one (owner sign-in with Google). The handoff is covered by automated tests only.
Nothing was published to Google.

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

- Application tests: 1,347 passed (7,967 assertions).
- Browser: 787 customer checks and 54 admin checks (isolated local copy), 0 failed.
- Ten clean pages (locations 78 to 87) use retained real evidence only. Two test answers given by
  the QA account earlier were retired first and are kept in history.
- Simulated history is shown only on three separate copies (locations 88 to 90), labeled as scenarios,
  with invented competitor data and re-dated weeks.

## Independent reviews

First revision: six blockers, all corrected. Revision `52f996e8`: five blockers, corrected in
`7debc9de`. Re-review: two blockers, corrected in `f1af773f`.

Final acceptance: four review rounds. `ae572930` had two blockers (other jobs on the same thing treated as
one service; ordinary professional searches rejected) and `d49a5551` one ("fixture" read as repair), all
corrected. On `df786722` no blocker is open in the code reviewed. Open: report builds can still run an
unapproved draft discovery prompt (backlog); FA-07 and FA-08.

## Known limitations

- The QA workspaces have no Google connection or subscription. A development-only setting lets
  monitoring reach them when it is set for a single command.
- Ranking, demand and listing renewal by purchase has not been exercised live.
- A discovered search has no map measurement: the schedule re-measures only searches the report measured.
- Hours are not compared when the listing was read in a holiday week, which includes all ten current readings.
- Connected-profile handoff is not verified. Product listings are not observable.
- A prepared description can name features never asked about (for example takeout or parking); the owner checks it before approving.
- Older weekly entries on the QA pages keep wording from earlier code.
- Search quality is decided by rules; a few odd but searchable phrases may still appear, marked unmeasured.

## Final operational closure (28 December 2026)

### Permanent rules added

- A paid collection outside the schedule runs only as one named, owner-approved, capped run
  (`greplio:authorized-collection`). It goes through the purchase ledger and restores the pause.
- A business's newest evidence is merged part by part; a free reading never makes a paid one stale.
- A search moves: idea or confirmation needed, demand measurement, map measurement, measured,
  opportunity, monitoring. An unmeasured search is never called a ranking gap.
- Demand that may belong to another trade is not assigned. Informational and online-tool searches are
  not treated as buying searches.
- Outside development, only approved and active prompts run.
- The owner page shows one weekly summary per week.

### Live verification (run `pkg08-live-20261228`, approved maximum USD 0.05)

| Item | Result |
|---|---|
| Requests | 16 ledger rows (1545 to 1560): 9 map points, 4 business profiles, 3 post lookups |
| Charged | USD 0.03375; provider history matches 16 of 16 tasks |
| Balance | USD 48.1322 before, 48.0984 after |
| Identical authorized rerun | USD 0 |
| Scheduled job afterwards | No paid item, ledger unchanged at 1560 |
| Defect found and fixed | The scheduled job first planned six repeat competitor lookups from its own older reading; the ledger ceiling refused them and nothing was charged |
| Comparison | Same search and grid, one day apart (point coordinates differ by at most 0.000001 degrees): Jerry's not found at any of 9 points both times; the set of rivals in the top three changed |
| Competitors | Names and Place IDs match; categories, hours and posts read; services and products not returned, shown as unknown |

A one-day comparison is not a trend. Some hours may reflect the holiday week.

### Traceability

| ID | Requirement | Result | Proof or reason |
|---|---|---|---|
| OC-01 | §3 Controlled live verification within USD 0.05 | PASS | Ledger, provider history |
| OC-02 | §3 Repeat buys nothing | PASS | After the fix above; `KeywordLifecycleTest` |
| OC-03 | §4 Keyword lifecycle for newly found searches | PASS in tests with a simulated provider; no further paid run | `KeywordLifecycleTest` |
| OC-04 | §5 Generic relevance and intent; consistent next-step wording | PASS | `KeywordLifecycleTest`; DEV pages |
| OC-05 | §6 Six proposals evaluated on cases where they apply | PASS | Evaluations 43 to 48 |
| OC-06 | §6 Evaluation shows the knowledge changes recommendations | FAIL | Only the local ranking case differs from the answer without the principles; 11 of 12 cases pass the same checks without them |
| OC-07 | §6 Approved source material | PASS for three modules (Google help pages); NOT APPLICABLE elsewhere (product rules, stated as such) | Proposals 48 to 50 |
| OC-08 | §6 DEV admin: view, edit, evaluate, approve, activate, model change, roll back | BLOCKED | No DEV admin credential and no `.keys` file on the server. Verified on an isolated local copy and in tests |
| OC-09 | §6 Only an administrator can act; seeding keeps settings; audit | PASS | `WeeklyIntelligenceApprovalTest` |
| OC-10 | §7 No unapproved prompt outside development | PASS | `UnapprovedPromptTest` |
| OC-11 | §8 Connected profile to the approvals workflow | PASS in an end-to-end test; live walk-through BLOCKED | The connected QA profile (location 76) has no Place ID and no report |
| OC-12 | §9 Quality of the owner page | PASS | DEV browser checks |
| OC-13 | §10 Regression, ten businesses, four widths | PASS | Test results and browser checks |
| OC-14 | Production deployment, Google publishing | NOT APPLICABLE | Excluded by the brief; neither done |

### AI Brain proposals on DEV (none approved or activated; no earlier active version)

| Module | Current proposal | Latest evaluation | Superseded proposal still listed |
|---|---|---|---|
| Action planning | 42 | 43, passed | none |
| Local ranking | 48 | 44, passed | 43 |
| Competitor | 44 | 45, passed | none |
| Category | 49 | 46, passed | 45 |
| Service | 50 | 47, passed | 46 |
| Product | 47 | 48, passed | none |

Rejecting a proposal or rolling back an activation is done on the module page; rolling back a first
activation leaves no approved version. Before these results, evaluations 31, 32 and 35 failed. The
causes were advice wording that mentioned an approval the owner cannot give, and a check that read a
denial as a claim; both were corrected and the runs repeated.

### Disclosures

- Location 84 (DEV copy of Jerry's) now holds the live readings, from one manual and one scheduled cycle.
- Test answers given by the QA account on location 89 were retired before each run and kept in history.
- DEV admin research has been refusing over-limit modules since 15 December (backlog).

### Verification and independent review

- Application tests: 1,363 passed (8,044 assertions).
- DEV browser checks: 995, 0 failed, thirteen pages at 1440, 768, 390 and 320. Admin browser checks on
  an isolated local copy: 55, 0 failed.
- Independent review of `163454ea` found six blockers. Five were corrected in `1f3e95a7`: vehicle parts
  read as home heating or online tools; demand for confirmed report searches bought again; searches
  queued while their question was open; an approved run able to buy again on a later day; repeated
  weekly summaries from re-dated QA records (the records are kept). The sixth is OC-06, a FAIL.
- Deferred from that review: a career-intent search ("dental hygienist") can be queued for a map
  check; two branches with one name are not distinguished.
- Re-review of `1f3e95a7`: blockers one to five closed, no new blocker; minor items are in the backlog.


## 29 December 2026 — Keyword research and opportunity discovery corrective slice

Owner requested the recurring keyword feature, not a redesign of the frozen report. Baseline main `9cb4eb04b3d29a1b2b2f2db59de0561d3d7bad22`. Retain CI-01/02/03/07/08/09/13/17 and G1-03/G2-04; no release advancement. This slice changes the existing Weekly Summary / My AI Manager (selected tenant/location), no new routes or tables.

| ID | Given / when | Expected result and proof |
|---|---|---|
| CI-01-K1 | Known customer keywords plus new suggestions, including career searches and measured but irrelevant phrases | Drop noncustomer intent even if volume is high; uncertain terms do not become growth opportunities. Test classifier and existing discovery flow. |
| CI-02-K2 | A demand refresh is due with accepted, declined, unknown and unrelated suggestions | Only eligible customer queries are sent to the existing keyword-volume adapter; no new paid calls in test; do not buy a declined search again or renew its map. Test planner and provider argument list. |
| CI-08-K3 | A provider returns no volume for a requested phrase or all map points fail | Distinguish unavailable from zero, low demand and actionable; no fabricated numbers or ranking opportunity. Keep the existing retry/cadence and show reason in UI; test empty/zero and failed points. |
| CI-09-K4 | An owner answers a service question after a scan exists | Decline or unresolved question is respected before ranking state; persisted decisions used by existing run and opportunities; no new profile write. Test lifecycle and existing connected handoff. |
| CI-17-K5 | AI discovery runs with approved knowledge available or no approved prompt | Do not activate drafts via this package; use existing configured DeepSeek Flash and deterministic eligibility safeguards. No changes to approved model/prompt. |

Provider research: Google search keyword impressions are monthly location-level Search/Maps profile discovery counts or thresholds (https://developers.google.com/my-business/reference/performance/rest/v1/locations.searchkeywords.impressions.monthly/list). DataForSEO Ads volume supplies geographic estimates, grouped close variants and may omit results (https://docs.dataforseo.com/v3/keywords_data/google_ads/search_volume/live/). Never treat these as Maps volume or unique customers. The existing bundle.social GET adapter is documented and tested at request level, but not wired into the recurring discovery cycle. Next bounded slice must verify real selected profile, response schema/pagination, retention and disconnect purge before storing connected search terms; distinguish value/threshold, period and provider from public market volume. Website/competitor review terms are inputs to semantic discovery, not proof of services. GSC and autocomplete are subsequent optional providers. No added cost ceiling, paid scans, external writes, changes to frozen report or billing.
