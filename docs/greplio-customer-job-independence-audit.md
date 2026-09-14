# Greplio Step24D.1 — Customer-Job Independence + Discoverability Test

CHALLENGING THE CONSOLIDATION THEORY

RESEARCH ONLY. No product code, navigation, schema, feature, AI, provider or
external write was changed for this step.

- HEAD_BEFORE: `944646c16408aa73fd76df25c66d001433ef2b44`
- Branch: `greplio/original-product-evolution`
- Reference tenant: `49d2c5a6-157a-406a-a547-84cc376fd2c8` (5 locations, LIVE)
- Evidence: resource/page classes, models, constants, services, real Chromium
  read-only walk of the disputed pages (visible headings, subheadings, table
  columns and action labels), schedulers, and the Step24D audit itself.
- CURRENT NAVIGATION IS FROZEN. Nothing here changes grouping, order or pages.
  The previously approved grouping edits remain uncommitted working-tree
  changes and were not touched.

---

## 1. Executive verdict

The human challenge is **correct**. Step24D used model identity as a proxy for
customer-job identity, and that proxy is unreliable in Greplio.

- **HYPOTHESIS_VERDICT: SUPPORTED.**
- **CORE_PRINCIPLE_SUPPORTED: YES.** "Group by customer domain, keep separate
  pages for distinct customer jobs, merge only true customer-level duplicates,
  and never use shared database models as IA boundaries" matches what the
  product actually does.

What the evidence actually shows:

- Reviews, Risk Alerts and Reportable Reviews share the `Review` entity but
  present **three different decisions, three different action sets and three
  independent state machines**. Customer-visible copy makes the jobs explicit:
  Reviews = "review and post replies"; Risk Alerts = "prioritize reviews that
  need manager attention / service recovery / compliance review"; Reportable
  Reviews = "reviews that may violate Google policy". The Reviews page itself
  hands off to the other two for blocked reviews.
- `LocationSeoSuggestion` is shared by Google Posts and Suggestions, but the
  row carries **two lifecycles** (suggestion `status` vs `publish_status`) and
  two different decisions (accept/plan/dismiss an opportunity vs compose,
  approve, schedule, publish a post).
- `WeeklyReport` is shared by Your Summary, Monthly Review and HQ Reports —
  three different audiences, horizons and decisions. This alone disproves
  "same model ⇒ merge".
- The **only true customer-level duplicate** found is Overview vs Dashboard.
- The **strongest Step24D merges are actually false-KISS risks**: they reduce
  navigation count while removing a named, sellable capability from the sidebar.

Net effect versus Step24D: most merge recommendations are withdrawn; the audit
keeps the capability, keeps the destination, and at most changes its group.

---

## 2. Hypothesis test — scoring each candidate relationship

Scale: NONE / LOW / MEDIUM / HIGH. MODEL_OVERLAP is reported but is **not**
allowed to dominate the recommendation.

| Relationship | MODEL_OVERLAP | CUSTOMER_JOB_OVERLAP | DECISION_OVERLAP | ACTION_OVERLAP | STATE_MACHINE_OVERLAP | AUDIENCE_OVERLAP | VISIT_INTENT_OVERLAP | Verdict |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Reviews ↔ Risk Alerts | HIGH (Review + child) | LOW | LOW | LOW | NONE | MEDIUM | LOW | Keep separate |
| Reviews ↔ Reportable Reviews | HIGH (Review + child) | LOW | LOW | LOW | NONE | MEDIUM | LOW | Keep separate |
| Risk Alerts ↔ Reportable Reviews | MEDIUM | LOW–MEDIUM | LOW | LOW | NONE | MEDIUM | LOW–MEDIUM | Keep separate |
| Google Posts ↔ Suggestions | HIGH (same table) | MEDIUM | MEDIUM | MEDIUM | LOW (two fields, one row) | HIGH | MEDIUM | Keep, but de-duplicate rows |
| Google Posts ↔ Ideas & Sources | NONE | MEDIUM (content) | LOW | LOW | NONE | MEDIUM | LOW | Keep; move group only |
| Setup & Go-Live ↔ Setup Greplio | LOW (different services) | MEDIUM (setup) | MEDIUM (do vs learn) | LOW | NONE | MEDIUM | MEDIUM | Keep separate |
| Customer Data Sources ↔ Review Sources | NONE | LOW | LOW | LOW | NONE | LOW–MEDIUM | LOW | Keep separate |
| Alerts ↔ Greplio Notifications | LOW (linked models) | MEDIUM | MEDIUM | LOW–MEDIUM | LOW | HIGH | MEDIUM | Keep separate |
| Alerts ↔ Trust & Activity | NONE | LOW | NONE | NONE | NONE | MEDIUM | LOW | Keep separate |
| Dashboard ↔ Overview | MEDIUM | HIGH | HIGH | HIGH (read-only) | N/A | HIGH | HIGH | True duplicate |
| Growth & Issues ↔ Your Summary/Reports | MEDIUM | HIGH (reporting) | HIGH (read-only) | HIGH (no actions) | NONE | MEDIUM | MEDIUM | Move to Reports group |

