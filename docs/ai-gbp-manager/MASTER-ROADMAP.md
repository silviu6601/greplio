# Greplio | Product roadmap v2

**19 December 2026 · Delivery order · [Live checkpoint register](RELEASE-CHECKPOINTS.md) · US first · $99 per location per month**

**Decision** — Finish the free Growth Audit as the entry point. Carry its best recommendation into the connected account. Prove one useful change and its follow-up before expanding automation. The business test is whether owners renew because they can see worthwhile work being done.

Start with US plumbing and HVAC. Keep other industries and Romanian cases in regression coverage. Keep the existing Laravel, SaaSykit, Filament, Livewire, AI Brain and provider infrastructure. No restart.

## Customer dashboard (owner direction, 28 December 2026)

Current work: the simplified, mobile-first dashboard in `CUSTOMER-DASHBOARD.md`. It awaits independent review.

## 1. What the owner should experience

| Moment | What the owner sees | What Greplio must prove |
|---|---|---|
| Before signup | “Where am I missing visibility for a service I sell?” | Exact business, area, demand, local Maps coverage and relevant competitors |
| End of the audit | “What should I do first?” | One main recommendation and up to two others, or an honest reason to wait. Show a useful draft and the evidence. |
| After connecting | “What do you need from me?” | Match the location, verify the gap and ask only unresolved questions. Remember answers. |
| Before a change | “What exactly will change?” | Current and proposed values, evidence, approval, delivery method and who must act |
| Next week | “Did it happen?” | Applied and verified, awaiting Google, manual action required, failed or still unknown |
| Next month | “What did I get for $99?” | Work completed, observed changes, remaining uncertainty and next decision |

**Example from a delivered report.** Roto-Rooter Chicago had an estimated 320 monthly searches for the repair query. It appeared in the Maps top three at 0 of 49 points. Rescue Plumbing appeared there at 63.3%. The report should lead the owner to check whether the repair service is accurately represented and whether a relevant page exists. If both are already accurate, investigate the remaining visibility gap. Installation needs separate evidence. A city-level estimate tells us nothing about how many jobs this company lost.

## 2. Why the order changes

The repository has two numbering systems. The original audit tracks 04–06 still appear as pending. The delivered engineering packages 04–06 created opportunities, action preparation and content drafting. Use **R1–R7** for future releases and keep historical IDs intact.

| Work already recorded | Evidence and remaining gap | Where it closes |
|---|---|---|
| Foundation and audit 00–02 | Business understanding, profile inventory, direct connection flow and prepared work exist. Preserve earlier accepted infrastructure. Independent review of newer analytical output remains open. | R1, R2 |
| 03A–03C.4 | Keyword, grid and competitor code exists. Evaluate identity, relevance and denominators through the recommendations owners receive. | R1 |
| Engineering 04 / GOE | Persists opportunities and owner decisions. The executive summary and month plan still need a consistent source of priority. | R1 |
| Engineering 05 / AE | One path prepares a confirmed missing service. Fresh Austin evidence covered keyword discovery and volume only. Live mutation is unverified. | R2, R3 |
| Engineering 06 / CM | Drafts and internal schedules exist. A portable card cannot establish the authenticated opportunity-to-draft path. | R2, R4 |
| Original audit 04 / 05 / 06 / 09 | Reviews, content, photography, executive plan and customer experience have partial HTML coverage. Complete their public value together. | R1, with ongoing functions in R4 |
| Original 07 / 08 / 10 | Execution, recurrence and AI search visibility remain distinct. | R2–R5, then R7 |

### What the reports actually show

I reopened 17 historical report URLs and checked rendered HTML content. All 17 contain summary, opportunity, ranking, reputation, posts/photos, prepared work, AI visibility and plan sections. Seven include a no-result message for posts. Presence alone says nothing about whether the advice is useful. These are stored reports, not fresh provider measurements or a deployment check.

- **Roto-Rooter, Package 05.** The opening highlights arrivals, pricing and services. The opportunity list leads with water heater repair, sewer repair and measuring installation. Week one asks for connection and review invitations. These can all be valid, but the owner has to reconcile three agendas.
- **Lincoln Park Zoo and Art Institute.** Three opening tasks coexist with no high-confidence growth action. Separate observations worth investigating from decisions that need action. Never fill slots to reach three.
- **Deljo.** A phone discrepancy may reflect call tracking. Verify before suggesting a replacement, and explain why it might take precedence over a description change.
- **Roto-Rooter review coverage.** The retrieved sample was 50 of 8,590, with 45 written reviews. Use the correct denominator for themes and reply coverage. Do not extrapolate to all customers.
- **Package 06 source inspection.** The content selector requires confirmed rows for three types. The engine's confirmation branch applies to unconfirmed services, and it emits measurement_needed where the selector expects unmeasured_offering. Reproduce this in the real UI. Scheduling checks for an approved hash and parses time with strtotime. Test changed content, timezone and daylight-saving transitions before relying on scheduling.

