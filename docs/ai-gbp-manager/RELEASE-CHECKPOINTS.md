# Greplio release checkpoints

**Active implementation release R5 · R5.1 independently reviewed; local functional completion still required; R6 closed; DEV, live provider, formal quality and owner gates remain open · 20 December 2026**

[Master roadmap](MASTER-ROADMAP.md) · [Package history](FEATURE-ROADMAP.md) · [Acceptance contract](GROWTH-AUDIT-VNEXT-CONTRACT.md) · [Backlog](BACKLOG.md)

Start here before implementation and before recommending another release. Update this register in the delivery and after independent review. An implementation summary is a list of claims to test. No release advances on the author's own verdict. Use checkpoints within one substantial delivery, without pausing for routine approvals.

## Current decision

**R5 remains active, with owner-directed product-value scope. R6 is not authorized.** See [Independent R5.1 review](#independent-r51-review) and [Owner-directed scope adjustment](#owner-directed-scope-adjustment). SaaSykit billing implementation and Stripe validation are deferred outside this package; owner reports billing works. Focus on the actual AI management customer experience using real public business data and isolated QA locations even without OAuth. No further broad report redesign, production acceptance or external write permission.

Independent review of `bb5e191adc69ecff9de53b035460e0ca541ae269` permits R2 implementation. R1's local functional checkpoint is cleared for development sequencing; formal 90/100 quality, independent live browser reproduction, DEV deployment and actual owner acceptance remain open. No R1 polishing loop before R2. Carry forward only documented P0/P1 defects that affect the connected journey; retest remaining evidence/quality items during integration and before launch. The 100 USD shared development daily ceiling remains authoritative. See the latest review below.

| Release | State | Decisive evidence required |
|---|---|---|
| R1 · Free audit | Local functional clearance; formal acceptance open | Complete real public journey and evidence agreement across all report sections |
| R2 · Connected owner | Functional advancement cleared; formal acceptance open | Correct location, remembered decision, approved diff and secure manual handoff |
| R3 · Execution | Partial functional proof; two P1 regressions required; live gates open | Independently observed result and read-back for each promised operation. Manual work tracked separately |
| R4 · Weekly management | Conditional functional advancement; integration/external gates open | Real review, draft, photo and alert workflows including quiet and declined cases |
| R5 · Subscription and results | Active; R5.1 partial implementation, local completion required | Actual recurring operations, actionable product value, period-correct monthly report and integrated browser evidence; billing deferred by owner |
| R6 · Pilot | Queued | Actual usage, renewal, cost and inquiry denominators |
| R7 · Expansion | Deferred | Pilot evidence justifies the selected addition |

## Checkpoints for every delivery

| Check | Owner and timing | Required proof | R1 status |
|---|---|---|---|
| C0 · Baseline | Implementer before edits | Read roadmap and last decision. Record branch, SHA, DEV version, before artifacts, scope, expected outcomes and held-out cases. | Reported start 2260651c · review baseline 8f6904b0 · remediation candidate in Git history |
| C1 · Working journey | Implementer during build | Run the normal application end to end using genuine data. Record inputs, location, time, provider, snapshot and resulting UI. Include a negative case. | Fresh local Radiant journey captured, including autocomplete and standalone registration; three fresh provider source audits with final retained-evidence replays; progress frame duplicates report frame |
| C2 · Delivery | Implementer before handoff | Full evidence manifest, actual tests and failures, measured costs, known gaps, complete HTML, PDF, screenshots, ZIP and checksum. Record deploy status separately. | Public fresh ZIP and 134 indexed files verified; HTML/PDF/JSON, desktop/mobile and browser captures reviewed; DEV verification pending |
| C3 · Independent verification | Independent reviewer before recommending next work | Open all supplied links, inspect actual output, recompute key figures and reproduce the primary journey. Record discrepancies and independent scoring. | Reviewed all three fresh HTML reports, matching PDF text, JSON, screenshots, logs and submitted evidence at bb5e191a; no independent running-app reproduction or complete rubric score |
| C4 · Release decision | Independent reviewer after C3 | Record candidate SHA, reviewed evidence, verdict, blockers, deferred issues and next authorized scope. Update the active release only when accepted. | Independent local functional clearance to advance R2; remaining formal R1 acceptance gates retained |

### Independent review procedure

1. Compare the claimed revision with GitHub and the deployed build where available. Inspect affected implementation and test assertions. A branch head alone cannot prove deployment. Re-run relevant checks where accessible, otherwise identify the unverified steps.
2. Maintain a per-link inventory with artifact ID, expected business, observed content, version, result and reason. Check every supplied link including old comparisons, HTML, images, JSON, prompts, costs and archives. Verify the ZIP digest, extract it safely and inspect contents. An HTTP success, login page, wrong business or demo card cannot verify the intended workflow. Keep sensitive URLs and customer data outside Git.
3. **Always open the real HTML reports.** Read every submitted report, compare before and after, expand details and inspect screenshots. Reproduce the primary workflow through the browser at 390px and 1440px, check 320px overflow, keyboard use and CTA destination. Distinguish live app, standalone capture, historical replay and fresh run. Never infer visual acceptance from text extraction alone.
4. Choose independent examples including a previously unseen US business, a healthy or sparse profile and a conflicting case. Recompute decisive claims using permitted source evidence. Match business, intent, period, geographic scope, denominators, plan IDs and timestamps across provider, JSON, HTML, PDF and connected state where applicable. Trace each leading recommendation. Compare generated content against actual inputs. No synthetic evidence for customer acceptance.
5. Record technical, intelligence, visual and owner-usefulness findings separately. Apply the predefined independent rubric and 90/100 target. Never average away a critical failure. Unavailable proof stays unverified. Keep the existing contract and any stricter gates. No unauthorized writes, messages or charges during testing.
6. Fix P0/P1 in a consolidated pass, rerun affected checks and preserve unrelated accepted work. Put P2/P3 in BACKLOG.md with examples. For every update state what passed, what failed, what could not be checked and what happens next. Do not start the next release until an independent decision permits it.

## Initial inspection record · 19 December 2026

Historical inspection only. Seventeen stored reports were reopened for HTML content. All had the eight inspected sections including reputation and growth plan. Seven reported no observed post results. No fresh end-to-end R1 run, authenticated reproduction or new visual acceptance is claimed.

| ID | Finding | Check required to close | State |
|---|---|---|---|
| A1 | Package 05 Roto-Rooter opening, opportunity list and first week present competing priorities. | Trace one lead action across the report. Explain dependency order. Keep the repair estimate of 320 separate from installation in the historical fixture. Recompute 0/49 and competitor 63.3% from source. | Fixed in R1 candidate · independent verification pending |
| A2 | Lincoln Park Zoo and Art Institute show three opening tasks alongside no high-confidence opportunity. | Distinguish investigations from required decisions. Verify a no-action case without filler. | Fixed in R1 candidate · independent verification pending |
| A3 | Deljo phone mismatch may represent tracking. Roto-Rooter sampled 50 of 8,590 reviews, 45 written. | Verify uncertainty, review denominators and evidence dates. Check no-result posts never become a claim of inactivity. | Regression R1 |
| A4 | Package 06 selector and opportunity lifecycle/type mismatch identified by source review. | Reproduce eligible and declined cases in authenticated UI. Fix shared impact in R1 and prove the connected path in R2. | Verified by targeted tests · connected path remains R2 |
| A5 | Publishing, live profile changes and subscription metrics remain unproven for this release. | Verify authorized operation and read-back separately. Resolve or isolate the ARPU discrepancy before billing analytics are relied on. | R3–R5 |

## Append-only review log

Do not overwrite earlier decisions. Link superseding evidence and identify which prior result changed. Use sanitized evidence references and retain a durable fallback when signed links expire.

| Date / release / checkpoint | Candidate SHA and DEV revision | Reviewer and role | Evidence IDs and checks performed | Observed result and gaps | Decision and next step |
|---|---|---|---|---|---|
| 2026-12-19 · R1 · baseline | d3393764 · DEV unverified | ChatGPT · planning review | Historical 17 HTML reports, Package 05 HTML and Package 06 source and demo | A1–A5 above | Open · establish C0 and deliver R1 |
| 2026-12-19 · R1 · delivery | c4118c47 · DEV unverified | Codex · implementation | Unified Growth Plan service, GOE recommendation_class, presentation integration, retained-evidence replays for Roto-Rooter, Art Institute and Lincoln Park Zoo, targeted tests | Summary, Growth Opportunities and 30-day plan now share GOE opportunity keys; no-action cases contain no filler. Fresh provider run blocked by total public testing budget exhaustion. Visual acceptance not performed by Codex. | Awaiting evidence · independent review and DEV deployment required |
| 2026-12-19 · R1 · C3/C4 | e6492f94 · DEV unverified | ChatGPT · independent source review | Checked branch, both submitted commits and 2260651c…e6492f94 diff. Reviewed presentation, snapshot, engine, unit tests and Blade. | Findings R1a–R1d below. No score, visual or runtime acceptance. | Changes required · one consolidated R1 follow-up |
| 2026-12-19 · R1 · remediation delivery | b137166c · DEV unverified | Codex · implementation | R1a eligibility model, R1b calendar bounds and measurement display, R1c presentation version and legacy reconciliation, R1d evidence recovery and budget/deployment diagnosis. Targeted and report-rendering tests plus regenerated retained-evidence HTML/PDF/screenshots. | Strength-only, question-only and measurement-only cases now select correctly; plan stays in weeks 1–4 and defers overflow; stored presentations upgrade via PRESENTATION_VERSION 10. Fresh unseen provider run still blocked by committed `$98.08896` vs `$56` total cap. DEV deployment credentials and signed URL remain unavailable. Visual acceptance remains with independent reviewer. | Awaiting evidence · independent review required |
| 2026-12-19 · R1 · C3/C4 | 8f070b8c · delivery ec1bcea6 · DEV unverified | ChatGPT · independent source and metadata review | Release tag resolves to tested SHA. Three later commits are records only. Source and tests address eligibility, four-week calendar, overflow, measurement rendering and version 10 reconciliation. | No independent runtime, full-suite, HTML, PDF or visual verdict. See evidence decision below. | Awaiting evidence · no new feature patch requested |
| 2026-12-19 · R1 · evidence access | 8f070b8c · delivery ec1bcea6 · branch head aaa5699d · DEV unverified | Codex · evidence delivery | Committed directly inspectable HTML, PDF, sanitized JSON, desktop/mobile/section screenshots, browser journey, test logs, read-only budget investigation, deployment dependency and cost estimate under `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/`. Verified public/internal budget separation and CTA redirect chain read-only. | `$98.08896` was the mixed aggregate usage-day rollup; public committed is `$1.229832` and internal is `$96.879128`. Google Places returned no headless suggestions, so listing autocomplete click could not be captured locally. DEV and signed HTTPS delivery remain unavailable. No new paid calls were made. | Awaiting evidence · independent review required · R1 remains open |
| 2026-12-19 · R1 · fresh validation | 5152d672 · DEV unverified | Codex · implementation | Reviewed shared `$100` testing budget, fixed AI double counting and test isolation, switched the two OpenAI-pinned generation prompts to DeepSeek Flash, and ran three fresh unseen-business audits through the real pipeline: Radiant Plumbing, S & D Plumbing and Terry Black's Barbecue. | Fresh DataForSEO spend `$1.065680`; settled AI spend `$0.074364`; combined accounting commitment `$2.583164`. Radiant and Terry Black's completed with AI; S & D Plumbing hit the conservative AI output validator and used deterministic fallback. Local browser journey passed through autocomplete, generation, calculator and standalone CTA to `/register`. DEV and signed HTTPS delivery remain unavailable. | Awaiting independent functional review · R1 remains open |
| 2026-12-19 · R1 · C3/C4 | Evidence d3d4629b · replays 8f070b8c | ChatGPT · independent review | ZIP SHA-256 and integrity passed. 95 indexed checksums passed. Three HTML, PDF and growth JSON sets matched the ZIP. Inspected desktop/mobile samples, browser captures and logs. | Roto-Rooter priorities match across three sections. Zoo and Art Institute have no growth priorities but retain prepared tasks. No week five. CTA capture duplicates opening. No successful Places selection, registration landing, fresh provider run or observed owner. | Awaiting evidence · demonstrate logged-out selection through registration on HTTPS. No broad R1 rework. |

| 2026-12-19 · R1 · C3/C4 | bb5e191a · DEV unverified | ChatGPT · independent artifact and source review | Downloaded and integrity-tested fresh release ZIP, SHA-256 `79a10494b9eda93ac0c47f3af39a8932a16fa1066089d156e1886257f34af463`; 134 direct indexed Git artifacts match checksums. Inspected three HTML reports, PDF text, JSON, desktop/mobile sections, browser captures, budget and test logs; compared branch/commit. | Radiant and Terry Black's have no forced high-confidence action. S & D has consistent three priorities, with deterministic fallback and no fabricated demand. Radiant autocomplete and registration have distinct captured states. Generation frame 05 duplicates completed-report frame 06. Final reports replay fresh source observations with corrected AI routing. No independent live session, actual owner, complete rubric or DEV deployment. | Local functional clearance to implement R2; formal R1 acceptance pending. See review below. |
| 2026-12-19 · R2 · implementation | ce107d17 · DEV unverified | Codex · implementation | Added tenant/location claim fields to free-audit connections, implemented `FreeAuditClaimService`, wired the `Registered` listener and registration redirect, fixed shared-budget AI double counting, added claim regression tests and authenticated browser evidence. | A completed anonymous free audit is now claimed into a tenant location after registration; growth opportunities are re-bound to tenant/location; the authenticated Profile Growth Plan shows an exact prepared service diff with publishing disabled. Browser evidence uses a simulated connected location because live Google OAuth and DEV HTTPS are unavailable. | Awaiting independent R2 review · R2 remains active |
| 2026-12-19 · R2 · C3/C4 | 165af1c9 · DEV unverified | ChatGPT · independent source and evidence review | Reviewed commit, 9 indexed artifacts, ZIP, simulated UI captures, test source and logs, registration, claim and scheduled cleanup. | Cleanup includes claimed teams. Approval failed in mobile capture. Images 02 and 03 match exactly. No connected HTML or complete owner journey supplied. | Changes required · one consolidated R2 follow-up before R3 |
| 2026-12-20 · R2 · C3/C4 | 4b6daaa5 · local simulation | ChatGPT · independent artifact and source review | ZIP, all 16 indexed files, four HTML pages, seven screenshots, state, logs and claim/cleanup code | Approval and manual instructions observed. Expiry check, contradictory service/current state and missing end-to-end proof remain. | Changes required · focused R2 closure only |

Verdicts are **Awaiting evidence**, **Changes required**, **Blocked** or **Independently accepted**. Only a separate reviewer may issue the final verdict. A fresh delivery starts a new review entry.

## R1 review · e6492f94 · 19 December 2026

The public summary and weeks now use UnifiedGrowthPlan. The delivered scope is a partial R1 improvement. Keep R2 queued. These findings come from source inspection, not a fresh provider run.

- **R1a · Action eligibility.** GrowthOpportunityEngine.php lines 803–877 classifies strengths but still selects detected rows for priority slots. A lone strength can become both working and actionable. UnifiedGrowthPlan adds a publication-dependent Maps follow-up for any nonempty priorities. Test strength-only, question-only, measurement-only and actual actionable cases through the engine and rendered public route. Keep optional drafts and connection separate from required changes.
- **R1b · Calendar.** UnifiedGrowthPlan.php lines 149–178 fills groups of three from week two. Nine pooled actions place remeasurement in week five, one places it in week two despite a week-four label. Bound the plan to weeks 1–4, defer overflow and show relevant success checks and timing. The current HTML week row omits measure and follow_up. Verify mixed and full-capacity cases.
- **R1c · Existing reports.** ReportSnapshot presentation version remains 9. Unchanged fingerprints reuse the stored body and ProspectReportPresentation returns nonempty stored opportunities verbatim. Prove an existing completed URL upgrades safely without clearing cache manually or rewriting historic evidence. Check legacy rows lacking recommendation_class. The healthy unit test passes states at the wrong nesting level.
- **R1d · Evidence.** The three submitted links establish Git history only. No accessible R1 archive, HTML, PDF, screenshots, test logs or fresh unseen journey. No GitHub workflow runs returned for either linked SHA. The reported expected ARPU value 0.51 differs from AGENTS.md line 111 (6.67). Compare failing assertions at baseline and candidate before calling it unchanged. Recover and share existing artifacts immediately. Diagnose the public test budget and DEV deployment separately. Preserve caps and credentials. Confirm the full audit scope against MASTER-ROADMAP.md with proof or an explicit gap per item.

## Evidence decision · 8f070b8c

- [GitHub release](https://github.com/silviu6601/greplio/releases/tag/r1-remediation-8f070b8c) lists a 75,865,155-byte ZIP. GitHub's published digest matches the pinned manifest and checksum file. The checksum file itself hashes to the sidecar asset digest. The GitHub connector cannot fetch binary release assets and the signed-out browser returned 404. No ZIP contents were inspected. No numerical quality score.
- Evidence recovery first. Preserve existing ZIP. Commit sanitized, inspectable HTML, screenshot previews, matching PDF and source/test excerpts for the three replays directly under the evidence folder. Link the exact application revision and distinguish the older archive in the coverage matrix. Verify the logged-out navigation and CTA separately. If a fresh run is blocked, record it as such.
- Coverage matrix records 30 awaiting verification, four partial and one blocked. Defer polish. Reopen implementation only for a demonstrated essential gap.
- ProspectBudgetService.php lines 83–119 select different limits but count the same usage-day totals. Reconcile public and internal categories, reserved versus settled and actual billed amounts read-only before any owner decision. No spending, cap changes, resets, deployment or credentials authorized by this review.

## Development budget decision · 19 December 2026

The owner selected a maximum of USD 100 per application day for testing. Public test audits, internal benchmarks and AI reservations share this ceiling in local, dev, development, test and testing environments. Positive budget authorization, feature permissions, provider rights, pauses and individual operation limits still apply. The test ceiling replaces aggregate lifetime and monthly caps in these environments. Production retains its existing configuration. Existing ledger rows are untouched. Overlapping audit and AI entries can conservatively reduce available headroom. The ceiling controls reservations, not provider invoicing.

Verification before handoff included PHP syntax checks, six environment checks and eight arithmetic cases using isolated PHP. Run the new Laravel regression in the application and verify the actual environment and worker configuration before paid tests. PHPUnit defaults to configured-limit regression coverage and the shared-budget case opts in. Historical application logs predate the change. No live settings, billing records or deployments were changed in this review.


## Independent R1 fresh-evidence decision · 19 December 2026

- Reviewed candidate: `bb5e191adc69ecff9de53b035460e0ca541ae269`. [Pinned evidence](https://github.com/silviu6601/greplio/tree/bb5e191adc69ecff9de53b035460e0ca541ae269/docs/ai-gbp-manager/evidence/r1/2026-12-19-fresh-validation), [ZIP](https://github.com/silviu6601/greplio/releases/download/r1-fresh-validation-39091f16/greplio-r1-fresh-validation.zip). All 134 indexed files verified; archived ZIP digest independently computed and matched. Test logs record 26 + 5 passing tests; not rerun by reviewer.
- Fresh provider source reports 658–660; final rendered reports 661–663 replay those inputs, two with regenerated AI and S & D deterministic analysis fallback. Do not equate replay with fresh paid provider requests at the final IDs or claim all three were browser journeys.
- Radiant: 145/147 points found; 34% top-three coverage, 114/147 top ten. No forced priority. Keyword variants are near-duplicates and worth improving later. S & D: 147/147 found, 82.3% top three, three consistent headline/plan opportunities; garbage-disposal-repair top-three comparison 23/49 vs 49/49. Missing demand is not presented as measured demand. Terry Black's: 49/49 top three on one measured query; no forced action. Three reports stay within four weeks. Priorities trace to the exported plan; no claim to have independently fetched provider originals.
- Observed actual desktop and mobile captures. Presentation is readable but long and dense. Return to distinct commercial keyword selection, competitor relevance, sparse-evidence handling, fallback phrasing, mobile density and premium quality in the integration/optimization stage. Confirm selected and measured keyword consistency, especially Radiant variants and Terry Black's one-query case. Do not fabricate extra grids or promote weak evidence. No 90/100 score is assigned.
- Single logged-out Radiant automated browser journey shows real suggestions, selection, report, expansion, calculator, and local standalone registration. Inline CTA opens provider connection/sign-in. Screenshot 05 is byte-identical to screenshot 06, so queued/progress state is not independently proven; capture distinct frame during R2 regression. No genuine owner or independent runtime reproduction. Local HTTP is not DEV HTTPS. Keep both deployment and owner proof gates open.
- Successful accounted provider + AI spend USD 1.140044, including USD 1.065680 provider-reported and USD 0.074364 settled AI; USD 1.443120 failed/worst-case reservations are not billed costs. Combined commitment USD 2.583164 under USD 100/day shared testing ceiling. The costs document says production database records while the application says local: confirm test database/worker isolation before R2 paid work. Production settings unchanged by this review. No new paid calls.
- Decision: proceed with **R2 only**. Local functional evidence supports advancement; it does not waive the original independent quality rubric, exact DEV verification or pilot/launch gates. No authorization for live GBP writes, messages, customer billing or production changes. R2 must prove exact-location authorized claim, remembered service decisions, reconciled public/managed facts, one safe service diff, approval invalidation, manual handoff and opportunity-to-content consistency. Capture the progress state while reusing the normal audit path. No R3 until separate review.

## R2 independent review of 165af1c9

[Reviewed commit](https://github.com/silviu6601/greplio/commit/165af1c94a3dad78fbb63c88fe88a7e3301d9024) · [Submitted files](https://github.com/silviu6601/greplio/tree/165af1c94a3dad78fbb63c88fe88a7e3301d9024/docs/ai-gbp-manager/evidence/r2/2026-12-19-connected/) · [ZIP](https://github.com/silviu6601/greplio/releases/download/r2-connected-165af1c9/greplio-r2-connected.zip)

The ZIP passes integrity testing and matches the sidecar (SHA-256 `ad2cc2fcb60baa0e8eadfae46a6f070c8516ac5112dd3e6a93be7cad4b617024`). All nine indexed Git files match their hashes and ZIP copies. The checksum list is external. Logs record 11 and 36 passing tests in two selections. No independent runtime, full-suite, live OAuth, owner or DEV verdict. The budget fix predates this diff.

1. **Connection lifetime.** FreeAuditClaimService reuses the temporary team. The hourly free-audit:cleanup command invokes cleanupExpired(), which includes claimed expired rows and requests disconnection. Fix the transfer of ownership, including concurrency. Prove claimed teams survive expiry while unclaimed ones are cleaned. This is a source finding. Live disconnection was not attempted.
2. **Claim integrity.** Verify explicit workspace authorization, completed and current matching report, channel, team and existing claim before assigning access. Make the transaction exclusive and retries idempotent. Guard against rebinding or channel changes. Handle failed provider reads truthfully. The new test seeds a session, mocks a disconnected refresh and expects connected. Prove actual registration and existing login paths from both public entry points, including prospect_conversion and free_audit_conversion continuity.
3. **Owner outcome.** Image 01 calls water heater repair confirmed and also requests confirmation. Image 02 shows an empty current list. Image 03 is byte-identical to 02. Image 04 shows an approval rejection after a value change. Preserve stale protection and demonstrate a separate unchanged approval, durable manual handoff and preserved existing services. Verify decline, correction, defer, refresh, resolved gaps and eligible/declined Content Center behavior.
4. **Next delivery.** Use real retained or fresh public observations with distinct labels for simulated managed state. Provide sanitized app-rendered HTML, distinct screenshots, before/after state, test results, costs and pinned release evidence. No external mutations. Keep live OAuth and DEV verification open if unavailable. Defer cosmetic work.

## R2 follow-up implementation · 20 December 2026

One consolidated R2 follow-up after the `165af1c9` review. Candidate implementation is recorded in the delivery commit; this register entry is not an acceptance verdict.

- Cleanup now excludes claimed rows and defends against disconnecting a team used by a managed location. Claimed connections survive the temporary OAuth window; abandoned unclaimed teams are still disconnected.
- FreeAuditClaimService validates current user, workspace access, exact team, exact channel, completed report, matching business identity and existing claim ownership under an exclusive lock. Repeated claims are idempotent. Team-scoped service decisions are adopted onto the managed location.
- Registration and login both retry a pending connected-audit claim. The public standalone conversion route continues into an authenticated Google connection step instead of being discarded.
- Provider read failures keep a valid authorization in the connecting state; an unverified or stale profile is never presented as current.
- Service eligibility, question rendering and content topics now share confirmed/declined lifecycle state. Measurement-only opportunities are excluded from service-list preparation.
- Approval now uses a recent cached profile read when available and still rejects stale evidence. Tests cover unchanged approval, stale rejection, preservation of existing services, manual handoff rendering and decision persistence.

Independent R2 functional acceptance, live Google OAuth, DEV HTTPS and owner observation remain open. Do not advance to R3 without a separate review decision.

## R2 follow-up review

20 December 2026 · [Application](https://github.com/silviu6601/greplio/commit/4b6daaa589493494e6729fd9c88b7d4e2ac9fe0b) · [Evidence](evidence/r2/2026-12-20-connected-v2/README.md). ZIP SHA-256 0bdccc0304d946f62b13593196d32cafa6935d6f3e7c8e63a2b45a2383c029f3, archive integrity passed and all 16 indexed files matched individual downloads. Local simulation only. No independent runtime, live OAuth, owner or DEV verification.

- Retain cleanup exclusions and team protection, locking, repeat claim handling, visible approval of action 144, two preserved services, manual instructions and stale rejection. No live mutation or concurrency certification.
- Claim service has no expiry guard for a first claim before scheduled cleanup. Check connection and report freshness under lock, preserve valid existing claims after temporary expiry, enforce management permission for explicit workspaces and provide a working multi-workspace choice. Trace original report and exact branch through both entry paths, including same-name locations.
- Approved HTML still offers Add and Confirm Water Heater Repair, both with Prepare improvement. Content Center repeats the same topic and has an empty queue. Unavailable read banner coexists with current assertions. State export reports connection error and no decision rows. Demonstrate one consistent service decision, declined suppression, safe stale history, actual draft and reload from the normal UI.
- Demonstrate stale regeneration preserving AC Repair. Provide owner-reported manual completion separately from provider verification. Confirm any additional replacement claim or omit it.
- Targeted log shows 47/167 vs summary 55/198. Recover named logs. Full log shows 1009 passes and the known ARPU failure; inspect assertion order. No broad R1 or cosmetic cycle. Live integration gates remain explicit.

## R2 final functional closure implementation · 20 December 2026

Starting revision: `13d4a3024ab30ded16690d7e2790430a7159fb57`. Tested
implementation revision:
`0cbb4630ec98e06928b5303e1cc8e5817c04b803` (rebased on `69eccf0a`). Evidence:
`evidence/r2/2026-12-20-r2-closure/`. This register entry is not an acceptance
verdict.

- Claim integrity: an unclaimed connection that passed its temporary OAuth
  window is rejected under the existing lock, while a successfully claimed
  connection remains idempotent after temporary expiry.
- Authoritative profile status: the dashboard distinguishes connecting,
  connected, stale and failed-read states. A failed or unavailable latest read
  shows a distinct warning and the page never presents stale data as the
  current Google profile.
- Service identity: differently cased service names resolve to one identity,
  so one authoritative opportunity is shown and one content topic is produced.
- Opportunity lifecycle: confirmed services render as ready-to-prepare, not
  awaiting confirmation; an opportunity with an open or approved action is not
  offered again for preparation.
- Evidence and QA pipeline: historical known-defect benchmarks are separated
  from current-package acceptance, `qa:verify` requires an explicit evidence
  folder, archive checksums are split from payload checksums, and reported test
  counts come from delivered logs.

Real authenticated DEV verification used `tomtoe6600@gmail.com` on
`https://dev.greplio.com`; the connected `NeoQRcode` location's profile review
is blocked by the monthly AI budget. The full ready/prepare/approve journey is
therefore labelled simulated connected profile. Live Google OAuth, DEV HTTPS
and observed owner acceptance remain open.

### Independent artifact review — 2026-12-20 — candidate 7d0134f8

R2 remains open. Do not start R3. Reviewed the pinned ZIP, 30 matching
payload checksums, seven HTML captures, screenshot previews and both DEV
mobile captures at full size, logs and selected source. No independent live
account session or deployed SHA verification. Logs support 54/164 and 2/12,
plus 1016 passes and one known ARPU failure. Simulated preparation and
approval preserve both existing services and label manual handoff.

- Protect evidence first. The public HTML contains CSRF values and Livewire
  state, and public notes identify the test account. Sanitize before export,
  replace affected current copies including ZIP and check historical exposure.
  Do not rewrite shared history without approval.
- DEV captures 02 and 04 at 390 show a dim overlay and overlapping navigation.
  Reproduce with fresh mobile contexts and settled resize. Capture real menu
  navigation. Capture 03 is a 213 x 28 label crop and the script uses a direct
  profile URL. Location selection and reload persistence remain unproven.
- Reconcile DEV HTTPS claims with deployed SHA. Trace monthly AI refusal
  separately from shared daily spend. Do not bypass limits. Distinguish
  profile retrieval from AI interpretation. Preserve live OAuth and owner gates.
- Resolve ready-state premature preparation and unexplained 0% coverage.
  Prove changed evidence rejection and regeneration, owner decisions and one
  eligible saved draft after reload. Limit work to outstanding R2 criteria.

## R2 final functional correction implementation · 20 December 2026

Starting revision: `6d466c0d9db35dc4b7118b6d32be0203a5cc8783`. Evidence:
`docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-final/`. This register entry is
not an acceptance verdict.

- **Evidence protection.** Added a shared sanitizer that strips CSRF tokens,
  serialized Livewire state and private account identifiers before artifacts
  enter the tracked evidence tree. The previous closure folder was re-sanitized
  and re-zipped. `evidence-verify` now rejects populated CSRF/Livewire values
  and the private test account; four node tests cover safe and unsafe fixtures.
- **Mobile rendering.** Filament's mobile drawer now stays below the topbar on
  every breakpoint, and the dismiss overlay no longer covers the topbar. The
  capture helper uses fresh mobile contexts and waits for layout readiness
  instead of shooting mid-transition.
- **Real navigation.** DEV and simulated journeys click the actual
  `Manage location` → `Profile growth plan` menu; the resulting URL, reload
  persistence and a two-location switch are recorded.
- **Budget reconciliation.** The DEV and local QA hosts run `APP_ENV=production`,
  so the legacy USD 30 monthly AI limit blocked reviews. `TestingSpend` now
  recognises configured development hosts and applies the shared USD 100/day
  ceiling there; production budget policy is unchanged. One controlled DeepSeek
  reservation settled at USD 0.000264 and was counted once.
- **Profile facts on AI failure.** A failed AI review keeps verified profile
  facts visible with the message "Your Google profile was retrieved. AI
  recommendations are temporarily unavailable."
- **Opportunity lifecycle.** Duplicate service opportunities are superseded
  across scopes, unknown evidence coverage no longer renders as a misleading
  0%, and a stale proposal regenerates in place against changed evidence
  without dropping existing services.
- **Real AI content.** One genuine DeepSeek Flash Google post draft was
  generated through the centralized AI Brain, policy-validated, saved and
  verified after reload.

Independent R2 functional acceptance, live Google OAuth, deployed DEV revision
parity and an observed owner session remain open. Do not advance to R3 without
a separate review decision.

### Independent R2 final-correction review — 20 December 2026 — delivery 5a38a51c

Reviewed remotely downloaded ZIP (SHA-256 a9962eda75d2e919bb9caae942692ccdf502dc8db535294091781437fed4a70c), ten application HTML files, generated draft, navigation/state JSON, all 20 screenshot previews and full-sized simulated mobile drawer screenshots, budget records, tests and selected source. Archive integrity and all 47 external payload checksums match. The ZIP itself omits checksums.sha256, so it is not self-verifying. Logs corroborate 50/146 targeted, four sanitizer tests and 1021 passes plus known ARPU failure. CSRF/Livewire values in new HTML are redacted; historical exposure and private IDs remain separate matters. No independent live session, provider readback or runtime revision certification.

Retain successful fixes: real DEV review completion evidence, menu-navigation and reload evidence, simulated mobile layout at 390/320 and open/closed drawer, retained profile facts after AI failure, canonical opportunity and coverage display, named stale-regeneration integration test preserving all four services, genuine DeepSeek draft persisted in content queue. Restaurant is navigation/empty case only. The draft's input provenance and the 320-search fixture claim are not a fresh provider validation. Do not infer universal business intelligence or live execution.

Decision: no broad R2 rewrite. R2 remains open for one narrow safety/functional gate before R3 implementation. R3 read-only capability preparation may continue. Blocker: TestingSpend selects relaxed DEV budget using request()->getHost() with development allowlist/default test flag; bootstrap/app.php defaults to trusting all proxies and forwarded host. An actual production exploit is not established, but budget policy must depend exclusively on trusted deployment configuration, never client-controlled Host/forwarded headers. Add negative tests with production config plus dev/localhost headers, verify queue/HTTP consistency and shared ceiling. Guard new r2:reset-simulated command with explicit nonproduction deployment and isolated QA fixture identity before any deletions; a name substring alone is inadequate. No production testing or changes.

Also resolve bounded lifecycle evidence: sim-profile.html still claims the proposal was prepared while offering Prepare improvement, with zero awaiting approval; saved content topic still offers Prepare post (verify existing draft prevents unintended duplicate paid generation; suppress or link to existing draft). Stale regeneration is demonstrated in a backend integration test only; use one normal browser journey for prepare/stale/regenerate/approve/reload with exact four services. Complete fresh mobile DEV captures, verify deployed application identity, and include internal payload checksums in archive, actual URLs, safe public exports and per-feature proof. Reuse earlier evidence and defer broader wording/density, restaurant content, and recurring quality work to assigned roadmap releases. No live writes without separate authorization. Independent functional advancement decision after this bounded check only.

## R2 final safety gate implementation · 20 December 2026

Starting revision: `bb60d3d3792a49fbbf382f81c0564032b7a4aab9`. Evidence:
`docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-safety/`. This register entry is
not an acceptance verdict.

- **Secure budget activation.** `TestingSpend::active()` now depends only on the
  trusted deployment tier (`GREPLIO_DEPLOYMENT_TIER`) and the existing
  `GREPLIO_SHARED_TEST_BUDGET` kill switch; it never reads HTTP Host or
  forwarded headers. Negative tests prove a production-tier deployment stays
  inactive even with `Host: dev.greplio.com` plus `X-Forwarded-Host`, and the
  queue/CLI path uses the same tier without any request. Production budget
  policy is unchanged.
- **Reset-command guard.** `r2:reset-simulated` and the new
  `r2:simulate-provider-change` refuse outside a development deployment and
  require the isolated `simulated-team-` QA identity before any deletion or
  snapshot write. Three guard tests cover production tier and a
  non-simulated customer record.
- **Lifecycle states.** The profile at-a-glance summary is derived from the
  authoritative action and opportunity state, so the page no longer claims a
  change was prepared while still offering "Prepare improvement".
- **Content duplicate prevention.** Topics with an existing draft render a
  "Draft saved" state and repeated generation returns the existing item without
  a second paid AI call.
- **Browser stale recovery.** A normal browser journey exercised
  prepare → provider change → stale rejection → regenerate → approve → reload,
  preserving exactly `Drain Cleaning, Emergency Plumbing, AC Repair, Water
  Heater Repair`.
- **Real DEV desktop and mobile.** Fresh 390px mobile captures show the
  sidebar initially closed and the completed `NeoQRcode` review; the served DEV
  theme asset matches the tested local build.
- **R3 provider capability matrix.** Added under
  [R3-PROVIDER-CAPABILITY-MATRIX.md](R3-PROVIDER-CAPABILITY-MATRIX.md) using
  current official documentation and the actual `BundleSocialClient`,
  `DataForSeoClient` and AI Brain adapters.

Independent R2 functional advancement, live Google OAuth, provider read-back
and an observed owner session remain the R3 gates. Do not start R3 execution
without a separate review decision.


## Independent R2 safety-gate decision

20 December 2026 — reviewed candidate `3df521f6`. Independent reviewer permits R3 implementation, not production release or unconditional R2 C3/C4 acceptance. Evidence: [pinned R2 safety archive directory](https://github.com/silviu6601/greplio/tree/3df521f6/docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-safety). Downloaded ZIP SHA-256 `9758b0540bcd042890e5de1e0e134c1c49b97db2e6d8d125d6ac51d43a25812f` matched; archive and internal checksums validated. Read all 11 HTML artifacts, inspected mobile screenshot crops, state JSON and relevant guard source. Actual logs show 8 targeted passes / 13 assertions; full suite 1027 passes, 1 known unrelated ARPU failure. Simulated stale recovery preserves Drain Cleaning, Emergency Plumbing and AC Repair while adding Water Heater Repair. Regeneration, approval and reload are evidenced; manual handoff truthfully states nothing changed on Google. Duplicate draft suppression visible. Trusted tier replaces request-host based budget activation. DEV screenshot shows connected NeoQRcode, closed mobile sidebar and completed profile review; dashboard still reports failed review (existing P2). No new live authenticated session or OAuth write/read-back independently performed; asset match is not proof of backend deployed SHA. Complete visual acceptance across all pages/widths, actual owner observation and R1/R2 formal quality gates remain open.

R3 may implement and exercise isolated simulated execution plus real authorized read-only provider measurements. Before any real external mutation, explicitly confirm exact dedicated test location, operation and payload with owner; never infer consent from existing DEV credentials. Harden simulation command target allowlisting and nonempty identity prefix; test production refusal. No production changes, live customer messages, charges or publication. Record provider entitlement/authorization limits separately from implementation and simulation. Retain the combined USD 100/day development ceiling. Do not reopen R2 for cosmetic/noncritical issues; integrate regressions and keep them visible for launch gates.

## R3 implementation · 20 December 2026

Starting revision: `dcfbf907cf32790f93b450e546f9d5573316d55b`. Tested
implementation revision:
`8eb209731868b45ddd24f33d5397ff06d63213c5`. Evidence:
`docs/ai-gbp-manager/evidence/r3/2026-12-20-8eb20973/`. This register entry is
not an acceptance verdict.

- **Authoritative execution.** `ProfileChangeExecutionService` gained an
  isolated `executeSimulated()` path that revalidates approval and opportunity
  currency, re-reads the latest simulated provider state, compares the approved
  fingerprint, runs the deterministic execution contract and marks the result
  verified only when the simulated read-back matches. Existing services are
  preserved.
- **Simulation safety.** A shared `SimulatedExecutionGuard` now gates reset,
  provider-change and simulated-execution entry points with a trusted
  development deployment, a nonempty reserved team prefix and an explicit
  `GREPLIO_QA_SIMULATED_LOCATION_IDS` allowlist. Genuine customer records and
  production deployments are refused.
- **Lifecycle and UI.** The Profile Growth Plan renders the new simulated
  execution control only for allowlisted QA profiles and labels verified
  simulated, queued, verification-pending, unknown-outcome, manual-handoff and
  cancelled states truthfully.
- **Ranking measurement.** Added `RankingComparisonService` for deterministic,
  fingerprint-compatible comparison of two bounded Maps scans. Two genuine 7x7
  DataForSEO scans of Radiant Plumbing used the same configuration and were
  compared without inferring causation.

Targeted tests: 31 passed (102 assertions). Full suite: 1034 passed, 1 known
unrelated `MetricServiceTest` ARPU baseline failure. Real DEV desktop/mobile
verification used the permanent QA account and connected NeoQRcode profile.
Service-list execution is `SIMULATED CONNECTED PROFILE`; no live Google write,
provider read-back or observed owner session was performed. Independent
acceptance remains required.


## Independent R3 review

20 December 2026 — reviewed evidence revision `ef547e7e`, tested revision `8eb20973`. [Pinned evidence](https://github.com/silviu6601/greplio/tree/ef547e7e/docs/ai-gbp-manager/evidence/r3/2026-12-20-8eb20973). Downloaded archive SHA-256 `34387cb4f3d5841473676ad6466db78ceb89a657730bae608e3ddd5255da5fa5` matched, unzip and all 42 payload checksums passed. Read all 9 application HTML artifacts, inspected relevant desktop/mobile screenshot crops, recomputed ranking statistics from both 49-point JSON scans, read ranking comparison code and test logs (31 passed/102 assertions; full 1034 passed, known ARPU failure). Simulated approval and reload retained two existing services and added Water Heater Repair. No live Google write/read-back or independent new authenticated session.

P1 entry fix R3-P1-01: `sim-verified-after-reload.html` and screenshot 15 say “A change was applied and verified on Google” alongside 0 verified on Google; detail correctly says simulation. Derive all summary/history/count labels from verification provenance; simulation must never claim real execution. Persist explicit simulation timestamps and evidence; prevent simulation from driving real verified counts or follow-up attribution. Test rendered HTML, reload, desktop/mobile.

P1 entry fix R3-P1-02: `RankingComparisonService::cellKey` compares raw coordinate strings. 21 of 49 matching grid positions differ by 0.000001 latitude due to rounding and are silently omitted; 13 changed cells reported versus 28 corresponding rank changes in ordered grids. Aggregate top-3 21→24, top-10 40→44, avg 5.73→4.82 recompute correctly. Require stable grid identity and exact persisted request coordinates, validate one-to-one pairing and configuration/timestamps, reject missing fingerprints/duplicates/mismatched scopes, handle failed cells separately. Replay retained snapshots with documented one-to-one coordinate tolerance if justified (49 pairs, 28 changed); preserve originals; never claim absent pairs as unchanged. Test customer UI and complete machine-readable comparison.

R3-01/04 partial, service execution evidenced only in simulation; R3-03 broader execution/recovery branches not independently evidenced; R3-05 aggregate data confirmed but cell comparison defective, no new ranking comparison UI/PDF parity shown. Track outstanding real-provider operation, full execution-state proof, broader field/industry proof, ranking UI/PDF and backend deployment SHA/owner session at integration before launch; no full acceptance. R4 may proceed after two focused entry fixes with evidence, without another broad R3 remediation package. External writes still require separate exact authorization. Retain prior P2 items, development $100/day shared cap and all security boundaries. R4 scope is R4-01–06 in REMAINING-DELIVERY-PLAN.md. Do not equate drafts, internal schedules or simulations with publication.


## R4 entry addendum — full ranking grid (owner decision)

Use a 10×10 grid (100 unique points per keyword) for new full rankings, with explicit extent, exact persisted coordinate plan, row/column IDs and comparison fingerprint. Keep 7×7 history and replay the P1 correction; do not compare 49 against 100 as growth. Two genuine 100-point scans with identical configuration, independent aggregate/cell recomputation, desktop/mobile heatmap, HTML/JSON evidence and honest repeatability label required at R4 entry. Preserve lightweight clearly labelled same-scope checks and budget boundaries. No new external writes authorized. Continue R4-01–06 in the same package.


## R4 implementation · 20 December 2026

Tested implementation `0df1e0da`. Entry fixes landed with the full-grid change:

- **R3-P1-01.** `ProfileOptimization::atAGlanceSummary()` now derives wording
  from authoritative `execution_status`, so a simulated result can never say
  it was verified on Google.
- **R3-P1-02.** `RankingComparisonService` pairs cells by explicit row/column
  identity when present and by a documented bounded one-to-one coordinate
  reconciliation for retained data. It reports matched, unmatched and
  duplicate cells. Replaying retained Radiant 7x7 evidence yields 49 matched
  cells and 28 changed ranking cells.
- **R4-GRID-01.** 10x10 (100 unique row/column points) is the canonical full
  grid across config, scan profile and the scan command; rectangular points
  now persist `row`/`column`.
- **R4-02/05/06.** Added review growth materials with QR/PDF and scan/reminder
  separation, Profile Guard finding resolution and a deterministic weekly
  manager cycle.

Targeted tests: 60 passed (232 assertions). Full suite: 1045 passed, 1 known
unrelated `MetricServiceTest` ARPU baseline failure (4585 assertions). Real
authenticated DEV capture covers dashboard and Profile Growth Plan on desktop
and mobile plus Review Center, Review Growth, Content Manager and Profile
Guard on desktop; Weekly Summary returns 500 on DEV until the R4
`weekly_manager_cycles` migration is deployed there. No live provider write,
review reply, post, offer, event, photo publication or customer message was
performed. Two genuine 10x10 DataForSEO scans remain external gates.


## Independent R4 increment review

20 December 2026 — reviewed `778cf91bf57da44deeab6a09ae6a346da5f97e2a`, implementation `0df1e0da`. Both ZIP downloads match reported SHA-256, archive integrity and 30 full payload checks passed. Read all eight application HTML artifacts, inspected four feature screenshot crops, source and logs (60/232 targeted; 1045 passed, known ARPU failure). The four dashboard/profile screenshots have exactly the same SHA-256 as R3 evidence; their freshness/revision is unproven, not evidence of fabrication. DEV review/content pages are empty, QR destination missing; guard displays a medium phone-format finding. No new provider/AI calls. Retained comparison now 49 matched and 28 changed; R3-P1-01 source wording corrected, simulated browser proof absent.

R4-P1-01: RankingComparisonService still accepts two absent fingerprints, only tests timestamp nonblank, allows duplicate/unmatched cells with movement and truncates cell_changes at 25 despite changed_cells=28 in delivered JSON. Require valid complete coordinate plan/fingerprint, valid chronological timestamps, reject ambiguous/duplicate/mismatched cell identity, distinguish failed observations and not-found, complete machine-readable pairs. Complete 10x10 real baseline/repeat and UI/PDF parity; no paid calls made and no budget-denial evidence supplied. Existing $100/day shared DEV ceiling is already authorized; reserve and run controlled scans if configured available, otherwise give precise denial evidence.

R4-P1-02: WeeklyManagerService only summarizes existing state (provider_calls=0) and counts applied_verified_simulated and submitted_awaiting_google_review as completed_actions; no weekly time filter. quiet checks only action/high guard attention, not unanswered/sensitive review or medium unresolved actionable findings; missing/failing data cannot imply all clear. Implement actual scoped weekly orchestration, real vs simulated vs pending provenance and period-bound counts, durable per-step state, concurrent idempotency, due/retry/failure/quiet behavior and digest. DEV Weekly Summary 500 blocks owner journey; apply authorized DEV migrations safely and verify served backend revision, HTTP 200 and actual run/reload; no production changes.

R4-P1-03: ReviewGrowthService sets png_path to qr_path and uses same A4 portrait template for all types. Actual designed print PDF/PNG for all four formats and QR-only asset are required, plus verified location destination, functional mobile scan, dedupe, scoped reminders, privacy-conscious minimal scan retention and tenant/location negative tests. Current zero-destination empty page is honest but not completed workflow proof.

R4-P1-04: Secure scoped photo upload/expiry/consent/asset preview not implemented. Finish R4-04; prove upload/approval/attach/reload and negative access. R4-01/03 require actual input and fresh AI output through UI; R4-05 verify resolution/snooze/dismiss, no false change on read failure and quiet case through real application. Do not equate fixture tests with UI verification. Real provider read only where entitled, all external mutation/publication gates remain closed. Retain all other R4 requirements, no R5 until independent functional decision. One bounded completion package, not rearchitecture or cosmetic polishing. Preserve $100/day development cap and all earlier gates.


## R4.1 completion pass · 20 December 2026

Implemented in one bounded package without rearchitecting R4:

- **R4.1-02** `RankingComparisonService` now requires nonblank equal
  fingerprints, valid chronological timestamps, exact one-to-one cell
  identity sets, rejects duplicate/missing/mismatched cells, distinguishes
  failed/not-found observations and returns complete `cell_changes` (no
  25-row truncation). Retained Radiant 7x7 replay: 49 matched, 28 changed,
  all 28 returned.
- **R4.1-03/04** Two genuine separate DataForSEO 10x10 Maps scans for
  Radiant Plumbing (`hvac contractor near me`, 5000 m, depth 20): baseline
  `17:01:54Z`, follow-up `17:04:53Z`, 100/100 observed each, $0.20 each.
  Complete 100-cell comparison (20 changed, 9 improved, 11 declined) and
  application-rendered HTML/PDF from the same authoritative data.
- **R4.1-07** `ReviewGrowthService` now produces distinct print geometry and
  layouts for business card, table tent, poster and receipt insert, with a
  separate QR-only PNG and a designed PNG per format.
- **R4.1-09** Secure scoped, expiring, single-use photo upload implemented
  with consent, private storage, owner approval and authorized preview.
- **R4.1-10** Profile Guard phone checks now normalize with country context.
- **R4.1-11** `WeeklyManagerService` now uses a `period_key`, period-bound
  provenance counts (real verified vs simulated vs submitted-pending), guard
  and review attention, incomplete-data states and durable concurrent
  idempotency via a unique index and lock.

Targeted regression: 52 passed (208 assertions). Full suite: 1061 passed,
1 known unrelated `MetricServiceTest` ARPU order-dependent failure (4636
assertions). Genuine DeepSeek Flash AI generation recorded for two content
items and three review reply drafts. No live Google write, review reply, post,
offer, event or photo publication was performed.

Remaining external gates: shared DEV deployment/migrations (`dev.greplio.com`
origin is not reachable from this environment — Cloudflare-only DNS and no
SSH origin provisioned), NeoQRcode review destination (no retained verified
place id), and independent visual/ChatGPT acceptance. R4 is not self-accepted;
R5 remains closed until independent functional clearance.


## Independent R4.1 review

20 December 2026 — reviewed `0a008dcbe6d08dbcb8d4b46c3f54701451cda9b3`, tested implementation `6bd0e2c9`. Both ZIP downloads match reported SHA-256, unzip integrity and 27 internal payload checksums verified. Read HTML/PDF, visually inspected PDF ranking page 9 and poster PDF plus four material PNGs, read AI artifacts and relevant source. Actual logs 52/208 targeted and 1061 passes/one known ARPU failure. Recomputed both retained new 100-point scan data: exact coordinate pairing, 52→51 top-3, 90→94 top-10, 4.76→4.67 average, 9 improved/11 declined/80 unchanged, $0.40 recorded. Provider-authenticity is supported by delivered observations, not independently re-fetched; no per-point provider task references in the scan JSON. These are repeatability snapshots three minutes apart, not growth. Comparator truncation addressed. Real AI outputs present, review inputs synthetic; no independent browser workflow or shared DEV deployment demonstrated in this delivery.

R5 integration entry: (1) report integrity P1: Radiant HTML/PDF pools 3 historical 49-point scans and two new 100-point repeat scans (153/347 top-three), while AI narrative says 145/147 found and 34% top-three, action plan says baseline not measured. Keep historical and current scope distinct; one authoritative dated measurement per keyword/configuration, separate comparison and independent repeat; regenerate/invalidate stale derived conclusions, verify HTML/PDF and monthly summary against JSON including the 100-cell comparison, no double weighting. (2) Weekly manager still only summarizes retained state, provider_calls=0; finish actual eligible operations, orchestration, dispatch, retry, digest and scope-specific timestamps as part of R5-02/03/05. Prevent false all-clear and distinguish verified, submitted, simulated, manual. (3) print PNGs have clipped/truncated business title/low pixel sizes; wrap/fit content, print-resolution export and actual QR decode/destination, PDF/PNG parity. (4) photo upload service check/store/save not atomic under simultaneous token use; enforce atomic single-use, private authorized preapproval preview without approval bypass, bind/revalidate attachment scope and invalidate content approval on media changes. Test browser journey in authorized local isolated QA if shared DEV blocked. (5) preserve open review/content edit/approval/reload, contrasting case, guard/QR journeys and complete local integration evidence; not merely service tests. No need to rerun already proven 100-point scans just for review.

Decision: R4 conditional sequencing advancement, not full acceptance; R5 may proceed in one substantial package including these fixes under R5-05. R5-01–06 mandatory; DEV deployment/500 and missing origin credentials are separate external launch gates, verify if access restored, do not bypass; external Google writes/real publication/replies, observed owner and 90/100 quality gates remain open. No R6/customer charges until independent integration and authorization gates, retain $100/day shared testing ceiling and actual narrower budget if configured, investigate rather than bypass. Use Stripe test mode only. No production changes.

## R5 implementation · 20 December 2026

This register entry is an implementation record, not an acceptance verdict.
Starting revision `9270f6e72631b18f950e0167ad7fcd1638152e6a`. Tested
implementation revision `53108a2ba834f19c843236b945eee7d4fbc780d0`; evidence under
`docs/ai-gbp-manager/evidence/r5/2026-12-20-r5/`.

- R5 entry report consistency: `LocalVisibilityService` now selects one
  authoritative dated measurement per keyword and grid configuration, keeps
  earlier 7×7 scans and the 10×10 baseline as separate history, and computes
  the headline only over the canonical 10×10 follow-up (51/100 top three,
  94/100 top ten, average 4.67). Stored adaptive AI interpretation is
  invalidated when its measurement fingerprint no longer matches.
- Ranking comparator: the `unchanged_cells` movement count is no longer
  overwritten by the unchanged-cell id list (now `unchanged_cell_ids`), so the
  UI and JSON agree.
- Print materials: 300-dpi-class designed PNG export with name wrapping and a
  separate QR-only PNG.
- Photo upload: atomic pending→uploading single-use claim with storage-failure
  rollback and private owner preview for uploaded/approved states.
- Weekly manager: due provider operations now carry stable identity,
  eligibility, timestamps, result/failure and retry eligibility and run
  outside the cycle transaction; scheduled dispatch is entitled-gated.
- R5-01/03 scaffolding: `MonthlyGrowthFocusService` and
  `MonthlyPerformanceReportService` with deterministic focus selection and a
  period-bound report contract.

Targeted regression: 50 passed (267 assertions). Full suite: 1068 passed,
1 known unrelated ARPU order-dependent failure (4653 assertions). No live
Google write, review reply, post, offer, event, photo publication or customer
charge was performed. Shared DEV deployment, Stripe test lifecycle and
independent visual acceptance remain open.


## Independent R5 increment review

20 December 2026 — reviewed evidence commit `2a7311b1452292deba55d506fd6750a1dcfc18bc` and source at `53108a2b`. Both archives independently downloaded; full SHA-256 `1937158d02461a10e70a91ee6a3c9650d8b339e877eda5c8473df320cc2adba0`, quick SHA-256 `04bbf29b6dbac458ca9bb26644cd86cefec063ec473c34d0f9e84cbc6f364142`. Payload checksum checks passed. Inspected delivered HTML text, extracted PDF text, measurement JSON, four print PNGs and targeted test summary (50 tests/267 assertions). Full archive contains empty screenshots directory and no full-suite log; the reported 1068/1 result is not independently substantiated by that archive. No running-app reproduction, independent live provider request, Stripe test checkout or observed owner session in this review.

Confirmed progress: current ranking headline 51/100 top three, 94/100 top ten and 4.67 average; separate 10x10 comparison of 9 improved, 11 declined, 80 unchanged. Prior stale headline narrative absent in inspected text. Retained provider observations, not fresh measurements. Photo atomicity fix reported and targeted tests delivered; browser proof remains outstanding.

Specific open defects:
- Ranking scope still inconsistent within HTML/PDF: “Who appears most in these Maps searches” lists Radiant 153/347 top three and 298/347 top ten; competitor narrative uses 347 observations across five scans, while current same-category comparison shows Radiant 80 top-three / 168 top-ten counts with no denominator in that table. Explicitly label/remove pooled historical comparisons from current conclusions; compare competitors on the same dated keyword/configuration/cells only and reconcile across all presentations.
- Poster/table-tent designed PNGs still visibly clip the business name despite increased pixel dimensions. Fit using actual rendered bounds, retain QR quiet zone and verify each export/QR destination independently.
- MonthlyPerformanceReportService selects actions if any of authorization/execution/verification falls in period, then counts present execution status. This can assign later verification to an earlier month, omit prepared-only work and report latest ranking outside requested period. Count immutable events by actual event timestamp, use as-of-period observations or clearly labelled current context, and reconcile executive totals with detailed rows. Add cross-month and no-data tests.
- MonthlyGrowthFocusService selects retained scored opportunities; no evidence of new monthly discovery and complete eligibility lifecycle enforcement. Reuse shared eligibility rules, refresh evidence and prove a complete trace or honest no-action.
- Entitlement service uses active subscription maximum quantity, ordered connected IDs and a minimum one fallback; prove actual SaaSykit product/price, quantity, cancellation/grace/expiry and location assignment, including zero and unrelated subscriptions. Current scheduled command invokes weekly service but due provider refresh disabled; recording deferral is not completed work.

Decision: **R5.1 bounded core completion** of R5-01–06. Implement actual daily/weekly/monthly/quarterly due orchestration, secure digest and owner-facing monthly report, Stripe test-mode subscription lifecycle and worker-time entitlements, operational safeguards and integrated real browser evidence; reuse existing services and evidence. Resolve specific defects above in the same delivery; no new broad redesign or repeat paid scans solely for cosmetic review. Keep full scans 10x10 and clearly distinguish lightweight weekly samples. Use authorized genuine reads/AI and test mode only; local browser evidence is mandatory when shared DEV unavailable, external gates stay open. Shared development ceiling $100/day, narrower configured guardrails retained unless owner explicitly changes them. No production changes, live Google writes, customer messages or real charges. No R6 until independent R5 acceptance; pilot only after all applicable deployment, external and owner gates.


## R5.1 core completion — implementation record

20 December 2026 — implementation record, not an acceptance verdict. Starting
revision `321ae10532e7860ded2f2a647e1785ad26cdeb97`; tested implementation
`a706e8eed84fd520de036c2497b917d97877d251`; evidence under
`docs/ai-gbp-manager/evidence/r5/2026-12-20-r5.1/`.

- Report scope (R5.1-01): area leaders, area target, same-category comparison
  and competitor scope now use only the canonical 10x10 current scan with
  explicit denominators; the stored competitor narrative and measurement basis
  are regenerated from the current scope. Re-rendered Radiant HTML/PDF show
  51/100 top three and 94/100 top ten consistently; stale 153/347, 298/347 and
  five-scan wording are absent.
- Monthly attribution (R5.1-04): lifecycle events are counted by their own
  timestamps with a separate current-outstanding block; ranking is as-of the
  period end. Cross-month regression added.
- Monthly focus (R5.1-02): declined, deferred, superseded and
  insufficient-evidence rows are excluded; owner decisions and prepared actions
  are traced; pending/deferred context is returned.
- Entitlement (R5.1-05): product-scoped, zero-quantity safe and revalidated at
  worker execution time through `RunWeeklyManagerCycle`.
- Print materials (R5.1-06): measured pixel-width wrapping and shrink-to-fit
  for long business names.
- ARPU baseline: `MetricServiceTest` fixture isolated without changing billing
  calculations. Full suite `1074 passed` / `4670 assertions`.

Open gates unchanged: shared DEV deployment, Stripe test checkout and webhook
lifecycle, live provider refetch for fresh recurring evidence, the complete R4
browser journeys, Mailpit digests and vision-capable visual acceptance. No
live Google write, review reply, post, offer, event, photo publication,
customer message, Stripe charge or production change was performed. No R6
until independent R5 acceptance.


## Independent R5.1 review

20 December 2026 — reviewed evidence `22b777724f8423bd20ec721b5f76a09f613ccfea`, implementation `a706e8eed84fd520de036c2497b917d97877d251`. Both archives downloaded and verified: full c0f694ae1840d5ba266f24e27172fbb1bb05c64567b25f6548990e66ec110d8e, quick bd4f0b6fecc9cf1463fd0ad31723f7d0d2fe89760dcf6b682f90b2e8d86fb6bf; full payload checks passed. Inspected both HTMLs, PDF text and measurement JSON. Radiant headline, area comparison and same-category subject row now agree on 51/100 top three and 94/100 top ten; 4.67 average; same-day repeat comparison 9 improved, 11 declined, 80 unchanged. Prior 347 pooled denominator not present in inspected output. Other keyword rows retain separate 49-point scope. Accept this artifact-level correction; do not rerun paid scans solely for cosmetic review. No fresh provider read or browser reproduction. Print exports absent, so visually unverified. Only a transcribed test summary (1074/0, 4670 assertions), not raw full-suite log; ARPU isolation reported, full suite not independently rerun.

Source findings: monthly ranking filters only current scans against the period end then falls back to unfiltered headlineScans when none qualify; potential future-observation leak for a report updated after period end, and historical eligible scans can be lost. Filter all existing observations by actual observation timestamp first, then select authoritative scans; no future or unknown fallback. Content counts still use current status on records created in period; failure/verification classification derives from mutable present state rather than a durable transition history. Monthly focus excludes several bad states but does not exclude detected (pending confirmation) from selected executable candidates; use shared authoritative eligibility, test detected/confirmed and already-completed cases. Product/zero-quantity worker guard improved, but entitlement still selects first N connected IDs, not explicit purchased location assignments; e.g., disconnecting an earlier ID silently grants another location. Require explicit allocation, expiry/grace and lifecycle tests. Weekly queued job added, no demonstrated recurring provider operation; no daily/monthly/quarterly implementation or owner-facing monthly report/digest in this commit.

Decision: partial R5.1, **not accepted**. Do not start R6. Finish locally implementable deliverables in one integrated R5 completion pass: monthly authenticated page/PDF/digest (Mailpit); recurring due schedule plus real worker execution with deterministic fixture and authorized genuine provider reads where possible; actual monthly refresh/focus trace; explicit entitlement assignment, checkout/webhook/reconciliation implementation with signed test fixture even if Stripe account credentials unavailable; integrated local browser journeys with screenshots, print assets, raw logs and operational runbook. Vision absence does not prevent capturing screenshots for independent review. Missing DEV origin and Stripe test credentials are external validation blockers, not excuses for missing local implementation/evidence. If provider credentials are absent, log exact preflight failure and retain external gate, do not claim live execution. Preserve existing controls and scope; no further broad ranking rewrite. R6 remains closed pending independent acceptance and applicable external/owner gates. $100/day shared testing ceiling and narrower configured guardrails remain; no live writes, real customer messages/charges or production changes.


## Owner-directed scope adjustment

The owner instructs us to leave existing SaaSykit billing alone and prioritize practical product functionality and usability. Do not spend the next package implementing/reworking checkout, subscriptions, entitlement allocation or Stripe tests. Preserve current security and entitlement controls; any unresolved billing acceptance evidence remains deferred, not independently accepted. Use only isolated development fixtures through supported test setup to establish managed locations/entitlements; never bypass authorization in production.

Use a diverse set of actual public businesses, with real Google listing identity, provider observations and fresh keyword/competitor/review data where permitted. If Google OAuth is unavailable, seed exact genuine business identities and sanitized snapshots into isolated QA workspaces with explicit PUBLIC DATA / SIMULATED CONNECTION provenance. Never hardcode business-specific outcomes, pretend to have permission to manage those businesses, or perform external writes. Exercise the same customer-facing engines, scheduler, action approvals, review/content/photo/guard workflows and reports using that data. Use genuine AI outputs through AI Brain. Include fresh unseen businesses and a healthy or insufficient-data case. Demonstrate value through measured keyword demand, ranking gaps, commercially meaningful service suggestions, actionable work and clear next steps. No invented outcomes, revenue, reviews, provider actions or customer testimony.

Remaining in scope: recurring manager orchestration, real monthly discovery and focus, owner-facing weekly/monthly summaries and Mailpit digests, period-correct reporting, complete R4 browser journeys, honest provenance, actionable simple customer UI, verified visual artifacts and cost evidence. Prior ranking report correction preserved; fix critical functional defects only, not broad polishing. Capture screenshots even without vision, and publish application-generated HTML/PDF, actual logs and complete checksummed evidence archives. Measure usefulness and clarity independently; no self-acceptance. $100/day shared testing ceiling and narrower configured guardrails remain. No production changes, live Google writes, publication, customer communications or charges. External OAuth/DEV and owner/pilot gates remain explicit.

## Feature inventory and delivery gate — implementation record

20 December 2026 — implementation record, not an acceptance verdict. Owner
paused customer-feature construction and required a deterministic inventory
and delivery gate before the next batch.

- Frozen machine-readable registry of 41 mandatory features under
  `docs/ai-gbp-manager/feature-inventory/feature-registry.json`, with separate
  implementation, browser, real-data and independent-acceptance axes.
- Generated coverage matrix, evidence index and control-level matrix under the
  same directory. Shared DEV (`dev.greplio.com`) is reachable from this
  environment now; the QA account authenticated and every customer section was
  navigated through the normal menus.
- Executable gate `npm run qa:feature-gate` takes a frozen batch contract,
  tested SHA and evidence folder. Known-bad fixtures plus a healthy control
  pass `npm run qa:feature-gate:test`; actual passing and failing gate logs are
  committed under the evidence folder.
- Offline CI workflow added at `.github/workflows/feature-gate.yml`.
- New `greplio-feature-contract` skill and `greplio-product` extensions for the
  real-business lab and product-value evaluation.
- Targeted UI fix: the dashboard now shows a completed profile review instead
  of "I couldn't finish my review yet" when a completed ProfileAudit exists
  alongside a failed BusinessAssessment (tested revision
  `2f36495270858dc5f539928f5e42b19b4eee950b`).

No live Google write, publication, customer message or charge was performed.
Independent acceptance remains pending; no batch is started.

## J1 public homepage and audit journey UX reset — delivery record

21 December 2026 — implementation record, not an acceptance verdict. Tested
application revision `87cc9b07345501e7ac785460c9e1376c2db94985`; evidence
`docs/ai-gbp-manager/evidence/j1/2026-12-21-87cc9b07/`.

- Replaced the generic SaaSykit homepage with Greplio-specific positioning and
  two acquisition actions; added a direct Google-connection entry page.
- Reworked the public audit into four clear steps with a single primary step
  and one primary action per screen, including compact business identity,
  change-business, back/refresh persistence and no duplicated confirmation.
- Added `ProspectAuditDraft` and `DiscoverSearchFocusJob` so step 2 discovers
  real DataForSEO demand and AI-classified commercial searches asynchronously;
  owners can accept, remove, add and adjust keywords and the search area.
- The full report build reuses the preliminary keyword/demand portfolio instead
  of paying twice, and now persists honest stage-based progress (no timers).
- Added report copy-link alongside the existing PDF download.
- Automated browser evidence: genuine retained Radiant identity through the
  full journey at 1440/390/320/768, zero console errors, application-generated
  HTML/PDF/JSON, and checksummed full + quick-review ZIPs verified on the remote
  branch. Provider cost for the verified run USD 0.6648 plus settled AI.
- Tests: `ProspectAuditJourneyTest` 4 passed; `ProspectIntelligenceTest` 26
  passed (165 assertions).

Remaining gates: independent visual and functional review (no self-acceptance),
DEV deployment/signed HTTPS delivery, live Google OAuth connected flow, and a
fresh previously-unseen business run.

## Design V2.4 additional commercial validation — implementation record

22 December 2026 — implementation record, not an acceptance verdict. Tested
revision `a43e660060218d2af16da7e33cadd900e1469525`; evidence index
`docs/ai-gbp-manager/evidence/v2-4/2026-12-22-additional-commercial-validation/`.

- Added ten independent real-business V2.4 review reports across plumbing,
  veterinary care, restaurant dining, music retail, utilities contracting,
  cafeteria/deli, hotel, salon, auto repair and souvenir retail. The five
  existing report versions remain preserved.
- Extended `AUDIT-UX-RESET.md` with intelligent headline validation,
  business-specific keyword selection, the 10×10 standard, the exact
  100-point commercial rubric, noindex requirements, single-column storytelling
  and the independent review gate.
- Retained actual-pipeline snapshots were replayed with explicit 7×7 or 3×3
  denominators. **0 of 10 new reports meet the genuine 10×10 gate.** A live
  pipeline attempt failed at MySQL before any provider or AI call; no data was
  fabricated, interpolated or extrapolated.
- Browser QA: 152 checks, 90 questionnaire assertions, 110 calculator cases
  and 29 count-matrix cases passed across 1440/768/390/320 px, with zero
  browser errors, horizontal overflow, clipped controls or unnamed controls.
- Evidence verification: zero failures across eleven directories; one expected
  warning per directory because no PHPUnit log applies to this static design
  task. Archive integrity and SHA-256 passed; new V2.4 spend USD 0.00.

Decision: complete as a retained-evidence design-validation deliverable;
**independent ChatGPT visual/commercial review and owner approval pending.**
The 10×10 measurement gate is open and is not claimed as passed. No production
implementation, publishing, billing, customer data or external writes.

## Design V2.5 opening recovery — implementation record

23 December 2026 — implementation record, not an acceptance verdict. Tested
revision `a43e660060218d2af16da7e33cadd900e1469525`; evidence index
`docs/ai-gbp-manager/evidence/v2-5/2026-12-23-opening-recovery/`.

- Independent review rejected V2.4 as the customer-facing design direction.
  V2.5 scopes only the opening section and uses V2.2 as the baseline.
- Added standalone opening prototypes for Vlad Can Fix Anything NYC and
  Roto-Rooter Chicago. Previous versions and all later report sections remain
  unchanged.
- Each opening contains visible identity, a short commercial headline, one
  supporting sentence, one clear two-search visibility visual, exact semantic
  ranking colors, a visible legend, compact measurement explanation and one
  primary CTA.
- Browser QA: 22 checks passed per prototype at 1440/768/390/320 px. CTA is
  visible in the first viewport at every width; single-column flow holds; zero
  browser errors, overflow, clipped controls, internal terminology or visible
  URLs in the opening.
- Evidence validation: zero failures in both directories; one expected warning
  per directory because no PHPUnit log applies. Archive integrity and SHA-256
  passed. New spend USD 0.00.

Decision: complete for opening-section review only. **Independent ChatGPT
visual review and explicit owner approval are pending. Do not modify another
report section.**

## Design V2.5 reverted — V2.2 restored

23 December 2026 — owner-directed rollback. The active design direction is
restored to the approved V2.2 Business Growth Report:

https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html

- V2.2 remains unchanged at its original URL and ZIP path.
- The V2.5 opening prototypes, screenshots, ZIP and checksum were moved out of
  active public paths into `public/design-archive/design-v2-5-opening/`.
- The V2.5 generator, QA and packaging scripts were moved into the V2.5
  evidence archive.
- The V2.5 specification section was removed from `AUDIT-UX-RESET.md`.
- V1.3, V2.0, V2.1, V2.3 and V2.4 remain preserved as historical versions.
- No later report section was modified during V2.5 or the rollback.
- No production implementation, publishing, billing or external writes.

No independent design acceptance was awarded to V2.5. V2.2 is the active
design baseline.

## Business Growth Report V2.2 recovery baseline — blocked measurement record

23 December 2026 — implementation record, not an acceptance verdict. Tested
revision `a43e660060218d2af16da7e33cadd900e1469525`.

- Preserved V2.2 byte-for-byte and created a separate complete recovery working
  copy preserving all seven sections, competitor table, questionnaire,
  prepared work, calculator and conversion journey.
- Applied single-column storytelling with side-by-side layouts retained only
  for direct data comparisons. The working copy visibly states that ranking
  figures are the historical V2.2 7×7 baseline and not current measurements.
- Recorded permanent customer-first and measurement requirements in
  `AUDIT-UX-RESET.md`.
- Browser QA: 21/21 checks, 10/10 questionnaire assertions, 11/11 calculator
  cases and 147/147 historical map cells passed at 1440/768/390/320 px; zero
  browser errors, overflow or clipped controls. Evidence validation 6 pass,
  0 warn, 0 fail.
- **Genuine 10×10 refresh blocked:** `CODEX_SANDBOX_NETWORK_DISABLED` is set;
  MySQL raised PDOException, Redis raised RedisException, DNS resolution for
  the provider failed, local services cannot bind writable sockets/data in
  the sandbox, and the configured server route failed with Operation not
  permitted. Provider calls 0; spend USD 0.00.

Decision: baseline recovery copy delivered for design/functionality review;
**genuine 10×10 measurement requirement is unmet and the task is blocked.**
Do not begin Section 1 improvements until the measurements are completed and
independently accepted.

## Business Growth Report V2.2.1 — genuine 10×10 delivery record

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, starting revision
`a43e660060218d2af16da7e33cadd900e1469525`. Committed revisions:
report delivery `9763e4e1cf57589fc20c78fbd69083bf7ab66c68`, canonical 10×10
application code `8f43efef4d1995fce22c23e5dcd39fe4d90919ca`.

- Environment blocker resolved: MySQL, Redis and outbound DNS/HTTPS are
  working in the current execution environment. The previous blocked
  measurement record is superseded for this package.
- Genuine 10×10 measurements were created through the real
  `GeographicRankingScanService` DataForSEO pipeline for Vlad Can Fix Anything
  NYC: handyman plumber, handyman services and handyman rates. Each scan has
  100 unique sampled locations; 300 search-location combinations total.
  Provider failures: 0. Scans spend USD 0.60; verified identity read USD
  0.0054; AI spend USD 0.00.
- Verified identity: place ID `ChIJna-z0TJZwokRbQ5OlIo_Q1w`, CID
  `6648227339355164269`, 158 W 72nd St, New York, NY 10023. Settings: center
  40.778028, -73.980971; radius 5,000 m; depth 20; desktop; English; US.
- Delivered the complete V2.2 report as V2.2.1 with single-column storytelling
  and every affected statistic recomputed from the new snapshot only. The
  historical V2.2 7×7 snapshot remains preserved and unrelabelled.
- Browser QA: 22/22 checks, 10/10 questionnaire assertions, 11/11 calculator
  cases and 300/300 pipeline map cells passed at 1440/768/390/320 px; zero
  browser errors, overflow or clipped controls.
- Affected tests re-run on the committed revision: 14 unit tests and 35
  feature tests passed (the two service files plus four test files).
- Live report and evidence are public on dev.greplio.com (see REVIEW-INDEX).
  Evidence ZIP SHA-256:
  `69c4f1bbef8a29fe43d7abcccb3d5bab9985d55d7505af858a1ac87e9a99d314`.

Decision: complete for independent baseline review. **Independent ChatGPT
visual/commercial review and explicit owner approval are required.** Do not
begin the Section 1 package until V2.2.1 is accepted.

## Business Growth Report V2.2.1.1 — baseline corrections delivery record

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, starting revision
`a43e660060218d2af16da7e33cadd900e1469525`. The V2.2.1 report delivery is
preserved unchanged at its original public URL.

- Preserved V2.2.1 and V2.2 byte-for-byte and delivered a separate complete
  V2.2.1.1 report with all seven sections and approved interactive controls.
- Distinguished the two Google listings that use the name/website
  `vladfix.nyc` at listing level. Audited 158 W 72nd St listing: 1 review and
  16 of 300 combined top-three appearances. Second 254 W 98th St listing:
  68 reviews and 81 of 100 top-three appearances for "handyman plumber".
  Common ownership is not assumed and the listings are not merged.
- Treated `services: null` from the latest business information as unknown,
  not as a confirmed empty service list.
- Computed the competitor review range dynamically from the five displayed
  competitors: 10–158.
- Fixed the report-sharing link to the V2.2.1.1 report URL.
- Explained Upper West Handyman & Repair's classification change from
  possible duplicate to separately listed comparison business; ownership is
  not confirmed either way.
- Removed the redundant technical measurement banner; measurement details
  remain in scan provenance, factual verification and measurements evidence.
- No new provider scans were required; the genuine 10×10 measurement snapshot
  is reused as-is.
- Browser QA: all checks passed, 10/10 questionnaire assertions, 11/11
  calculator cases and 300/300 pipeline map cells passed at 1440/768/390/320
  px; zero browser errors, overflow or clipped controls. Evidence validation
  6 pass, 0 warn, 0 fail.
- Live report and evidence are public on dev.greplio.com (see REVIEW-INDEX).
  Evidence ZIP SHA-256:
  `618c7176485b6ebd827f7c50e76d8cfc329d3dc5fc863d3ab9b623974df8abe6`.

Decision: complete for independent review. **Independent ChatGPT review and
explicit owner approval are required.** Do not begin Section 1 until
V2.2.1.1 is accepted.

## Business Growth Report V2.2.2 — Section 1 personalized growth summary

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, baseline revision
`2c6eefb80bdfeb06b28748a7df5d7327a8d7ac21`. Only Section 1 changed.

- Preserved V2.2.1.1 byte-for-byte and delivered a separate complete V2.2.2
  report with the exact specified opening headline, supporting statement and
  plain-language introduction.
- Replaced the Section 1 opening with compact vertical segmented visibility
  bars for "handyman plumber" (95 found of 100, 16 top three) and "handyman
  services" (12 found of 100, 0 top three), using the retained 10×10
  measurements and the standard semantic colors with one shared legend.
- Added the "Something worth checking" card for the 254 W 98th St listing
  with 68 reviews without assuming ownership.
- Replaced the three growth opportunities with the specified short copies and
  linked them to the existing move-contact, move-services and move-reviews
  actions.
- Preserved Sections 2–7, competitor table, action plan, questionnaire,
  calculator and monthly table.
- No new provider scans; retained provider cost remains USD 0.6054, AI cost
  USD 0.00.
- Browser QA passed across 1440/768/390/320 with 10/10 questionnaire
  assertions, 11/11 calculator cases and 300/300 pipeline map cells; zero
  browser errors, overflow or clipped controls. Evidence validation 6 pass,
  0 warn, 0 fail.
- Live report and evidence are public on dev.greplio.com (see REVIEW-INDEX).
  Evidence ZIP SHA-256:
  `730d550a6765f342eac866b1a07d63346313efd2d85ecea2023af7a5619c5966`.

Decision: STOP after Section 1. **Independent ChatGPT review and explicit
owner approval are required.** Do not begin Section 2 until V2.2.2 is
accepted.

## Business Growth Report V2.2.3 — Section 2 be discovered

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, baseline revision
`1004224e95bc651734ad279eb34bdfd18d5e56d4` (V2.2.2), implementation
revision `fc356305`, checkpoint-record revision `9d3517c4`. Only Section 2
changed.

- Preserved V2.2.2 byte-for-byte and delivered a separate complete V2.2.3
  report with the exact Section 2 heading "Help more customers discover the
  jobs you do."
- Kept the interactive numbered 10×10 coordinate grid, keyword selector and
  real coordinates. All 300 retained cells match the pipeline scans and
  remain specific to the audited 158 W 72nd St listing.
- Added plain-language explanations for the three measured searches and one
  shared semantic ranking legend. The section states these are sampled map
  positions, not search volume, customer traffic or lost sales, and that the
  three queries are not proof of visibility for every service.
- Used the exact service heading "We found nine possible services on your
  website." and the specified supporting line. Nine website-derived
  suggestions are shown unconfirmed with zero initially confirmed and no
  preselected checkboxes.
- The proposed-services list remains visibly populated, updates confirmed and
  unconfirmed states live, keeps the owner-provided additional service option
  and links to the existing prepared-work section.
- Shared selection state still updates the Section 5 prepared drafts. Only
  confirmed services enter the generated business description; unconfirmed
  suggestions never become established facts.
- Preserved Section 1 and Sections 3–7, the competitor table, action plan,
  questionnaire, calculator and monthly table. No billing, production, email,
  Google publishing or PDF changes.
- No new provider scans; retained provider cost remains USD 0.6054, AI cost
  USD 0.00.
- Browser QA passed across 1440/768/390/320 with 300/300 pipeline map cells,
  all service-questionnaire transitions and Section 5 synchronization, and
  the full calculator regression; zero browser errors, overflow or clipped
  controls. Evidence validation 6 pass, 0 warn, 0 fail.
- Live report and evidence are public on dev.greplio.com (see REVIEW-INDEX).
  Evidence ZIP SHA-256:
  `d5b7a9caa63aece816350545f2f97c9f7bc3599ef77c070ea293b65b92e02ace`.

Decision: STOP after Section 2. **Independent ChatGPT review and explicit
owner approval are required.** Do not begin Section 3 until V2.2.3 is
accepted.

## Business Growth Report V3.0.1 — owner-first refinement delivery record

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, baseline revision
`cc22ac4b95ff0418e8e510cb0aa67bee184be964` (V3.0), implementation revision
`2e49c3cebefbe92d2aa32f12de91ff7781c80b2c`, evidence revision
`2e49c3cebefbe92d2aa32f12de91ff7781c80b2c`.

- Preserved V3.0, V2.2.3 and all previous report versions unchanged and
  delivered a separate complete V3.0.1 report with the same nine sections and
  technical appendix.
- Restored the original mockup’s purple opening, primary CTA “Show me my 3
  growth opportunities” visible in the first mobile viewport, and removed the
  duplicated three-action summary from the opening.
- Re-explained the measurement as three searches across 100 nearby locations,
  not 300 Google Maps results.
- Fixed ranking markers so every observed position shows its number with
  sufficient contrast; removed white marker centres and duplicate legends,
  and made detailed maps expandable beneath the compact keyword comparisons.
- Preserved both customer-decision and competitor tables with concise rows,
  condensed the three four-part actions to one or two sentences per part,
  made secondary prepared-work details expandable, and showed the nine
  website-derived services as visibly unconfirmed when none are selected.
- Preserved monthly value, break-even calculator, questionnaire and shared
  selection state while removing repeated questionnaire instructions; the
  closing conversion section is visually distinct and does not claim
  unimplemented persistence or publishing.
- No new provider scans; retained provider cost remains USD 0.6054, AI cost
  USD 0.00.
- Browser QA passed across 1440/768/390/320 with 300/300 pipeline map cells,
  all service-selection transitions and Section 5 synchronization, 7/7
  calculator cases and 4/4 internal links; zero browser errors, horizontal
  overflow, clipped or unnamed controls.
- Mobile 390px page length reduced from 15,918px to 14,648px; initial visible
  words reduced from 2,503 to 2,054 with no loss of sections or evidence.
- Live report, evidence JSON, screenshots and complete evidence ZIP were
  verified on dev.greplio.com on 23 December 2026.
- Evidence ZIP SHA-256:
  `5419968286d1fad346c7bb580d44433ace5091f948aff5a9582350b6cf5d230d`.

Decision: complete for independent review. **Independent ChatGPT
visual/commercial review and explicit owner approval are required.** Do not
replace the production report until V3.0.1 is accepted.

## Business Growth Report Package 1 — production integration (2026-12-23)

23 December 2026 — implementation record, not an acceptance verdict. Branch
`refactor/ai-gbp-manager`, implementation revision
`67e09f899d51709232237e849714add34438a119`.

- Made the public report route render the owner-first V3.0.1 design from the
  existing `ProspectReportPresentation` data; the detailed technical report is
  preserved with `?detailed=1`.
- Added deterministic `customerDecisionFactors()` and `v3Headline()` methods,
  bumped `ReportSnapshot::PRESENTATION_VERSION` to 16, and added focused
  feature tests.
- Genuine 10×10 application-generated evidence was completed for Vlad:
  provider cost USD 0.419400, deterministic fallback, browser QA pass at
  1440/768/390/320 with 10 sections and 100 map cells.
- Mandatory gap: the independent plumber, dental, restaurant and
  performing-well controls were not completed in this pass. The benchmark
  pipeline completed Vlad and was still processing the second business when
  stopped.

Decision: implementation incomplete for full delivery. **Independent review
and explicit owner approval remain required.** Do not deploy to production.

## Business Growth Report — application implementation (2026-12-25)

- Status: implemented and deployed on DEV; **not complete**. Not accepted. No production deployment.
- Blocked: the data provider account balance is empty, so the tenth report and new measurements cannot run.
- Awaiting owner: AI Brain prompt approval; revocation of report links exposed in repository history.
- Checklist: `evidence/final-business-growth-report/README.md`
- Completion pass (commit 691d3f61): 1,261 tests and 2,724 browser checks passed; three agent reviews clear of blockers (not independent acceptance); traceability in `evidence/final-business-growth-report/TRACEABILITY.md`.
- Closure pass (27 December): 1,267 tests and 2,724 browser checks passed; reviews clear; measurements, prompt activation and link revocation still open.
- Activation and commercial pass (27 December, commit ffcf7f2c; replaces the open items above on approvals): 105 exposed DEV report links revoked and verified; reviewed report prompts activated on DEV only; map radius by business type and the growth opening added. 1,272 tests and 2,752 browser checks passed. Agent reviews found blockers, since fixed; the last two wording and radius edits are covered by tests only. Not accepted.
- Still open: data provider balance (veterinary report, 33 searches, hotel points, new and wider areas); owner decision on the 90-day retention proposal; product data missing; five-owner interviews not run.

## DataForSEO cost investigation (2026-12-27)

- DEV chargeable requests paused. Forensic report and duplicate-purchase protection committed; 1,288 tests passed. No paid request made.
- Awaiting owner: DEV migration, a $0.052 Live/Standard comparison, then the closure run (at most $20.08 Live, $6.66 Standard). Not independently reviewed. No production deployment.

## DataForSEO cost control and adaptive measurement (2026-12-27)

- DEV only. Ledger migration applied after a backup (other table counts unchanged). Adaptive grids, queued mode, two-worker safety. Paid validation $0.0650. 1,302 tests passed; agent review found blockers, which were fixed.
- Spending remains paused. Closure estimate (about $1.65 or less) awaits owner approval. Not accepted: independent owner/ChatGPT review outstanding. No production deployment.

## Business Growth Report execution (2026-12-27)

- DEV only. Owner-approved run: ten reports, $1.7977 of a $2.00 ceiling, estimate $1.65. Ledger, provider history and balance agree. Spending paused.
- Agent review found seven blockers in the generated reports; corrected from held evidence with no further purchases.
- Verdict: **Awaiting evidence** until the owner's final acceptance. No production deployment.

## Business Growth Report permanent closure (2026-12-27)

- Factual and commercial corrections applied from held evidence; no provider search data bought. DEV only.
- Development phase closed by owner direction (`BUSINESS-GROWTH-REPORT-SPECIFICATION.md`). Final owner acceptance of this delivery is **pending**; no independent review was run on this revision.
- Connected-profile verification stays open as an operational test.

## Package 08 Continuous Growth Intelligence (28 December 2026)

- Implemented on DEV; agent review blockers corrected. Verdict: **Awaiting owner review**. No production deployment.

## BUSINESS-TWIN-03.3 reliability closure (30 December 2026)

Evidence: `evidence/business-twin-03-3/README.md`. Code `9658961f`. **Not accepted.** Open: unattended daily run
(due 31 December 05:22 Bucharest), live reviews, administrator screen check, OC-06, retention and AI processor
decisions, independent acceptance. GROWTH-04 not started.

## AI-ROUTING-01 provider policy (30 December 2026)

Evidence: `evidence/ai-routing-01/README.md`. DEV only. Verdict: **Awaiting owner review**. Private-data AI
operations were blocked at delivery; the owner then decided to run them on DeepSeek (follow-up in the evidence
README). GROWTH-04 not started.

## Development agent independence (30 December 2026)

Established Claude Code / Codex interchangeability. `AGENTS.md` is now agent-neutral with a new
"Development agent independence" section; `CLAUDE.md` and `CLAUDE.MD` remain Git-tracked symlinks to it.
`.claude/skills/` now symlinks to the canonical `.agents/skills/` source, so Claude Code sees every
`greplio-*`, `playwright-cli` and Laravel-family skill. Decision recorded in `AGENT-INDEPENDENCE.md` and
`DECISIONS.md`. Verified file-level handoff: `CLAUDE.md` resolves to `AGENTS.md` and every `.claude/skills/`
entry resolves to the matching `.agents/skills/` entry. No runtime AI routing changed.

Next step: close the remaining BUSINESS-TWIN-03.3 items that are not owner/future-blocked, then GROWTH-04
after independent acceptance of BUSINESS-TWIN-03.3.

## BUSINESS-TWIN-03.3 / AI-ROUTING reconciliation (30 December 2026)

The owner's "run all on deepseek" decision (30 December) supersedes the pre-routing records inside the
BUSINESS-TWIN-03.3 closure evidence: private-data AI now runs on DeepSeek, not OpenAI, and the OC-06 weekly-advice
evaluation arms (`gpt-6-luna`, `gpt-6.1-terra`) are historical OpenAI runs from before the routing change. A
`deepseek-flash` re-evaluation of the OC-06 arms remains open, as do the missing AI-history row for successful
post/article drafts, the 31 December 05:22 Bucharest unattended daily run, live reviews, the retention/processor
owner decisions and independent acceptance. GROWTH-04 remains gated on independent acceptance of BUSINESS-TWIN-03.3.

## AI-BRAIN-CLOSURE-02.1 independent work (30 December 2026)

Implemented and tested on DEV (not independently accepted). Corrected AI cost accounting so the USD 64.91 of
worst-case failed-request reservations no longer counts as spend; total recorded spend fell USD 120.98 to 56.07
and `business_manager`/`scoring_intelligence` became eligible again. Fixed the execution-history root cause so
unrecorded successful drafts now appear in AI History. Prepared (not activated) `research` prompt drafts for
`local_ranking` and `competitor_intelligence`. Re-ran OC-06 on DeepSeek Flash: advice A 23/26, B 23/26, C 24/26;
replies 8/12 with a language-handling finding. Verified the hourly scheduler skips modules independently.
Full report: `evidence/business-twin-03-3/closure/AI-BRAIN-CLOSURE-02.1.md`. Open: owner decisions on
`policy_guard`/`ui_ux_accessibility` limits, prompt-draft approval, proposal activation, processor/retention
terms, and GROWTH-04 gate revision. Unattended Twin run not yet due (31 Dec 05:22 Bucharest).

## GROWTH-04.1 Automatic Keyword Research (30 December 2026)

Implemented and tested on DEV (not independently accepted). Tested revision `cadf2125` on
`feature/customer-dashboard`. A connected business now starts its first analysis without a click; search
discovery reads the shared Business Twin (offered/declined services, goals, constraints and Google search terms);
discovery stores a context fingerprint so an unchanged business does not pay for a second AI discovery run; the
advice validator accepts correct approval wording for approval steps; review language detection now distinguishes
Romanian, Spanish and English. Full suite: 1521 tests, 8994 assertions, 0 failures; Pint passed. Signed-in DEV
browser verified the automatic start on connected location 106 (no "Start research" control) and the complete
keyword/opportunity/Home journey on retained-data US QA location 80 (31 searches, 22 opportunities, 0 errors at
1440 and 390 px). Evidence: `evidence/growth-04-1/`. Open: a US connected business for the connected end-to-end
G4-00 check, owner approval of the `local_ranking`/`competitor_intelligence` research prompt drafts, and
independent acceptance.

## GROWTH-04.1.1 International API-First Keyword Intelligence (30 December 2026)

Implemented and tested on DEV (not independently accepted). Corrected the connected-business research
pipeline so country, language and geography come from business evidence, not a US-only assumption: the report
collector now reads international addresses (e.g. `Strada Neculau 2, 700522 Iași`), requests DataForSEO in
Romanian (`ro`) for Romania, and records map coverage as unavailable when a listing has no coordinates.
The first connected Romanian clinic now completes end-to-end: 17 demand rows and 8 measured map searches,
with Keyword Research, Growth Opportunities and Home rendered at 1440 and 390 px without errors. The
structured Google search-term path now reads bundle.social records instead of casting arrays to strings.
The `local_ranking` and `competitor_intelligence` `research` prompt drafts were corrected to match the
source-fetching workflow (no live web search; cite only supplied SOURCES) and remain inactive for owner
approval. Full suite: 1524 tests, 9002 assertions, 0 failures; Pint passed. Evidence: `evidence/growth-04-1/`.
Open: owner approval of the two research prompt drafts, processor/retention decisions, and independent acceptance.

## GROWTH-04.1.1 follow-up — deterministic i18n and API-first keyword endpoints (30 December 2026)

Tested revision `d463cf26` on `feature/customer-dashboard` (not independently accepted). This pass closes the
English-only keyword-normalization defect and adds the primary DataForSEO keyword endpoints without disturbing
the already-working connected pipeline:

- `KeywordNormalizer` (new): NFC normalization, diacritic folding that treats `ș`/`ț`/`ă`/`â`/`î` variants as
  one search, per-language stopwords (en/ro/es/de/fr/it/pt/nl/pl) and conservative plural handling.
  `SearchDiscovery::merge` and `SearchQuality::stems` now use it instead of English-only `rtrim('s')` and a
  hardcoded English stopword list; `ObservationBuilder` exposes the resolved `language` and `country`.
- `KeywordSeedDiscovery` (new): deterministic seeds from categories, configured services, owner-confirmed
  services, website services, structured Google search terms and previously collected keywords, each tagged with
  source and confirmation state. Confirmed services now join discovery without AI.
- `DataForSeoClient`: added `keywordsForKeywordsLive`, `keywordsForSiteLive` and `autocompleteLive` with
  per-family location resolution (`resolveAdsCountryLocationCode`, `resolveAutocompleteLocationCode`). These are
  added and covered by fixtures but not yet wired into the connected pipeline. Capability inventory:
  `docs/ai-gbp-manager/DATAFORSEO-KEYWORD-API-CAPABILITY.md`; acceptance matrix:
  `docs/ai-gbp-manager/GROWTH-04.1.1-ACCEPTANCE-MATRIX.md`.
- Full suite: 1534 tests, 9036 assertions, 0 failures; Pint passed.

Open: wiring the new keyword endpoints and competitor-derived terms into the connected pipeline (acceptance #6,
#7, #12), the admin-visible task/history rows for keyword API calls (#17), 320/768 re-checks in this pass (#18),
owner approval of the `local_ranking`/`competitor_intelligence` research prompt drafts, a fresh owner-authorized
Romanian live run, and independent acceptance.

## GROWTH-04.1.1 — API-first connected pipeline wired and live-verified (31 December 2026)

Tested revisions `48adbfa8` and `f148d15e` on `feature/customer-dashboard` (not independently accepted).
The authorized DataForSEO keyword and competitor endpoints are now wired into the automatic connected-business
research pipeline and were exercised end to end on connected location 106 (Dental Clinic Demo Postify), report
676:

- `GrowthReportCollector::apiKeywordDiscovery` runs `keywords_for_keywords`, `autocomplete` and
  `keywords_for_site` (the last behind a relevance gate), and `competitorEvidence` discovers competitors through
  Google Maps and reads their categories/services back.
- Live result: market resolved to Romania/`ro`/Iași (`location_code=1011828`); 1618 `keywords_for_keywords` +
  10 autocomplete suggestions discovered; 19 Maps competitors with 5 competitor categories fed back into
  discovery; 20 demand rows measured; 8 map scans. Deterministic API/competitor rows were 1633 of 1641 (99.5%);
  8 rows came from the existing AI fallback.
- Provider operations: 102 requests, all completed, USD 0.2558, each with endpoint, business, country, language,
  task id, duration, returned records and actual cost. A new admin "Provider operations" page exposes them.
- Background start: `greplio:start-connected-analyses` (every 5 min) + `LocationAnalysisService::startInBackground`
  begin the first analysis without a page visit. Silent US/en fallbacks removed from `DataForSeoEvidenceProvider`.
- Signed-in DEV captures: Home, Keyword Research, Competitor Intelligence, Growth Opportunities and Business Twin
  at 1440/768/390/320 px, 0 overflow and 0 console/network errors.
- Full suite: 1537 tests, 9064 assertions, 0 failures; Pint passed. Evidence:
  `docs/ai-gbp-manager/evidence/growth-04-1-1/` with `report.html`, `report.pdf`, provider JSON, screenshots,
  manifest, checksums and ZIP.

Open: full decoupling from the internal report carrier (acceptance #5), admin-page browser capture (no admin
credential available), the 31 December 05:22 Bucharest unattended Twin run (separate acceptance), owner approval
of the two research prompt drafts, processor/retention decisions, and independent acceptance.

## GROWTH-04.1.2 — keyword quality, evidence integrity, rankings and final acceptance (31 December 2026)

Implemented and DEV-tested on `feature/customer-dashboard`, tested revision `6fb7790b` (not independently
accepted). This pass corrects the defects found in the independent investigation of GROWTH-04.1.1:

- `KeywordRelevanceService` now reconciles both new and existing observations with one industry-agnostic
  relevance lifecycle. Hosting terms for the dental clinic were pruned from demand and ranking; report-baseline
  measurements and provider-suggested terms are preserved, and rejected terms are revalidated before paid work.
- AI classification can no longer overwrite measured local search volumes; measurements are re-attached to every
  portfolio group after classification.
- AI discovery can no longer confirm an inferred service, and prior market demand is no longer treated as an
  offering. Business-type searches (e.g. `clinica dentara`, `cabinet stomatologic`, `medic stomatolog`) are no
  longer asked as service-confirmation questions.
- Competitor Maps website mapping now reads the documented `url`/`domain` fields.
- Ranking visualization uses real geographic points, kilometre units for Romania, top-3/top-10/best summary, and
  distinct colors for 1-3, 4-10, 11-20, not found and unavailable points.
- Async Maps provider rows now record country, language and duration; `dataforseo:backfill-provider-metadata`
  reconstructed 1837 historical rows from retained task parameters.
- Recurring API-first keyword discovery is wired behind the existing `continuous_intelligence.paid_refresh_enabled`
  gate and reuses the purchase ledger; it was not run live-paid to avoid an unnecessary purchase.
- An unresolvable market now fails explicitly instead of silently becoming the United States.

Full suite: 1545 tests, 9092 assertions, 0 failures; Pint passed. Signed-in DEV browser checked Home, Keyword
Research, Growth Opportunities, Competitor Intelligence, Google Maps Rankings and Business Twin at
1440/768/390/320 px with 0 overflow, 0 console errors, 0 page errors and no hosting keywords in the active
views. Evidence: `evidence/growth-04-1-2/`.

Open: full decoupling from the internal report evidence carrier, authenticated admin page capture (no admin
credential), owner approval of prompt wording changes, processor/retention decisions, and independent
acceptance. No new DataForSEO purchase was made for this package.

## GROWTH-04.1.3 — keyword quality, service identity, rankings and automatic research closure (31 December 2026)

Implemented and DEV-tested on `feature/customer-dashboard`, tested revision `f8e4076c` (not independently
accepted). Corrects the functional findings from the GROWTH-04.1.2 review:

- `KeywordRelevanceService` now uses a three-state model (relevant / candidate / irrelevant). Historical
  report-baseline measurements are validated, never exempt; provider provenance alone does not imply
  relevance; malformed first-party terms (`array`, `demo`, `null`, `undefined`) are filtered; and rejected
  terms stay rejected across observation merges.
- Recurring API discovery no longer falls back to US/en, reports completed/partial/failed per provider
  operation, and advances freshness only for completed runs. `DataForSeoEvidenceProvider` refuses paid work
  without a resolved country and language.
- Owner service-confirmation questions strip price, proximity, city, urgency and opening-hours modifiers:
  `detartraj pret` now asks about `detartraj`, and `preturi implant dentar` about `implant dentar`.
- Romanian intent recognition covers price, emergency, repair, installation and informational searches.
- Live cycle 99 removed `array`, `demo`, hosting terms and `centru medical de diagnostic imagistic` from the
  clinic's active keyword research.

Full suite: 1545 tests, 9092 assertions, 0 failures; Pint passed. Signed-in DEV browser checked the six
customer screens at 1440/768/390/320 px with 0 overflow, 0 console errors and 0 page errors. Evidence:
`evidence/growth-04-1-3/`.

Open: a licensed basemap for the geographic ranking view, full decoupling from the internal report evidence
carrier, monthly-cap parity between discovery and the collection planner, authenticated admin capture, and
independent acceptance. GROWTH-04.2 Competitor Gap Intelligence remains the next major feature.

## GROWTH-04.1.5 — collection reliability, task recovery and international closure (31 December 2026)

Tested revision `7d46b922` on `feature/customer-dashboard`. Recovered the interrupted
`growth-04-1-4-fresh` run (all 43 Maps tasks, $0.0298 actual); separated purchase identity from run
identity; made recurring Maps collection asynchronous with a scheduled free `dataforseo:recover-tasks`
recovery; retained provider numeric status codes; corrected demand/ranking measurement integrity; and
completed the international category edge cases. Independent reviewer verified the original defects were
fixed and found three follow-up items, all fixed and re-verified. Full suite: 1574 tests, 9173 assertions,
0 failures; Pint passed; signed-in DEV browser checked 9 screens at 1440/768/390/320 px with 0 errors.
Evidence: `evidence/growth-04-1-5/`.

Open: full decoupling from the internal report evidence carrier, the Google Ads keyword dataset outage
(`50301`, documented live-verification blocker for keyword expansion), authenticated admin capture, and
final independent acceptance. GROWTH-04.2 remains gated on the Keyword Research foundation and collection
reliability acceptance.

## GROWTH-04.2.1 — finish the connected growth workflow (31 December 2026)

Implemented on `feature/customer-dashboard`, commit `02ce185e` (pushed). **Not complete, not accepted.**
This pass removes the all-or-nothing dependency that kept a connected business waiting on Maps and Google
Ads before its first useful recommendations:

- `GrowthReportCollector::scan()` no longer throws `provider_pending`: completed scans are persisted,
  pending ones are labelled `scans_pending` / `scans_unavailable` (`provider_pending`), and the report
  build finishes so the location links and the weekly manager cycle runs.
- Failed Google Ads keyword batches are no longer recorded as `requested`, failed refreshes no longer
  advance freshness, and empty intent is recomputed after recovery, so previously failed keywords become
  measurable once the provider returns.
- The no-demand Maps fallback uses the resolved market search language (`ro`/`de`/`es`/…), not the English
  provider label; an existing queued scan is collected by its existing task id on resume.
- `ObservationBuilder` surfaces already-held `competitor_evidence` and `discovery` rows, so Competitor
  Intelligence and Keyword Research render without waiting for ranking or demand.
- `OpportunityCandidates::comparisons()` uses provider-observed competitors for service/category gaps even
  before ranking; the Competitor Intelligence gaps link to the same persisted Growth Opportunity keys.
- `BusinessRecommendations::ensureDeterministic()` builds profile actions from stored business facts alone
  (no AI or growth provider), hooked into twin settle and the AI failure path.
- Home now renders one consistent research line and the analysis status no longer claims the business
  information is not ready.
- `greplio:reset-location-research` gained `--dry-run`, tenant-scoped report archiving and a report-level
  Maps task check; no destructive reset was run.

Full suite: 1581 tests, 9203 assertions, 0 failures; Pint passed. Verification performed locally only.
Open: DEV deployment and the mandated signed-in Playwright verification at dev.greplio.com (deployment
credentials are not available in this environment), the DataForSEO Google Ads outage remains a documented
keyword-measurement limitation, authenticated admin capture, and independent review/acceptance.

## GROWTH-04.2.2 — keyword meaning, measurement status and DEV acceptance (31 December 2026)

Implemented and DEV-verified on `feature/customer-dashboard`, tested revision `ee0f678b` (not
independently accepted). Continues the evidence-only recovery from `e5112d35` without a new engine:

- `SearchInterpretation` separates business category, service identity, geographic modifier, price,
  opening-hours, urgency and insurance modifiers. `cabinet stomatologic Iași`, `… Tătărași`,
  `… prețuri`, `… non stop` and `… CAS` remain research candidates without becoming owner questions;
  `implant dentar Iași` and `prețuri implant dentar` share one `implant dentar` question. Competitor
  categories/services are asked once through the comparison findings, not again as keyword questions.
- `ObservationBuilder::fromEvidence` reuses the normal intent/evidence pool, passes real direct
  categories into scan competitor filtering, maps retained competitor fields faithfully, and never
  advances demand freshness without at least one measured volume. `ObservationMerge` repairs the older
  false-fresh demand timestamps.
- Maps screens distinguish an observed point from a failed point: an all-unavailable scan now reads
  "Not measured"/"Unknown" instead of "0 of 0", while an observed not-found point stays a valid
  `0 of N` negative. Home and the working-on list no longer claim research is up to date when demand
  is unmeasured.
- Competitor gap cards link to the exact persisted Growth Opportunity and open its details directly.

Full suite: 1589 tests, 9235 assertions, 0 failures; Pint passed. Signed-in DEV Playwright verified Home,
Keyword Research, Growth Opportunities, Competitor Intelligence and Google Maps Rankings at
1440/768/390/320 px after a fresh owner-visible cycle on location 106, with 0 console/page/network errors.
Evidence: `docs/ai-gbp-manager/evidence/growth-04-2-2/`; ZIP:
https://dev.greplio.com/growth-04-2-2-evidence/greplio-growth-04-2-2-evidence.zip

Open: the nine Maps tasks in purchases 1945–1953 completed at the provider with no usable points (the
screen now reports this truthfully); a dedicated insurance-affiliation question is not implemented;
authenticated admin-page capture remains blocked by the missing admin credential; and independent
acceptance is still required.

## GROWTH-04.3 — real local search intelligence and measurement integrity (31 December 2026)

Implemented and DEV-verified on `feature/customer-dashboard`, tested revision `2800f195` (not
independently accepted). A focused correction, not a redesign:

- One measurement truth: an all-unavailable Maps scan no longer advances ranking freshness and reads
  as "Map positions: not measured yet" on Growth Opportunities, matching Google Maps Rankings. A
  newer failed attempt no longer overwrites the last successful measurement; the failure is recorded
  separately and the SVG labels unavailable points as unavailable.
- Legacy discovery rows without provenance are no longer owner/Google-confirmed. AI/legacy English
  suggestions stay uncertain in a Romanian market, while observed first-party search terms remain
  evidence and replace legacy/AI wording for the same phrase.
- Competitor gap links land on the exact persisted Growth Opportunity; its details and id render on
  the page, and the browser check confirms the navigation.
- A real DataForSEO Live Advanced diagnostic for `cabinet stomatologic` at the business coordinates
  returned 20 result rows including rating, review count, category and place ID. A 3×3 diagnostic
  batch returned 162 rows across 8 of 9 points for USD 0.014, isolating the earlier empty grid to the
  async task/provider state rather than the response parser.

Full suite: 1592 tests, 9241 assertions, 0 failures; Pint passed. Signed-in DEV Playwright verified
the five customer screens at 1440/768/390/320 px with 0 console/page/network errors and all nine
machine checks passing. Evidence: `docs/ai-gbp-manager/evidence/growth-04-3/`; ZIP:
https://dev.greplio.com/growth-04-3-evidence/greplio-growth-04-3-evidence.zip

Open: re-exercise the async grid recovery end to end on a fresh grid; persist the now-demonstrated
live competitor ratings/reviews into the Competitor Intelligence screen; simplify notifications
further; authenticated admin capture remains blocked; independent acceptance is still required.

## GROWTH-04.3.1 — complete Maps measurement and competitor intelligence (31 December 2026)

Implemented and DEV-verified on `feature/customer-dashboard`, tested revision `038ee56a`
(pushed; not independently accepted). A focused completion, not a redesign:

- One measurement truth (`MeasurementState`): only `observed` points count. An all-failed scan is
  `ATTEMPTED`, never `MEASURED`; pending/malformed points never count as success.
- `CollectionPlanner` re-plans failed scans instead of skipping them forever. When the provider
  tasks already completed, the retry is free (ledger re-read); otherwise it is priced and respects
  the existing caps.
- The primary category becomes a confirmed, demand-independent search target
  (`KeywordSeedDiscovery`/`SearchDiscovery`/`KeywordLifecycle`), so Maps measurement no longer
  waits on Google Ads demand.
- `ObservationBuilder`/`CompetitorProfiles`/`GeographicRankingScanService` persist
  `rating.value`/`rating.votes_count`, categories, category ids, address, coordinates and domain;
  one place id = one competitor; a missing new rating never erases a held valid rating.
- `ContinuousIntelligenceService` localizes direct categories and merges Maps competitors back
  into the profile list after collection.
- Home reports each research dimension truthfully; Rankings shows coverage and unavailable counts;
  Keyword Research shows Maps visibility; Competitor Intelligence shows ratings/reviews and
  conditional gap wording.

Real verification on location 106: the abandoned `dental clinic near me` grid (purchases
1945–1953) was re-collected for free and now renders 9 of 9 points (top 3 0, top 10 1, best #9).
`clinică de stomatologie` and `dental clinic` were submitted as fresh Standard asynchronous grids
(18 tasks) without demand; they were still queued at the provider (40601) at capture time and are
recovered for free by the every-minute `dataforseo:recover-tasks` scheduler. New DEV provider
spend: USD 0.2916. Full suite: 1595 tests, 9253 assertions, 0 failures; Pint passed. Signed-in DEV
Playwright: 6/6 checks, 0 console/page errors, no horizontal overflow, exact opportunity #1497
navigation. Evidence: `docs/ai-gbp-manager/evidence/growth-04-3-1/`; report and ZIP:
https://dev.greplio.com/growth-04-3-1-evidence/

Open: the two fresh Romanian primary grids remain queued at the provider at capture time;
independent review and independent visual acceptance are still required.

## GROWTH-04.4 — from local intelligence to actionable business improvements (31 December 2026)

Implemented and DEV-verified on `feature/customer-dashboard`, tested revision `c852679b`
(code built at `585352a3`, plus two regression tests in `c852679b`).
(pushed; not independently accepted). A focused correction, not a new engine:

- One shared competitor collection: every observed Maps business is kept with a
  `comparable` flag, identity is normalized by place id and CID, and the Competitor
  Intelligence screen prioritizes genuine competitors. The five ranking leaders for
  location 106 now appear with rating, review count and measured visibility, while
  businesses merely seen in results stay separate and are excluded from comparisons.
- Newer valid observations win and missing fields never overwrite held values.
- Keyword classification is deterministic and industry-agnostic: category labels are
  matched directly, informational/navigation wording stays rejected even with measured
  volume, branded searches (own or competitor) and single ambiguous words no longer
  become service-confirmation questions.
- Keyword Research now surfaces measured, pending and unavailable ranking searches
  without a discovery or demand row, and sorts measured searches first. `dental clinic
  near me` is visible with its exact map link.
- A shared service inventory on Services and Business Twin gives one confirm, decline,
  not-sure or custom-add decision per offering, persisted through the existing service
  decision records and reused by every screen.

Real verification on location 106: the recovered `dental clinic near me` measurement is
preserved (9 points, top3 0, top10 1, best #9); the competitor count reconciled from 19
to 45 with the five ranking leaders present; the 12 previously inappropriate
service questions are gone (2 category questions remain on the Categories screen).
The 18 fresh Romanian primary-category grids were recovered for free and the cycle
completed, adding `dental clinic` (best #1) and `clinică de stomatologie` (best #3)
alongside the historical `dental clinic near me`. New DEV provider spend: USD 0.1953;
AI spend USD 0.00. Full suite: 1600 tests, 9275 assertions, 0 failures;
Pint passed. Signed-in DEV Playwright: 28 captures at 1440/768/390/320, 0 console/page
errors, 0 failed requests, no horizontal overflow. Evidence:
`docs/ai-gbp-manager/evidence/growth-04-4/`; report and ZIP:
https://dev.greplio.com/growth-04-4-evidence/

Open: independent review and independent visual acceptance are still required.

## GROWTH-05.1 — from intelligence to Google profile improvements (1 January 2027)

Implemented and DEV-verified on `feature/customer-dashboard` (baseline `c852679b`;
not independently accepted). A focused execution pass that reuses the existing
Business Twin, Growth Opportunity, BusinessAction, authorization and execution
infrastructure — no new engine, table or provider integration:

- Related search wordings now become one owner question. Generic service heads
  (`tratament`, `treatment`, `service`) cluster into a single decision with the
  alternate wordings kept as evidence; navigational candidates (street, district,
  university, hospital) are rejected deterministically.
- The Services screen now shows three sections — Currently on Google, Services you
  offer that are not yet on Google, Suggested services requiring your confirmation —
  plus prepared changes and a custom-add input. Confirming a service persists the
  decision and immediately attempts the supported service-list improvement.
- Category questions are answered on Categories through the same persisted
  opportunity records, and comparison summaries now separate total comparable
  businesses with a category from those seen in the top three.
- Notifications no longer double-count the services/categories profile topics, the
  generic "which services do you offer" question was removed in favour of the
  inventory, and Home's last-checked date prefers the latest intelligence check.

Real verification on location 106: the seven raw service candidates reduced to two
suggested items (one treatment cluster + the structured "Teeth whitening" service),
the two category questions are visible on Categories, and no navigational junk
remains. Full suite: 1603 tests, 9282 assertions, 0 failures; Pint passed.
Signed-in DEV Playwright: 24 captures at 1440/768/390/320 with 0 console/page
errors, 0 failed requests and no horizontal overflow. DataForSEO DEV spend for the
package: USD 0.18; AI spend USD 0.0295 (DeepSeek Flash runtime tasks); no Google
write was performed. Evidence: `docs/ai-gbp-manager/evidence/growth-05-1/`;
report and ZIP: https://dev.greplio.com/growth-05-1-evidence/

Open: live Google publication (disabled and deferred to the next authorized
package), independent review and independent visual acceptance.

## GROWTH-05.1.1 — correct service intelligence, categories and publication readiness (1 January 2027)

Implemented and DEV-verified on `feature/customer-dashboard` from the GROWTH-05.1 baseline
(implementation commit `1fea4a38`, evidence commit `2395646c`; not independently accepted).
A focused correction of GROWTH-05.1, not a new engine:

- Generic service-head clustering (`tratament`, `treatment`, `service`, …) is removed.
  `implant dentar Iași` and `prețuri implant dentar` still share one identity because
  `SearchInterpretation` strips modifiers, while `tratament retragerea gingiilor`,
  `tratament pericoronarită` and `tratamentul endodontic` remain separate owner decisions.
  Generic "general dental treatments" wording is broad evidence, not an owner question.
- Services keeps the three required sections without the redundant empty profile table; every
  suggestion shows a source-specific reason and the pending decision count. Home now reports
  service, category and recommendation counts from one shared attention source.
- Categories uses the verified localized label ("Clinică de stomatologie") while retaining the
  canonical `categories/gcid:dental_clinic` identity, and primary/additional category editing uses
  a searchable Google category selector resolved against the business market language.
- The description workflow resolves the business language from the market, records the AI task,
  model, prompt version, outcome and cost, and a real DeepSeek Flash Romanian description was
  generated and inspected on DEV.
- Full suite: 1610 tests, 9305 assertions, 0 failures; Pint passed. Authenticated DEV Playwright:
  9 screens × 1440/768/390/320 px, 0 horizontal overflow, 0 console errors, 0 page errors and only
  the blocked Google Analytics beacon as a failed request.

Evidence: `docs/ai-gbp-manager/evidence/growth-05-1-1/`; report and ZIP:
https://dev.greplio.com/growth-05-1-1-evidence/
ZIP (cache-busting URL): https://dev.greplio.com/growth-05-1-1-evidence/greplio-growth-05-1-1-evidence.zip?v=280904e2

Open: live Google publication is BLOCKED (public writes remain disabled and no live write was
performed), independent review and independent visual acceptance are still required.

## GROWTH-05.1.2 — real acceptance closure and profile optimization corrections (1 January 2027)

In progress on `feature/customer-dashboard` (implementation commit `386a8dab`; not complete).
This pass repairs the acceptance process and the functional defects found by the independent
review of GROWTH-05.1.1:

- The acceptance generator no longer assigns a PASS from a requirement's section. Every requirement
  defaults to NOT RUN, and a PASS requires a specific executed test or verification reference.
  `acceptance-validator.mjs` and its node tests cover missing, duplicate and unknown IDs, missing
  evidence, fabricated/default PASS and mismatched revision.
- Category editing no longer fails with "Undefined variable $service". Primary and additional
  category editors are covered by automated tests, and browser-supplied category identifiers are
  revalidated server-side against the provider catalogue with no US/English fallback.
- Laser dentistry wordings share one service decision while distinct treatments stay separate;
  "tratare carii acasa" is treated as informational, not an owner service question; intent-only
  acquisition keywords no longer become "work you already show" claims.
- Home and Services now agree on pending service counts by including Google catalogue suggestions
  that do not yet have a persisted growth opportunity.
- The real DeepSeek Flash description execution now records its sanitized input evidence in
  addition to provider, model, prompt version, outcome and cost.

Full suite: 1616 tests, 9323 assertions, 0 failures; Pint passed; the acceptance-validator node
tests pass. DEV verification confirmed the category editor opens without a 500 and the service
counts match across Home and Services.

Open: independent execution-based QA, independent visual inspection, authenticated admin-screen
verification, live Google publication (still BLOCKED), the separate GROWTH-05.1.2 correction
matrix, and final evidence re-packaging. GROWTH-05.1.1 and GROWTH-05.1.2 are not declared complete
while those mandatory gates remain.

## GROWTH-05.1.3 — focused profile optimization and acceptance closure (1 January 2027)

Implemented on `feature/customer-dashboard`; implementation commit `f41c6b2c` (not complete).
This pass repairs the remaining GROWTH-05.1.2 defects:

- The category editor now uses the canonical `BusinessCategoryResolver` localized label, so the
  Categories table and editor show the same label while the Google category id stays unchanged.
- A shared `ServiceConfirmationKey` gives equivalent wordings (for example Endodontic Treatment and
  Tratamentul Endodontic) one owner decision, while distinct treatments stay distinct. Original
  phrases are preserved as alternate evidence.
- `SearchInterpretation` no longer turns practitioner titles such as Root Canal Specialist into a
  service confirmation, and declined services no longer reappear through equivalent wordings or
  catalogue suggestions.
- Maps freshness now reports the latest successful measurement and keeps the oldest active
  measurement for staleness; failed or pending scans never advance freshness.
- Owner attention no longer double-counts a profile recommendation that already has a
  corresponding short question.
- The acceptance generator no longer contains hardcoded PASS outcomes. PASS rows are derived only
  from PHPUnit, Playwright, Node or manual verification artifacts, and the validator rejects
  fabricated, empty, unrelated or revision-mismatched evidence.

Full PHPUnit: 1624 tests, 9338 assertions, 0 failures. Acceptance-validator node tests: 14 pass.
Authenticated DEV Playwright: 9 screens × 1440/768/390/320, 0 console/page errors, 0 horizontal
overflow, 13/13 real interaction checks passed, and only the blocked analytics beacon failed.

Open: DEV deployment/revision parity is BLOCKED (no deployment path available), independent visual
review and independent execution-based review remain outstanding, authenticated admin-screen
verification is BLOCKED, and live Google publication remains BLOCKED. Do not declare GROWTH-05.1.3
complete while those gates remain. Next milestone: GROWTH-05.2 should close the authorized Google
profile execution loop before automatic content generation.

## GROWTH-05.2 — Google profile optimization execution and verification (1 January 2027)

Implemented on `feature/customer-dashboard`; implementation commits `afc87b36`, `bfc91a0e` and
`53e4dc71`
(not independently accepted). A focused closure of the Google profile execution loop, reusing the
existing Business Twin, Growth Opportunity, proposal and execution services — no new engine:

- `intelligence:reconcile {location}` reprocesses the latest retained observation through the
  current relevance, candidate, planner and Growth Opportunity Engine rules. Location 106 now shows
  5 service decisions on both Home and Services, the duplicate endodontic wordings and the
  Root Canal Specialist row are retired, and ranking freshness reads latest successful
  2027-01-01T10:24:42Z / oldest active 2026-12-31T20:20:39Z. Reconciliation is idempotent.
- `OwnerAttention` reads `ServiceInventoryService::pendingDecisions()` so every screen counts the
  same concept-deduplicated decisions.
- `GrowthActionBridge::prepareService` writes verified predefined services as
  `structuredServiceItem` identities and always preserves the complete existing provider list plus
  the one approved addition.
- `ProfileChangeExecutionService` verifies only after an authorized read-back, refreshes the
  relevant Business Twin fact from the verified observation and completes the corresponding
  opportunity only when the read-back matches. Provider success, rejection, timeout, stale state,
  unsupported capability and duplicate execution are covered by fixture tests.
- The acceptance validator now parses structured PHPUnit, Playwright, Node and manual artifacts,
  validates exact test identities, recorded outcomes and revision consistency, and rejects
  requirement-ID-only or older-revision failed evidence. Page-load and interaction checks are
  recorded separately.

Full PHPUnit: 1643 tests, 9436 assertions, 0 failures. Pint passed. Acceptance-validator node
tests: 16 pass. Authenticated DEV Playwright: 9 screens × 1440/768/390/320, 0 console/page errors,
12/13 checks passed and 1 description-editor interaction blocked. Evidence:
`docs/ai-gbp-manager/evidence/growth-05-2/`; report and ZIP:
https://dev.greplio.com/growth-05-2-evidence/

Open: live Google publication remains BLOCKED (no explicit external-write authorization), visual
inspection and independent execution-based review remain outstanding, and authenticated
admin-screen verification is BLOCKED. Do not declare GROWTH-05.2 complete while those gates
remain. Next milestone: GROWTH-06 automatic Google post generation should stay behind until the
authorized live publication loop is independently cleared.

## GROWTH-05.2.1 — final functional closure and independent acceptance (1 January 2027)

Implemented on `feature/customer-dashboard` (implementation `b8cdaede`; evidence
`b8cdaede`; not independently accepted). A focused closure, not a redesign:

- `SearchDiscovery::classified()` now re-derives a discovered row's `confirmed` flag from its
  source only (`primary_category`, `listed_service`, `owner_confirmed`), so stale historical
  `source=evidence` rows can no longer stay confirmed forever.
- `OpportunityCandidates::discovered()` runs `SearchInterpretation` and only promotes a confirmed
  row to "work you already show" when it names a distinct service. Business-type, practitioner-
  title and appointment wording no longer becomes measured work.
- `SearchInterpretation` classifies urgency-qualified trade words ("emergency plumbing") and
  delivery/service nouns ("Lieferservice") as unconfirmed offerings, while booking searches stay
  unknown. `intelligence:reconcile` reclassifies retained discovery before recomputing.
- Location 106 reconciliation is idempotent and retires the misleading `measurement_needed` rows
  for root canal specialist, endodontic treatment and urgent dental appointment.
- The description QA selector now uses the real "Tell me what to change" control; the full
  open → enter → DeepSeek Flash draft → edit → cancel → reopen flow passes in DEV.
- Authenticated admin verification (team@greplio.com) now passes for AI Tasks, AI History and
  Provider Operations.

Full PHPUnit: 1646 tests, 9445 assertions, 0 failures. Pint passed. Acceptance-validator node
tests: 16 pass. Authenticated DEV Playwright: 9 screens × 1440/768/390/320, 15/15 checks passed
(9 page-load, 6 interaction), 0 console/page errors and only the blocked analytics beacon.
Admin QA: 6/6 checks passed. Acceptance matrix: 46 rows — 39 PASS, 5 NOT RUN, 2 BLOCKED.
Evidence: `docs/ai-gbp-manager/evidence/growth-05-2-1/`; report and ZIP:
https://dev.greplio.com/growth-05-2-1-evidence/

Open: live Google publication and external read-back remain BLOCKED (no specific external-write
authorization), isolated QA service/category decision interactions (3.1.3, 3.1.4) are NOT RUN,
and independent visual and execution-based review (5.1.5, 7.1.4, 7.1.5) are NOT RUN because the
environment could not deliver tasks to independent reviewer agents and this model cannot view
images. These are recorded honestly; the package is not declared complete.

## GROWTH-06.1 — automatic weekly Google post drafts (2 January 2027)

Implemented and tested on `feature/customer-dashboard`; final tested implementation revision
`ae540476`. Not complete and not independently accepted:

- Added a scheduled hourly dispatcher, a thin queued job, a unique local-week generation row,
  per-location serialization and bounded retries. The existing Business Twin, Growth
  Opportunities, AI Brain `content/gbp_post_draft`, `BusinessContentItem`,
  `ContentPolicyGuard`, scheduler, Horizon, Posts & Calendar and owner-attention system are
  reused. No new AI manager, scheduler, CMS, notification engine or publication path exists.
- Topic selection is deterministic. It uses only confirmed/listed non-declined services,
  stored demand/competitor/ranking evidence, verified website facts, products, market
  language, localized categories and prior content. It rotates topic angles and excludes
  rejected or failed wording.
- Validation rejects unsupported services, commercial claims, professional/medical claims,
  internal confirmation wording and contact channels not present in the Business Twin.
  The active runtime model and prompt were not changed.
- Posts & Calendar now shows preparation reason, intended date and direct Preview, Edit,
  Approve privately, Decline and Postpone actions. Private approval is distinct from
  publication. Home uses the same content record and links to it.
- The real DEV scheduler and Horizon workers generated eight final private drafts for four
  explicitly fictional businesses over two weeks. The development-only QA businesses pause
  after their second completed week. Real execution produced 46 provider responses and
  `$0.005299` retained correction-inclusive estimated cost; final gallery cost is
  `$0.000991`. One schema-invalid response created no content. No response was mocked and
  no external Google publication occurred.
- Independent content review initially FAILED three drafts for inferred daily specials,
  an unconfirmed estimate process and an unconfirmed combination of offerings. The guard
  was corrected, those drafts were regenerated through DeepSeek Flash and the fresh
  independent evaluation is recorded separately in the evidence folder.
- An independent execution-QA report exists for an earlier runtime candidate, but no report
  is pinned to `ae540476`; row 12.1.25 therefore remains NOT RUN for this exact revision.
  Final PHPUnit: 1,675 tests, 9,567 assertions, 0 failures. Acceptance-validator
  Node tests: 17 pass. Dirty-code Pint passed. Browser QA: 11 screens, 44 captures,
  23/23 checks, 0 console/page errors, 0 overflow and 0 Google publication requests.
- Acceptance matrix: 208 requirement rows — 204 PASS, 3 NOT RUN, 1 BLOCKED, 0 FAIL. See
  `docs/ai-gbp-manager/evidence/growth-06-1/ACCEPTANCE-MATRIX.md`.
  Real Google publication/read-back remains BLOCKED by package scope.
  The image-capable independent visual review is NOT RUN because no image-capable reviewer
  was available; functional browser checks are not visual acceptance. Independent execution
  QA at the exact revision is NOT RUN, and the evidence commit cannot verify its own future
  hash inside the committed matrix.

Evidence:
`docs/ai-gbp-manager/evidence/growth-06-1/` and
https://dev.greplio.com/growth-06-1-evidence/

Report: https://dev.greplio.com/growth-06-1-evidence/report.html
PDF: https://dev.greplio.com/growth-06-1-evidence/report.pdf
ZIP: https://dev.greplio.com/growth-06-1-evidence/greplio-growth-06-1-evidence.zip
Checksum: https://dev.greplio.com/growth-06-1-evidence/greplio-growth-06-1-evidence.zip.sha256

Do not declare GROWTH-06.1 complete while the exact-revision independent execution review or
visual review remains NOT RUN, or while the package-scope publication row remains BLOCKED.