Read the table this way: wherever MODEL_OVERLAP is HIGH but job/decision/action
overlap is LOW, Step24D's merge was a model-identity error.

---

## 3. Intentional visit test

Every visible destination phrased as "I am going to this page because I want
to ______." A distinct, natural sentence is evidence for a standalone page.

| Page | I want to… | Sentence distinct? |
| --- | --- | --- |
| Dashboard | see whether we are OK and what needs me right now | YES |
| Locations | add, connect and monitor my locations | YES |
| Reviews | read reviews and prepare/approve replies | YES |
| Google Profile Health | see what is missing or wrong on my Google profile | YES |
| Risk Alerts | inspect and triage risky/sensitive reviews | YES |
| Reportable Reviews | see which reviews may violate Google policy and report them | YES |
| Google Posts | draft, schedule and publish Google posts | YES |
| Local Visibility | see where we rank in local search | YES |
| Suggestions | see what Greplio suggests I plan or publish next | YES |
| Ideas & Sources | give Greplio accurate business facts, photos and ideas | YES |
| Growth & Issues | review recurring issues and what changed after actions | YES (but read-only) |
| Review Requests | run a review-invitation campaign | YES |
| QR Review Assets | create printable QR review assets | YES |
| Your Summary | read this week's brief | YES |
| Monthly Review | read this month's value review | YES |
| HQ Reports | read portfolio recurring reports | YES |
| Overview | see a legacy all-in-one analytics wall | Duplicates Dashboard |
| HQ Intelligence | see portfolio priorities across locations | YES |
| Location Groups | group locations and scope access | YES |
| Users | manage who can access the workspace | YES |
| Invitations | manage pending invitations | YES |
| Staff Tasks | work and assign follow-up tasks | YES |
| Staff Schedules | set working hours that gate notifications | YES (thin) |
| Alerts | see what needs attention across the platform | YES |
| Trust & Activity | see what Greplio actually did | YES (audit) |
| Greplio Notifications | see what was sent to me and what is unread | YES (thin) |
| Setup & Go-Live | configure, verify readiness and activate Greplio | YES |
| Customer Data Sources | connect external customer data feeds | YES |
| Review Sources | map review platforms to locations | YES |
| Brand Voice | tell Greplio how to write | YES |
| Autonomy | decide what may run automatically | YES |
| Notification Preferences | choose which alerts reach me and how | YES |
| Advanced Monitoring | check whether monitoring is healthy | YES |
| Plan And Usage | see my plan, capabilities and usage | YES |
| Subscriptions | manage my subscription | YES |
| Payments | see payment/invoice history | YES |
| Orders | see one-time purchases | YES |
| Setup Greplio | be guided through setup step by step | YES |
| How Greplio Works | read the product guide | YES |
| Explore the demo | see Greplio on a sample business | YES |

Only Overview fails this test: it produces the same sentence as Dashboard.

---

## 4. Reputation deep test (highest priority)

### Reviews

- CUSTOMER_JOB: read customer feedback and prepare/approve/post replies.
- INTENTIONAL_VISIT_REASON: "Which reviews need replies?"
- PRIMARY_DECISION: should/how should we respond?
- PRIMARY_ACTIONS (customer-visible): Review reply, Edit suggested reply, Copy
  suggested reply, Generate Suggested Replies, Analyze Selected Reviews, plus
  contextual hand-offs.
- PRIMARY_STATE_MACHINE: reply lifecycle — Ready to publish / Needs reply /
  Blocked / Published / Not needed.