## 3. Delivery order

Work on one release at a time. Each release ends in a demonstrable customer outcome. Follow this sequence for the next implementation cycle. On 19 December 2026 the independent artifact review of `bb5e191a` cleared local R1 functionality to advance to R2. Formal R1 quality, DEV and live reproduction gates remain open (see the checkpoint register). Existing independent acceptance requirements still apply. Do not start a separate R1 polish cycle before R2.

| Sequence | Customer outcome | Exit evidence |
|---|---|---|
| **R1 · Local functional checkpoint cleared; formal acceptance open** | A complete, credible free Growth Audit | Real no-login journey, one coherent plan, useful examples, desktop and mobile HTML, PDF consistency and conversion event |
| **Now · R2** | The owner can claim the audit and prepare the first safe action | Exact location matched, facts refreshed, owner decision remembered, one approved change carried through to manual handoff |
| **R3** | Greplio can prove what happened | Authorized test change with read-back where supported, or clearly tracked manual completion. Baseline and follow-up are comparable. |
| **R4** | Ongoing work saves the owner time | Real review drafts, content and photo workflows connected to the plan, with approval, history and honest delivery states |
| **R5** | A monthly report and subscription can support a paying pilot | Repeated measurements, evidence of completed work, Stripe test lifecycle and location entitlements verified |
| **R6** | Owners decide whether to renew | 30-location, 90-day pilot with costs, renewal and inquiry outcomes |
| **R7** | Expand what owners actually use | Add the best-supported request after pilot evidence, then retest cost and retention |

### R1 · Finish the audit first

1. **Find and confirm.** Search without login, confirm exact branch and service area, resolve ambiguity, suggest up to three distinct commercial searches. Allow correction without asking owners to do keyword research. Show progress and recoverable partial results.
2. **Measure.** Validate public profile identity, categories, service inventory, links, opening hours, attributes, accessibility, website and conversion paths. Distinguish observed, missing with reliable coverage, unknown, conflicting, stale, not applicable and connection required.
3. **Show the local market.** Use up to three meaningful 10×10 grids for full geographic audits. Each complete grid has 100 point-query pairs; three complete grids mean 300 pairs. Report successful points, failures, scan depth, location, date and rank coverage. Missing results and failed requests differ. Keep branch, venue, internal and irrelevant listings out of direct comparisons. Never borrow demand from a different intent.
4. **Explain reputation and activity.** Show review recency, sample limits, observed replies, dated themes and one safe response if supported. Check posts and photos separately. Include an authentic shot request and a service-specific post or website improvement when justified. Keep commercial claims, offers and dates verifiable.
5. **Decide once.** Build one versioned plan from the shared engines. Each action needs an ID, reason, evidence, owner input, proposed work, dependency, follow-up metric and date. Show the top decision first. Separate supporting investigations, strengths and measurement gaps. Every section references the same IDs. The 30-day calendar can sequence dependencies without silently changing priorities.
6. **Convert honestly.** Show a specific preview, an adjustable break-even calculation and the $99/location offer. Monthly fee divided by owner-supplied contribution per additional job gives break-even jobs, rounded up for whole jobs. Unknown or nonpositive contribution means no estimate. Explain what happens now and after connecting. Keep AI search explicitly unmeasured until tested. No ranking or revenue guarantees.
7. **Ship the experience.** Make detail expandable. Inspect 390px and 1440px visually, test overflow from 320px, inspect keyboard navigation and real CTA destination. Preserve PDF facts now. Redesign PDF only after HTML acceptance. Track start, matched listing, completed audit, plan viewed and connect click without leaking private data.

**R1 exit test** — A reviewer can identify the business, first priority, evidence, uncertainty, proposed work and next step in under a minute. Trace every primary recommendation to a measured observation or a clearly labelled question. Require one sparse case with no forced action.

### R2 · Carry the plan into the connected account