- DATA_ENTITY: `Review` (+ reply drafts).
- FREQUENCY: daily.
- ROLE/AUDIENCE: owner, manager, location staff.
- VALUE_PROPOSITION: human-approved replies to real customer feedback.
- DISCOVERABILITY_IF_MERGED: not applicable (canonical).

### Risk Alerts

- CUSTOMER_JOB: triage reviews that may need manager attention, service
  recovery or compliance review.
- INTENTIONAL_VISIT_REASON: "Which reviews are risky and how should we handle
  them?"
- PRIMARY_DECISION: is this risky/sensitive, and what handling is appropriate?
- PRIMARY_ACTIONS (customer-visible): View triage details, Mark Resolved,
  Dismiss, Reopen, Open Original Review; bulk resolve/reopen/dismiss.
- PRIMARY_STATE_MACHINE: `ReviewRiskAlertStatus` — open / acknowledged /
  resolved / dismissed, with `detected_at` / `resolved_at`, severity
  (low/medium/high/critical) and AI triage.
- DATA_ENTITY: `ReviewRiskAlert` (child of Review; one row per review, ranked by
  biggest risk).
- FREQUENCY: daily/weekly.
- ROLE/AUDIENCE: manager/owner.
- VALUE_PROPOSITION: "Greplio identifies risky reviews and tells you what to
  do."
- DISCOVERABILITY_IF_MERGED: WORSE — "Risk Alerts" is a named capability;
  as a tab it becomes a filter.

### Reportable Reviews

- CUSTOMER_JOB: identify reviews that may violate Google policy and handle
  reporting.
- INTENTIONAL_VISIT_REASON: "Which reviews may be reportable?"
- PRIMARY_DECISION: does this violate policy, and should we report it?
- PRIMARY_ACTIONS (customer-visible): Check reportability, Re-check with current
  Google categories, Refresh Google policy cache, Copy Report Note, Mark
  reported manually, Update report status, Mark not reportable, Export CSV.
- PRIMARY_STATE_MACHINE: `ReviewReportabilityStatus` (not_checked /
  likely_reportable / possibly_reportable / insufficient_evidence /
  unlikely_reportable / not_reportable / needs_human_review) **plus**
  `ReviewReportStatus` (not_reported / reported_manually / rejected_by_google /
  appealed / removed / no_action) with `manually_reported_at`.
- DATA_ENTITY: `ReviewReportabilityAnalysis` (child of Review).
- FREQUENCY: weekly/rare.
- ROLE/AUDIENCE: owner/compliance-minded manager.
- VALUE_PROPOSITION: "Greplio detects reviews that may violate Google policy."
- DISCOVERABILITY_IF_MERGED: WORSE — this is a distinct policy/compliance
  capability and a different Google-reporting workflow.

### Decisive evidence

The Reviews page's own code describes the hand-off: its primary action for a
blocked review is `reviewIssueAction()`, commented "ONE obvious primary action
for blocked reviews: hand off to the dedicated risk/reportability workflow
instead of publishing." The product already treats these as separate
destinations.

Customer-visible columns differ materially: Reviews shows
Location/Source/Rating/Review/Suggested Reply/Received; Risk Alerts shows
Triage summary/Priority/Risk type/Why it matters/Manager action/Status;
Reportable Reviews shows Recommendation/Google category/Why/Chance/Tracking.
None of those decision columns exist on the Reviews table.

**REPUTATION_VERDICT: A — KEEP_ALL_THREE_STANDALONE.**
`SHOULD_REVIEWS_RISK_REPORTABILITY_REMAIN_SEPARATE: YES.`

Consolidation would reduce three names to one and lose: the risk triage
decision surface, the policy-reporting workflow, and a sellable capability
name. That is a false-KISS trade.

Note: the existing cross-links (Reviews → Risk Alerts / Reportability) are
already good IA and should stay.

---

## 5. Realistic customer scenario (Section 12)

250 new reviews, 14 low-star, 5 risky, 3 policy-violating, 87 needing replies:

| Question | Where the customer goes | Why |
| --- | --- | --- |
| Reply to routine reviews | **Reviews** | reply queue + suggested replies |
| Investigate risky situations | **Risk Alerts** | triage, severity, manager action |
| Handle Google-policy reporting | **Reportable Reviews** | policy category, report chance, report status |

Three clearly named sibling destinations under Reputation produce a simpler
mental model than one giant Reviews workspace with hidden tabs, because the
three decisions are different and the counts differ by orders of magnitude
(87 vs 5 vs 3).

---

## 6. The $999 demo test (Section 13)

Version A — "Reviews handles everything; risk and policy are tabs" — describes
implementation.

Version B — "Greplio manages your reviews, flags risky reviews for triage, and
separately detects reviews that may violate Google policy" — describes three
capabilities the customer can name.

Judged on capability truth, not theatrics: Version B is a more accurate
description of the product that exists today, and the separate pages are what
make it true in the UI.

---

## 7. Growth deep test (Section 14)

| Page | CUSTOMER_JOB | INTENTIONAL_VISIT | PRIMARY_DECISION | PRIMARY_ACTION | UNIQUE_VALUE | SAME_MODEL_WITH_OTHER_PAGE | SAME_MODEL_MEANS_SAME_JOB |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Google Posts | draft/schedule/publish posts | "manage my posts" | approve/schedule/publish | Schedule, Archive, generate text/image | production + publish pipeline | YES (with Suggestions) | NO |
| Local Visibility | local search positions | "where do we rank" | read/act on position | read sampled positions | real sampled positions | NO | — |
| Suggestions | what to improve/publish next | "what does Greplio suggest" | accept/plan/dismiss | Copy Google post, Mark Planned/Completed, Dismiss, Regenerate | cross-domain opportunity center | YES (with Posts) | NO |
| Ideas & Sources | supply business facts/photos/ideas | "add what Greplio can use" | keep source material accurate | Add idea or source, Mark used, Archive | manual source/asset management | NO | — |
| Growth & Issues | recurring issues + outcomes | "how are we trending" | none (read-only) | none | longitudinal outcome history | NO | — |

GROWTH_VERDICT: the group is a coherent toolkit of distinct jobs, with one
caveat — Suggestions and Google Posts read the same rows and should not present
two identical publishable queues (row-level de-duplication, not page
deletion).

---

## 8. Suggestions specifically (Section 15)

- It **is** a genuine opportunity center: subheading "Useful content ideas
  Greplio found for what you can publish next", with cross-domain rows
  (`profile_optimization`, `photo`, post-type content).
- It contains opportunities beyond posts (profile and photo recommendations).
- A customer can and does intentionally think "what does Greplio suggest I
  improve?"
- Its decision is accept/plan/complete/dismiss; Google Posts' decision is
  approve/schedule/publish.

SUGGESTIONS_VERDICT: **KEEP_STANDALONE_WEAK.** Do not demote it to a Google
Posts filter; that would replace "opportunity center" with "post queue". The
real defect to fix later is row duplication: post-type rows appear in both
Suggestions and Google Posts with two different status fields.

---

## 9. Ideas & Sources (Section 16)

- Subheading: "Give Greplio accurate business information, photos and ideas it
  can use to prepare Google content."
- Actions: Add idea or source, Mark used, Archive; fields include type, source
  URL, photos, active window, priority.
- It is manual and intentional (not fully automatic infrastructure), so a
  marketing/location manager can legitimately want to visit it.
- But it is a supporting configuration surface, not a daily workflow.

IDEAS_AND_SOURCES_VERDICT: **MOVE_GROUP_ONLY** (Settings/source configuration)
or keep as a weak standalone. It should not be deleted; it should stop
competing with Google Posts as a peer growth workflow.

---

## 10. Growth & Issues (Section 17)

Deeper pass:

- Records: `BusinessIssue` + `GreplioOutcomeIntelligenceService` outcome
  history + `GrowthAndIssuesSummaryService` (growth signals, recurring issues,
  prepared actions, review-growth operating loop).
- Actions: **none**. The Blade page renders no buttons or links — it is
  entirely read-only.
- Overlap: its "what changed after" content overlaps Your Summary / Reports;
  its review-growth operating loop overlaps Review Requests evidence; its
  findings overlap Alerts and Staff Tasks.
- Intentional visit: yes, but as a report ("how are we trending?").

GROWTH_AND_ISSUES_VERDICT: **MOVE_GROUP_ONLY → Reports.** It is a read-only
outcome report, not a Growth workflow; it has unique longitudinal data so it
should keep its page, but it does not belong beside the creation tools.

---

## 11. Activity deep test (Section 18)