- Reuse the accepted direct OAuth flow. Bind the report to an authorized tenant and location using verified identity. A share link grants no management rights. Handle wrong branch, reconnect, revoked permission, repeated claim and stale report.
- Reconcile public findings with the managed profile. Suppress resolved gaps. Preserve owner corrections, declined services and deferrals. Ask whether a service is offered only when genuinely uncertain. This answer never grants permission to publish.
- Prove the existing service path end to end. Preserve existing services. Show an exact diff, reject stale evidence, bind approval to the proposed payload and prevent duplicates. Provide a manual path with clear instructions and a verification state.
- Fix the opportunity-to-content mismatch on a real eligible service and a declined one. Show the same selected service in the authenticated UI. Record a baseline before any change. Instrument connection, first decision and time to first useful work.

### R3 · Verify execution and measurement

- Inventory each operation by public documentation, account entitlement, adapter implementation, authorized test result and verified read-back. Check profile fields, media, standard posts, offers, events, review import and replies separately.
- Start with one low-risk approved service update on a specifically authorized test location. Keep public writes disabled otherwise. Test revalidation, retries, concurrent edits, partial failure, pending Google review and read-back. Record manual completion separately from provider verification.
- Expand safe fields one at a time. Preserve stronger review for category, name, address, phone, website and identity-sensitive changes. No silent overwrites.
- Repeat the same query, grid, language, depth and location. Mark a changed method as a new baseline. A pending provider response cannot count as success. If external access is blocked, prove the manual path and record the precise limitation for independent review.

### R4 · Deliver weekly service

**Reputation first.** Retrieve eligible reviews, detect unanswered and sensitive cases, draft a specific reply in the business voice and route it for human review. Keep replies draft-only under the current project rule. Include neutral review links, QR cards and staff reminders for all eligible customers. No incentives, selective invitations or review gating.

**Content and photos.** Build from verified services, seasonal evidence, website gaps and business history. Prepare posts, owner-supplied offers and events, article drafts and authentic photo requests. An owner can edit, decline, approve or defer. Compare the current payload with the approved version, invalidate approval on edits and schedule in the location timezone. Display local scheduling separately from provider scheduling or publication.

**Profile Guard.** Flag material changes and discrepancies. Give the owner one short list with the most valuable next action. No unnecessary tasks for a healthy profile. Verify an entire week on real inputs including a quiet location.

### R5 · Prove recurring value and commercial readiness

| Frequency | Work when due |
|---|---|
| Daily | Check authorized review activity and material alerts, suppress duplicates |
| Weekly | Recheck valuable service searches, competitor changes, website and profile drift. Prepare one concise owner update. |
| Monthly | Refresh demand and detailed comparisons, revisit opportunities, explain work and results, choose next priorities |
| After a change | Verify the applied state, then repeat the relevant measurement on a comparable schedule |

Show completed work, unresolved changes, Maps visibility, review activity and available Google performance metrics. Count call-button clicks, website clicks and directions separately. Use owner-confirmed qualified inquiries and bookings where available. Disclose missing data, seasonal effects and marketing changes. Avoid claims of causation.

Use the existing SaaSykit and Stripe test flow for $99 per active location. Prove checkout, entitlement, duplicate webhooks, additional location, failed payment, cancellation, access removal and reconnection. Resolve or isolate the reported ARPU test discrepancy before relying on commercial dashboards. Require independent billing and data-rights review before real charges. Finish PDF design against accepted HTML.

### R6 · Run the pilot

Recruit about 30 US plumbing and HVAC locations for 90 days. Obtain a comparable baseline, stagger starts when possible, and record exceptions. Test five assisted onboarding journeys first. Expand after the owner can reach a useful action. Capture renewal at the real price. The 1,000-location ambition is a growth goal, not evidence of demand.

| Hypothesis from the Growth Engine blueprint | Denominator or method |
|---|---|
| At least 70% accepted | Accepted recommendations / eligible recommendations shown, report unanswered separately |
| Below 5% confirmed wrong | Verified incorrect / reviewed recommendations, report review coverage |
| Under 10 minutes per week | Median active owner minutes per location-week, disclose upper quartile |
| At least 95% successful execution | Verified completions / approved improvements due, show manual and automatic separately |
| At least 80% measurable | Locations with comparable qualified inquiry counts / pilot locations |
| At least 60% improving | Locations with more qualified inquiries / measurable locations, also show whole cohort |
| At least 70% renewing | Paid renewals at $99 / locations reaching renewal, disclose churn and discounts |
| Under $20 direct monthly cost | Provider, AI, messaging, hosting and other direct usage per active location. Track human support and acquisition separately. |

Record audit completion, audit-to-connect, first approval, verified work and renewal as separate funnel steps. Analyze drop-off by trade. Treat the above as hypotheses. If owners accept actions but do not renew, investigate outcomes and effort before adding features.