| Page | Customer question | Actions | State |
| --- | --- | --- | --- |
| Alerts | What needs attention? | acknowledge / resolve / reopen / dismiss / viewReview | `GreplioAlertStatus` |
| Greplio Notifications | What was sent to me and what is unread? | mark read/unread, dismiss, retry, openRelated | delivery + read state |
| Trust & Activity | What did Greplio actually do? | none (read-only audit) | `GreplioTrustRecord` |

Evidence: `GreplioAlertService` creates `GreplioAlert` rows (types include
`risky_review`, `unanswered_review`, `review_sync_failed`, profile issues, task
overdue, reports); `AlertNotificationDispatcherService` then creates
`AlertNotificationDelivery` rows per channel (email/SMS/Slack/Teams/in-app).
So notifications are the delivery/read layer of alerts — but the customer
questions are genuinely different.

ACTIVITY_VERDICT: keep three separate destinations. Alerts and Greplio
Notifications are distinct questions; Trust & Activity is audit history.
Greplio Notifications is the weakest of the three and may eventually be
presented more compactly, but merging it into Alerts would mix "resolve the
finding" with "manage my read state".

---

## 12. Setup deep test (Section 19)

| Aspect | Setup & Go-Live | Setup Greplio |
| --- | --- | --- |
| Job | configure, verify readiness, activate | teach me how to set up |
| Service | `GreplioGoLiveReadinessService`, activation, bulk import, profile apply | `GreplioOnboardingChecklistService`, `LocationOnboardingProgressService` |
| Nature | functional console with real writes | role-aware 8-step guide with links |
| Decision | is this location ready to activate? | what is my next setup step? |

A customer can naturally distinguish "Configure/activate Greplio" from "Teach
me how to set up Greplio", and they already live in different groups (Settings
vs Help). That split is coherent.

SETUP_VERDICT: **NO_LONGER_RECOMMEND merging.** Keep both; Setup Greplio is an
instructional Help surface. If duplication is later a problem, link from Help
to Settings rather than embedding a large guide into the functional console.

---

## 13. Connections deep test (Section 20)

| Aspect | Customer Data Sources | Review Sources |
| --- | --- | --- |
| Job | ingest external customer/event data feeds | declare which review platforms map to which location |
| Model fields | source_type, external location mapping, events received/accepted/invalid/unresolved, recipients created, ingestion timestamps | location, source, external_location_id, external_url, matching state, last sync |
| Lifecycle | feed connection + ingestion counters | platform mapping + sync state |
| Audience | technical/operator | owner/manager (multi-source) |

These are different jobs with different models, fields and lifecycles.
Technical thinness alone is not a merge reason.

CONNECTIONS_VERDICT: **KEEP separate** (Review Sources may MOVE_GROUP_ONLY into
a Connections sub-heading, but the pages stay).

---

## 14. Overview challenge (Section 21)

OVERVIEW_UNIQUE_SECTIONS:

1. Setup stepper + primary onboarding CTA (`GreplioOnboardingChecklistService`).
2. KPI cards via `GreplioDashboardMetricsService`, including QR scans and
   review-request counters.
3. Action queue + recent activity.
4. At-risk location scorecards (`LocationScorecardService`, top 3).
5. Reviews-over-time chart, location performance table, rating distribution.
6. Top locations by QR scans; top locations by review requests.
7. Alert severity split; SEO opportunity summary.
8. Latest Google profile data table; data-source legend.
9. Arbitrary date-range + location filter across all of the above.

AVAILABLE_ELSEWHERE:

- Setup progress → Dashboard widget + Setup Greplio checklist.
- KPIs, action queue, recent reviews → Dashboard.
- Location performance + rating/trend analytics → Dashboard (which also has a
  rolling period selector via `GreplioAllLocationsWidget` and
  `LocationPerformanceTableWidget`).
- Portfolio comparison → HQ Intelligence; at-risk scorecards → Dashboard/HQ.
- Profile data table → Advanced Monitoring / Profile Health.
- SEO opportunities → Suggestions / Profile Health.

NOT_AVAILABLE_ELSEWHERE (as of today):

- Top locations by QR scans (Overview only).
- Top locations by review requests (Overview only).
- Alert severity split chart (Overview only).
- Free-form calendar date range (Dashboard uses rolling periods).
- The data-source legend.

OVERVIEW_VERDICT: **DEPRECATE_STRONG, conditional on migrating the five unique
fragments above.** Overview remains the one true customer-level duplicate
(same job as Dashboard), with an H1 that literally reads "Dashboard". It has no
unique action and no persisted artifact. Do not deprecate blind: move the five
unique widgets (three rankings/charts + date filter + legend) first, then keep
a redirect.

---

## 15. Staff Schedules challenge (Section 22)

Current implementation only:

- Model/table: `StaffWorkingSchedule` / `staff_working_schedules`.
- Single consumer: `AlertNotificationDispatcherService` reads it per
  tenant+user and returns "no restriction" when missing or disabled — i.e. it
  gates notification quiet hours.
- No current product logic uses schedules for task assignment, staff
  availability, escalation or coverage.

STAFF_SCHEDULES_VERDICT: Step24D's **MOVE_GROUP_ONLY under Notification
Preferences is stronger**, not weaker. It stays a real configuration page, but
it is not a Team workflow.

---

## 16. Same-model false positives (Section 23)

SAME_MODEL_DISTINCT_JOB_EXAMPLES:

1. `WeeklyReport` — Your Summary (weekly owner brief), Monthly Review
   (`period_type = monthly` value artifact), HQ Reports (portfolio recurring
   report). Three audiences, horizons and decisions, one table.
2. `LocationSeoSuggestion` — Google Posts (publish workflow,
   `whereIn(POST_TYPES)`) vs Suggestions (opportunity triage, all non-event
   types). One table, two decisions, two status fields
   (`status` vs `publish_status`).
3. `Review` — Reviews (reply lifecycle) vs Risk Alerts
   (`ReviewRiskAlert` lifecycle) vs Reportable Reviews
   (`ReviewReportabilityAnalysis` lifecycle).
4. `Tenant`/`Location` — Dashboard, Locations, HQ Intelligence, Location
   Groups: same entities, four different jobs.

Conclusion: in Greplio, **same model ⇒ merge is an unreliable heuristic.**

---

## 17. Different-model same-job examples (Section 24)

DIFFERENT_MODEL_SAME_JOB_EXAMPLES:

1. `Review` + `ReviewReplyDraft` + `ReviewReplyApproval` — one reply-approval
   job split across three models; the hidden Reply Approvals resource is
   contextual to Reviews, proving the model boundary is not the IA boundary.
2. `GreplioAlert` + `AlertNotificationDelivery` — one "something happened"
   event materialized as a finding and as channel deliveries; two models,
   layered surfaces.
3. `ReviewRequestCampaign` + `ReviewRequestRecipient` + `ReviewRequestTemplate`
   + `ReviewRequestSendingSetting` — one campaign job across four models, with
   three hidden contextual resources.
4. `ReviewRiskAlert` + `GreplioAlert` — a risk finding creates both a
   triage-workspace row and a platform alert, i.e. one event, two models.

Conclusion: model identity is **not** the correct IA boundary in either
direction.

---

## 18. Page scorecard (1–5, judgment not mechanical sums)