### R7 · Expand selectively

Revisit AI visibility across named assistants with reproducible prompts, advanced attribution, optional SMS/email follow-ups with consent, CRM integrations, large-scale content automation, more industries and agency tools. Keep these out of the initial audit release. Extend one area only when pilot evidence shows a clear need.

### Business Growth Report (application version, 25 December 2026)

Built into the public report workflow and switched by `GROWTH_REPORT_ENABLED` (DEV only). Specification: `AUDIT-UX-RESET.md`, "application version". Open: tenth validation report, prompt approval, exposed-link revocation, independent acceptance. Completion pass of 25 December: cross-business corrections, saved report on the account, agent reviews clear; traceability in `evidence/final-business-growth-report/TRACEABILITY.md`.

## 4. Rules for every release

- **One system of facts.** PHP calculates counts, scores, eligibility, costs and statuses. The central Admin AI Brain manages per-feature interpretation, drafts, prompt versions, evaluation and rollback. The Business AI Manager remembers authorized owner decisions. Research changes require evaluation before activation.
- **Rights by source.** Verify permitted use, storage, sharing, AI processing and deletion separately for each provider. Google Business Profile API content has strict storage and aggregation conditions. Never assume a permanent raw-content warehouse is allowed. Keep owner decisions and permitted measurement records distinct. Protect tokens and private evidence.
- **Cost discipline.** Use supported geography, batch and deduplicate, cache only where allowed, retry safely and record failed calls. Three full 10×10 audit grids use 300 point-query pairs. The former 7×7 configuration used 147 pairs for three grids and is retained only as historical evidence. A proposed lightweight paid monitoring schedule of 30 terms × 9 points × four runs uses 1,080 pairs per month; it is not the full 10×10 baseline and must never be directly compared with it. Estimate actual costs from billed requests, depth, retries and AI. The earlier approximately $0.21 Austin validation covered two keyword tests only. Never quote it as a full audit cost.
- **Fix critical defects now.** P0 covers identity contamination, unauthorized changes, privacy, billing or materially false facts. P1 covers broken primary journeys, conflicting instructions, misattributed demand or an unusable report. Deliver related fixes together with regression tests. Log P2/P3 with examples and revisit once the complete path works.
- **Independent review.** Preserve previous acceptance. Reconcile open items from 01–06 against the current contract before advancing. Score technical correctness, intelligence and owner usefulness independently using a predefined rubric and held-out examples. Retain the 90/100 quality target and zero critical failures. No score overrides a critical defect. Separate author delivery from independent acceptance. A blocked external operation stays unverified.
- **Evidence bundle.** Every report change needs actual before/after HTML, self-contained files, PDF parity, desktop and mobile captures, sanitized source traces, matching snapshot identifiers, real AI inputs and outputs where permitted, costs, test logs, Git revision, DEV deployment status and a checked ZIP with SHA-256. Inspect content behind every link. A 200 response or a passing test count alone does not establish quality. Keep synthetic fixtures confined to labelled tests.

## 5. Research and inspection record

**Repository.** [Branch revision checked](https://github.com/silviu6601/greplio/commit/d3393764170838b02aa4fae41e60ad95079318ac) matched the submitted Package 06 head. [Documentation directory](https://github.com/silviu6601/greplio/tree/d3393764170838b02aa4fae41e60ad95079318ac/docs/ai-gbp-manager) includes the roadmap, vNext contract, review index, backlog, opportunity plan, architecture, AI Brain, provider contracts, acceptance records and delivery notes. I checked the report template, opportunity lifecycle and content selector, the [Package 05 HTML source](https://github.com/silviu6601/greplio/blob/d3393764170838b02aa4fae41e60ad95079318ac/public/package-05-evidence/roto-rooter/report.html) and [Package 06 portable demo](https://dev.greplio.com/package-06-evidence/browser/content-manager-demo.html). No new provider scan, live account mutation, billing run or authenticated acceptance test was performed for this roadmap.

**Project material.** The 23 numbered sources cover the original AI Manager plan, per-feature AI principle, two visually matching Merchynt PDF captures, 13 journey screenshots, DataForSEO comparison and ideas, ranking playbook and three GBP / keyword / business strategy texts. Earlier materials include the Growth Engine blueprint, 03C.3 review and handoff, pasted iterations, 03C.1–04 deliveries and the supplied 05–06 summaries. Repeated copies carry no extra evidentiary weight. The screenshot flow informed the listing, area, keyword, progress and offer sequence. Skip artificial urgency and speculative lost-revenue estimates. This review covers the supplied and accessible materials, without recertifying every historical external archive.

**Primary sources checked for this revision**

- [Merchynt Paige](https://www.merchynt.com/paige) promotes a free audit leading into management. Its commercial claims do not validate Greplio outcomes.
- [Google local ranking](https://support.google.com/business/answer/7091?hl=en) explains relevance, distance and prominence. Avoid guarantees.
- [DataForSEO keyword volume](https://docs.dataforseo.com/v3/keywords_data/google_ads/search_volume/live/) and [Maps results](https://docs.dataforseo.com/v3/serp/google/maps/live/advanced/) support separate demand and geographic observations. [Reviews](https://docs.dataforseo.com/v3/business_data/google/reviews/task_post/) and [business updates](https://docs.dataforseo.com/v3/business_data/google/my_business_updates/task_post/) require coverage checks.
- [Google API policies](https://developers.google.com/my-business/content/policies), [performance metric definitions](https://developers.google.com/my-business/reference/performance/rest/v1/DailyMetric), [review requests](https://support.google.com/business/answer/3474122?hl=en) and [engagement policy](https://support.google.com/contributionpolicy/answer/7400114?hl=en) govern the design.
- Bundle.social describes [posts](https://bundle.social/google-business-profile-posts-api) and [review import and replies](https://bundle.social/google-business-profile-reviews-api). Verify actual account access and adapter behavior separately.



### 10×10 full-grid standard (owner decision, 20 December 2026)

**Superseded on 27 December 2026** by the owner's adaptive measurement decision: see [GEOGRAPHIC-MEASUREMENT.md](GEOGRAPHIC-MEASUREMENT.md) (3×3 screening, selective 5×5). Stored 10×10 measurements are kept and reused. The text below is history.

New full Maps audits and full paid baselines use 10 rows × 10 columns (100 unique point-query pairs per keyword). Choose geographic extent from actual business/service area and persist it, along with exact coordinates, stable row/column identity, centre, spacing, query, device/language, depth and provider settings. With even dimensions the geographic centre lies between four points; never add a hidden 101st point. Reuse coordinates exactly on repeats. Prior 7×7 snapshots remain historical measurements; moving to 10×10 creates a new baseline, never a growth comparison. Smaller explicitly labelled lightweight checks may be used for cost-managed recurring monitoring, but compare only like-for-like. Full grid UI, export and reports must show actual 100-cell scope, failed/not-found distinctions and denominators. A complete grid improves spatial sampling, not causal certainty or guaranteed results. Estimate cost from actual billed operations, reserve via the existing shared $100/day development ceiling and preserve production controls. Implement the standard during R4 entry alongside R3-P1-02, with a genuine 100-point full scan and a comparable repeat. Retain all other R4 scope.

## Business Growth Report: approved geographic and commercial rules (27 December 2026)

Category-based map radius with a kept baseline, and an opening "How Greplio helps you grow" section. Rules: `BUSINESS-PROFILE-ASSESSMENT-STANDARD.md`. Wider-area comparison and re-baselining await the data provider balance.

## Provider cost control (27 December 2026)

Gate before any further bulk measurement: the rules in `TARGET-ARCHITECTURE.md` ("Provider cost control") are in force, the remaining cost is presented and the owner approves. Done on DEV: purchase ledger applied, adaptive 3×3/5×5 measurement, queued mode validated against live ($0.065 spent of $0.10). Open: owner approval of `evidence/adaptive-geography/CLOSURE-ESTIMATE.md` (about $1.65 queued, a cautious estimate); spending stays paused until then. No production deployment.

27 December: the owner approved the adaptive architecture and one DEV run with a $2.00 ceiling. The ten reports were completed for $1.7977 (provider balance $49.9292 to $48.1322). Spending is paused again. Final owner acceptance is open.

## Business Growth Report: development closed (27 December 2026)

By owner decision the report is frozen: `BUSINESS-GROWTH-REPORT-SPECIFICATION.md`. Implementation requirements and open verification: `evidence/report-permanent-closure/README.md`. Next development is the recurring AI Profile Manager (R2 to R5 above), not the audit.

## Continuous Growth Intelligence, package 08 (28 December 2026)

Recurring intelligence for a managed location, part of R4: `PACKAGE-08-CONTINUOUS-GROWTH-INTELLIGENCE.md`.
On DEV, awaiting owner review. Open: owner-approved live renewal test, connected-profile verification.

Operational closure (28 December 2026) is recorded in that file. Awaiting owner acceptance; Package 09
not started. Open: DEV admin verification, a connected profile with a report, and showing that each
module's knowledge changes recommendations.