| Page | Distinct job | Distinct decision | Distinct actions | Discoverability value | Product-value visibility | Navigation cost | Recommendation |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Dashboard | 5 | 4 | 4 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Locations | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Reviews | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Google Profile Health | 5 | 4 | 3 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Risk Alerts | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Reportable Reviews | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Google Posts | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Local Visibility | 5 | 3 | 2 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Suggestions | 4 | 4 | 4 | 4 | 4 | LOW | KEEP_STANDALONE_WEAK |
| Ideas & Sources | 3 | 3 | 3 | 3 | 2 | LOW | MOVE_GROUP_ONLY |
| Growth & Issues | 3 | 2 | 1 | 3 | 3 | LOW | MOVE_GROUP_ONLY (Reports) |
| Review Requests | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| QR Review Assets | 4 | 3 | 4 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Your Summary | 4 | 3 | 1 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Monthly Review | 5 | 3 | 2 | 4 | 5 | LOW | KEEP_STANDALONE_STRONG |
| HQ Reports | 4 | 3 | 2 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Overview | 1 | 1 | 1 | 1 | 2 | HIGH | DEPRECATE_STRONG |
| HQ Intelligence | 5 | 4 | 2 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Location Groups | 4 | 4 | 4 | 3 | 3 | LOW | KEEP_STANDALONE_STRONG |
| Users | 4 | 3 | 3 | 4 | 3 | LOW | KEEP_STANDALONE_STRONG |
| Invitations | 3 | 3 | 2 | 3 | 2 | LOW | KEEP_STANDALONE_STRONG |
| Staff Tasks | 5 | 5 | 5 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Staff Schedules | 2 | 2 | 2 | 2 | 1 | LOW | MOVE_GROUP_ONLY |
| Alerts | 5 | 5 | 5 | 5 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Trust & Activity | 4 | 1 | 1 | 2 | 2 | LOW | MOVE_GROUP_ONLY (advanced/history) |
| Greplio Notifications | 3 | 3 | 3 | 2 | 2 | LOW | KEEP_STANDALONE_WEAK |
| Setup & Go-Live | 5 | 5 | 5 | 5 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Customer Data Sources | 4 | 3 | 3 | 2 | 2 | LOW | KEEP_STANDALONE_WEAK |
| Review Sources | 3 | 3 | 3 | 2 | 2 | LOW | KEEP_STANDALONE_WEAK |
| Brand Voice | 4 | 4 | 3 | 3 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Autonomy | 4 | 5 | 4 | 3 | 5 | LOW | KEEP_STANDALONE_STRONG |
| Notification Preferences | 4 | 4 | 4 | 3 | 3 | LOW | KEEP_STANDALONE_STRONG |
| Advanced Monitoring | 3 | 2 | 1 | 2 | 2 | LOW | KEEP_STANDALONE_WEAK |
| Plan And Usage | 4 | 4 | 3 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Subscriptions | 3 | 3 | 3 | 3 | 2 | LOW | KEEP_STANDALONE_STRONG |
| Payments | 3 | 2 | 2 | 3 | 2 | LOW | KEEP_STANDALONE_STRONG |
| Orders | 2 | 1 | 1 | 2 | 1 | LOW | KEEP_STANDALONE_STRONG |
| Setup Greplio | 4 | 4 | 2 | 4 | 4 | LOW | KEEP_STANDALONE_WEAK |
| How Greplio Works | 4 | 1 | 1 | 4 | 4 | LOW | KEEP_STANDALONE_STRONG |
| Explore the demo | 4 | 2 | 2 | 3 | 4 | LOW | KEEP_STANDALONE_STRONG |

---

## 19. False-simplicity (false-KISS) risks

| Proposed consolidation | Why it is false KISS | FALSE_KISS_RISK |
| --- | --- | --- |
| Risk Alerts → Reviews tab | Removes a named triage capability and its decision columns/actions; adds tabs to the heaviest page | HIGH |
| Reportable Reviews → Reviews tab | Removes the only Google-policy reporting surface from the sidebar | HIGH |
| Setup Greplio → embedded in Setup & Go-Live | Mixes "do" and "learn"; buries a role-aware guide inside a functional console | MEDIUM |
| Suggestions → Posts filter | Replaces an opportunity center with a publish queue; profile/photo opportunities lose a home | MEDIUM–HIGH |
| Review Sources → Customer Data Sources | Suggests one job where two exist; hides the review-platform mapping behind a feed-integration page | MEDIUM |
| Greplio Notifications → Alerts tab | Mixes "resolve the finding" with "manage my read state" | MEDIUM |
| Overview → removed outright | Loses QR/request rankings, alert severity split and free date range unless migrated | LOW (if migrated first) |

---

## 20. True customer duplicates

TRUE_CUSTOMER_DUPLICATES:

1. **Overview vs Dashboard** — "why are these two separate pages?" is a fair
   customer question; both are read-only status/analytics walls and Overview's
   H1 is literally "Dashboard".
2. **Row-level duplication between Suggestions and Google Posts** — the same
   `LocationSeoSuggestion` post rows appear in both lists under two status
   fields. This is a duplication to fix at row/query level, not by deleting a
   page.

No other pair passed the "why are these two separate pages?" test.

---

## 21. Current groups as toolkits

| Group | Toolkit assessment | COHERENT_TOOLKIT |
| --- | --- | --- |
| Reputation | Reviews / Profile Health / Risk Alerts / Reportable Reviews = four reply-and-protection tools | YES |
| Growth | Posts (output), Suggestions (opportunities), Ideas & Sources (inputs), Local Visibility (SEO), Growth & Issues (report) | MOSTLY (Growth & Issues is a report) |
| Get More Reviews | campaigns vs assets = two distinct tools with one objective | YES |
| Reports | summary / monthly / HQ / legacy | MOSTLY (Overview is legacy) |
| Portfolio | HQ Intelligence (analysis), Location Groups (config) | YES |
| Team | access (Users/Invitations), execution (Staff Tasks), notification quiet hours (Schedules) | MOSTLY (Schedules is config) |
| Activity | findings (Alerts), deliveries (Notifications), audit (Trust & Activity) | MOSTLY |
| Settings | setup, sources, writing, autonomy, notifications, diagnostics | MOSTLY (Review Sources is its own job) |
| Billing | four standard SaaSykit account surfaces | YES |
| Help | guide, docs, demo = three audiences | YES |

The regrouping already solved most of the historic confusion. Six of ten groups
are coherent toolkits as-is.

---

## 22. Revised consolidation list

ORIGINAL_STEP24D_CONSOLIDATIONS:

1. Risk Alerts → Reviews tabs/filters
2. Reportable Reviews → Reviews tabs/filters
3. Overview → deprecate
4. Setup Greplio → Setup & Go-Live embedded guide
5. Suggestions → Google Posts + Google Profile Health
6. Review Sources → Connections (Customer Data Sources)
7. Greplio Notifications → Alerts Deliveries tab
8. Ideas & Sources → contextual under Google Posts
9. Staff Schedules → Notification Preferences
10. Trust & Activity → advanced/history

STILL_RECOMMEND:

1. **Overview → deprecate** (after migrating QR ranking, review-request
   ranking, alert severity split, free date range, data-source legend).
2. **Staff Schedules → Settings/Notification Preferences section** (unchanged;
   implementation is notification-only).
3. **Trust & Activity → advanced/history** (read-only audit; keep page).
4. **Ideas & Sources → Settings/source configuration (MOVE_GROUP_ONLY)** —
   keep the page, stop presenting it as a peer growth workflow.

NO_LONGER_RECOMMEND:

1. Risk Alerts → Reviews (distinct decision, actions and state machine).
2. Reportable Reviews → Reviews (distinct policy-reporting job).
3. Suggestions → Google Posts/Profile Health (distinct opportunity-triage job).
4. Review Sources → Customer Data Sources (distinct job; MOVE_GROUP_ONLY at most).
5. Greplio Notifications → Alerts (distinct question; weakest page, but not a
   duplicate).
6. Setup Greplio → Setup & Go-Live (instructional Help vs functional Settings
   is a valid split).

UNCERTAIN / FOLLOW-UP:

1. Suggestions vs Google Posts row duplication — needs a query/UX decision
   (which page owns post-type rows) rather than a page merge.
2. Growth & Issues home — MOVE_GROUP_ONLY to Reports is recommended; the exact
   placement of its review-growth loop fragment needs a follow-up pass.

What changed the recommendations: customer-job, decision, action and state
machine evidence. Model overlap stayed HIGH in the withdrawn cases and was
explicitly outweighed by LOW job/decision overlap.

---

## 23. Final product principle

PRINCIPLE:

"Group by customer domain. Keep separate pages when they represent distinct
customer jobs. Merge only true customer-level duplicates. Do not use shared
database models as IA boundaries."

VERDICT: **SUPPORTED.**

Evidence:

- Reputation is a coherent four-tool toolkit whose tools share entities but not
  decisions, actions or state machines.
- WeeklyReport and LocationSeoSuggestion prove one model can serve several
  distinct jobs, so the model is not the boundary.
- Review/Risk/Reportability and Alert/Notification prove one event can serve
  several layers, so the model is not the boundary in either direction.
- The only true customer-level duplicate (Overview) was found by asking the
  customer question, not by comparing schemas.

CAVEAT: the principle does not excuse unbounded navigation. The toolkit model
works because each group is a small, named domain (2–7 related tools) and
because true duplicates (Overview) are removed.

---

## 24. Safety

CURRENT_NAVIGATION_CHANGED: NO
PRODUCT_CODE_CHANGED: NO
NAVIGATION_CHANGED: NO
DATABASE_SCHEMA_CHANGED: NO
NEW_FEATURES: 0
AI_CALLS: 0
PROVIDER_CALLS: 0
EXTERNAL_WRITES: 0
MIGRATIONS_RUN: 0

NEXT: STOP. HUMAN DECISION REQUIRED.
