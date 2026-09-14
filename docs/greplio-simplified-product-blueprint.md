# Greplio Step24G — Simplified Product Flow + Migration Blueprint

RESEARCH / PRODUCT DESIGN ONLY. No product code, navigation, schema, feature,
AI, provider or external write was changed.

- HEAD_BEFORE: `de21da97f77d9a7133466d78c038e2e62295582e`
- Branch: `greplio/original-product-evolution`
- Reference tenant: `49d2c5a6-157a-406a-a547-84cc376fd2c8` (5 locations, LIVE)
- Evidence: the current 40-destination sidebar, resource/page classes, models,
  services, constants, commands, schedulers, `LocationUserAssignment`,
  `WeeklyReport` infrastructure, and the four prior audits (Step24B, 24D,
  24D.1, 24F).
- The proposed navigation below is a HYPOTHESIS to be approved or rejected. It
  is **not** implemented here.

---

## 1. EXECUTIVE VERDICT

The product is capable but over-destinated. The problem is not the number 40;
it is that **many destinations are surfaces of the same job** while a few real
jobs have no dedicated home.

The proposed hypothesis is **directionally right but incomplete and, in three
places, wrong**:

1. **Wrong:** it removes the Activity group while giving Alerts, Greplio
   Notifications and Trust & Activity no stated home. Step24D.1 proved those are
   distinct customer jobs. They must be explicitly relocated, not dropped.
2. **Wrong:** it collapses Settings unevenly while keeping `Brand Voice` and
   `Autonomy` implicitly separate. Field-count evidence (Brand Voice ≈21
   controls, Autonomy ≈12 controls, different safety semantics) argues for
   keeping them distinct.
3. **Incomplete:** it does not say what happens to `HQ Intelligence`,
   `Location Groups`, `Staff Schedules`, `Ideas & Sources`, `Growth & Issues`
   or `Overview`. Each needs an explicit target.

Everything else in the hypothesis is supported. A 26-destination product
(down from 40) preserving every capability is achievable with **exactly one
deprecation (Overview)** and no feature loss.

---

## 2. CURRENT PROBLEM

- 40 visible destinations across 10 groups for ~10 real customer jobs.
- Four report products (Your Summary, Monthly Review, HQ Reports, Overview)
  plus Growth & Issues fragments answering "what happened / what did we get".
- Two billing-shaped surfaces (Plan And Usage wrapper + three SaaSykit tables)
  plus three Help pages.
- Supporting/configuration surfaces promoted to peer destinations
  (Ideas & Sources, Customer Data Sources, Review Sources, Advanced Monitoring,
  Trust & Activity).
- One legacy duplicate (Overview) whose H1 previously read "Dashboard".
- Alerts / Greplio Notifications / Trust & Activity are three different
  questions but read as one "activity" clutter.

What is NOT the problem: Reviews vs Risk Alerts vs Reportable Reviews. Those
are distinct jobs (Step24D.1) and stay.

---

## 3. DESIGN PRINCIPLES

1. Group by customer job, never by model, table or service.
2. A destination earns its place when a customer can say "I am going to X to
   do Y".
3. One destination may own many underlying models (Members owns users +
   invitations; Reports owns four report artifacts).
4. Configuration and history live one level down, inside the job they serve.
5. Nothing is deleted without a discoverability contract and a route plan.
6. Keep honest capability names; do not rename for navigation count.
7. No new reporting engine, no LMS, no second notification system, no
   duplicate billing or identity subsystem.

---

## 4. FINAL CUSTOMER JOURNEY

CONNECT → ASSIGN → GET REVIEW-READY → MONITOR → PREPARE / ACT → GROW →
NOTIFY → PROVE VALUE → REPEAT.

| Stage | What the user does | What Greplio does automatically | What needs approval | Owning destination |
| --- | --- | --- | --- | --- |
| 1 Connect | Add location from Google | Creates location + identity, starts profile/review sync | — | Locations |
| 2 Assign | Assign a responsible person | Routes alerts/tasks/reports by assignment flags | — | Members + Location |
| 3 Review-ready | Create a QR asset | Generates QR/PDF, tracks scans | — | Get More Reviews |
| 4 Monitor | — | Review sync, risk analysis, reportability, profile health, visibility | — | Dashboard + Reputation |
| 5 Prepare/act | Approve a reply | Drafts replies, prepares posts and profile fixes | reply publish, post publish | Reviews / Google Posts |
| 6 Grow | Approve a campaign | Prepares campaign + audience | campaign send | Get More Reviews |
| 7 Notify | — | Alert routing + delivery + reminders + overdue escalation | external channels per preferences | Alerts / Notifications |
| 8 Prove | Read a report | Generates daily/weekly/monthly/portfolio artifacts | — | Reports |
| 9 Repeat | Handle exceptions | Idempotent loops, quiet-hours aware | — | Dashboard "needs you" |

---

## 5. PROPOSED FINAL NAVIGATION (26 destinations)

```
Dashboard
Locations

REPUTATION
  Reviews
  Risk Alerts
  Reportable Reviews
  Google Profile Health

GROWTH
  Google Posts
  Local Visibility
  Suggestions

GET MORE REVIEWS
  QR Review Assets
  Review Requests

REPORTS
  Reports
  HQ Intelligence            (multi-location only)

TEAM
  Members                    (Users + Invitations)
  Staff Tasks
  Staff Schedules

ACTIVITY
  Alerts
  Greplio Notifications

SETTINGS
  Setup & Go-Live
  Integrations               (Customer Data Sources + Review Sources)
  Brand Voice
  Autonomy
  Notifications              (Notification Preferences)
  System Health              (Advanced Monitoring + Trust & Activity)

ACCOUNT
  Plan & Billing             (wraps SaaSykit plan/subscriptions/payments/orders)

HELP
  Help & Setup               (Setup Greplio + How Greplio Works + Explore the demo)
```

Changes vs the human hypothesis: **Activity is retained** (Alerts +
Greplio Notifications); **HQ Intelligence is retained** under Reports;
**Brand Voice and Autonomy stay separate**; Trust & Activity moves under
System Health; Location Groups becomes contextual inside Locations.

---

## 6. CURRENT → TARGET MIGRATION MATRIX

Legend: ACTION ∈ KEEP / MERGE / EMBED / MOVE / REDIRECT / DEPRECATE.

| CURRENT_PAGE | CURRENT_ROUTE | CURRENT_GROUP | CUSTOMER_JOB | TARGET_DESTINATION | ACTION | FUNCTIONALITY_TO_PRESERVE | UNIQUE_ACTIONS_TO_PRESERVE | UNIQUE_HISTORY_TO_PRESERVE | DISCOVERABILITY_PLAN | ROUTE_COMPATIBILITY_PLAN | MIGRATION_RISK | CUSTOMER_VALUE_RISK |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Dashboard | `/dashboard/{t}` | — | Are we OK / what needs me | Dashboard | KEEP | KPIs, charts, attention, location table | deep links, needs-you | — | — | unchanged | LOW | LOW |
| Locations | `/locations` | — | Manage the estate | Locations | KEEP | list, add/connect, per-location detail | add from Google, connect Google, assignments | sync history (System Health) | Location Groups contextual tab | unchanged | LOW | LOW |
| Reviews | `/reviews` | Reputation | Respond to reviews | Reviews | KEEP | manager, drafts, approvals, table | reply, generate, publish, hand-off | reply events | — | unchanged | LOW | LOW |
| Risk Alerts | `/review-risk-alerts` | Reputation | Triage risky reviews | Risk Alerts | KEEP | triage, severity, resolve/dismiss | mark resolved, reopen, dismiss | alert history | — | unchanged | LOW | LOW |
| Reportable Reviews | `/review-reportability-analyses` | Reputation | Policy reporting | Reportable Reviews | KEEP | analysis, report status, export | mark reported, update status, copy note | analyses + events | — | unchanged | LOW | LOW |
| Google Profile Health | `/google-profile-health` | Reputation | Profile gaps | Google Profile Health | KEEP | findings + recommended actions | read/act on finding | snapshots | — | unchanged | LOW | LOW |
| Google Posts | `/google-posts` | Growth | Create/publish posts | Google Posts | KEEP | post manager, copy/image, publish, reconcile | schedule, archive, check status | publish history | — | unchanged | LOW | LOW |
| Local Visibility | `/local-visibility` | Growth | Local ranking | Local Visibility | KEEP | sampled positions, weekly scan | read positions | visibility history | — | unchanged | LOW | LOW |
| Suggestions | `/location-seo-suggestions` | Growth | What to do next | Suggestions | KEEP | opportunity queue | plan/complete/dismiss, prepare post | suggestion history | — | unchanged | MEDIUM | LOW |
| Ideas & Sources | `/location-content-ideas` | Growth | Feed content inputs | Google Posts → Sources | EMBED | source records, photos, windows | add/edit/archive/mark used | — | Linked from the Google Posts source panel | keep route | LOW | LOW |
| Growth & Issues | `/growth-and-issues` | Growth | Issues + outcomes | Reports → Outcomes | EMBED | growth signals, issues, outcomes | read-only (no actions today) | longitudinal outcomes | Linked from Reports | keep route | MEDIUM | MEDIUM |
| Review Requests | `/review-request-campaigns` | Get More Reviews | Run campaigns | Review Requests | KEEP | campaign workflow + readiness | create, import, send, export | campaign history | — | unchanged | LOW | LOW |
| QR Review Assets | `/review-request-assets` | Get More Reviews | Printable assets | QR Review Assets | KEEP | asset library + scans | create, download, track | scan events | — | unchanged | LOW | LOW |
| Your Summary | `/customer-summary` | Reports | Weekly brief | Reports → Latest/Weekly | MERGE | weekly facts + brief | read, open monthly | weekly briefs | Reports default view; dashboard + email links | redirect → Reports | MEDIUM | LOW |
| Monthly Review | `/monthly-value-reviews` | Reports | Monthly value artifact | Reports → Monthly | MERGE | monthly value review | read, open | monthly artifacts | Reports Monthly tab + history | redirect → Reports | MEDIUM | LOW |
| HQ Reports | `/weekly-reports` | Reports | Portfolio report artifact | Reports → Portfolio | MERGE | generate daily/weekly/monthly/custom + scopes | generate HQ report | HQ history | Reports Portfolio tab + generate action | redirect → Reports | MEDIUM | LOW |
| Overview | `/overview` | Reports | Legacy analytics wall | Dashboard (3 fragments) | DEPRECATE | 5 unique fragments reviewed | none | none | migrate 3 fragments first | redirect → Dashboard | MEDIUM | LOW |
| HQ Intelligence | `/hq-intelligence` | Portfolio | Portfolio analysis | Reports → HQ Intelligence | MOVE | priorities, org issues, benchmarks | read, drill to location | — | Reports group; still >1-location gated | unchanged | LOW | LOW |
| Location Groups | `/location-groups` | Portfolio | Group + scope access | Locations → Groups | MOVE | group CRUD + access scoping | create group, assign users | — | Locations tab; linked from Members | keep route (hidden) | MEDIUM | LOW |
| Users | `/users` | Team | Who has access | Members | MERGE | roles, permissions, location access | invite, edit access, receives flags | tenant_user history | Members default tab | redirect → Members | MEDIUM | MEDIUM |
| Invitations | `/invitations` | Team | Pending invites | Members → Invitations | MERGE | invitation lifecycle + pending assignment | invite, resend, revoke | invitation history | Members tab + count badge | redirect → Members | MEDIUM | MEDIUM |
| Staff Tasks | `/reputation-tasks` | Team | Execute follow-up | Staff Tasks | KEEP | task table + escalation | create, assign, complete | task history | — | unchanged | LOW | LOW |
| Staff Schedules | `/staff-working-schedules` | Team | Working hours | Staff Schedules | KEEP | working hours + notification gating | add/edit schedule | — | Cross-link from Notifications | unchanged | LOW | LOW |
| Alerts | `/greplio-alerts` | Activity | What needs attention | Alerts | KEEP | alert inbox | acknowledge/resolve/dismiss | alert history | — | unchanged | LOW | LOW |
| Trust & Activity | `/trust-activity` | Activity | What did Greplio do | System Health → History | MOVE | audit lifecycle records | read-only | full audit history | System Health tab; linked from Reports | unchanged | LOW | LOW |
| Greplio Notifications | `/alert-notification-deliveries` | Activity | What was sent / unread | Greplio Notifications | KEEP | inbox + delivery log | mark read/unread/dismiss/retry | delivery history | Also linked from the topbar inbox | unchanged | LOW | LOW |
| Setup & Go-Live | `/setup-go-live` | Settings | Activate the portfolio | Setup & Go-Live | KEEP | readiness, import, activation | import, apply profile, activate | readiness | — | unchanged | LOW | LOW |
| Customer Data Sources | `/customer-data-connections` | Settings | External data feeds | Integrations | MERGE | connection + ingestion counters | add/revoke connection | ingestion history | Integrations tab | redirect → Integrations | MEDIUM | LOW |
| Review Sources | `/reputation-source-locations` | Settings | Platform mapping | Integrations → Review Sources | MERGE | platform→location mapping | add mapping | sync state | Integrations tab | redirect → Integrations | MEDIUM | LOW |
| Brand Voice | `/brand-voice-settings` | Settings | How Greplio writes | Brand Voice | KEEP | voice config (~21 controls) | edit voice | — | — | unchanged | LOW | LOW |
| Autonomy | `/autonomy-settings` | Settings | What may run alone | Autonomy | KEEP | autonomy modes + limits | set modes (behaviour unchanged) | — | — | unchanged | LOW | LOW |
| Notification Preferences | `/alert-notification-preferences` | Settings | Which alerts reach me | Notifications | KEEP | channels + preferences | enable, test | — | Linked from Staff Schedules + inbox | unchanged | LOW | LOW |
| Advanced Monitoring | `/advanced-monitoring` | Settings | Is monitoring healthy | System Health | MOVE | sync/health diagnostics | read diagnostics | sync history | System Health default tab | unchanged | LOW | LOW |
| Plan And Usage | `/plan-and-usage` | Billing | Plan/usage/upgrade | Plan & Billing | MERGE | plan, capabilities, usage | upgrade | — | Plan & Billing default view | redirect → Plan & Billing | MEDIUM | LOW |
| Subscriptions | `/subscriptions` | Billing | Manage subscription | Plan & Billing → Subscription | MERGE | SaaSykit subscription screens | change/cancel | subscription history | Plan & Billing tab | keep canonical route, link | MEDIUM | MEDIUM |
| Payments | `/transactions` | Billing | Invoice/payment history | Plan & Billing → Payments | MERGE | invoice/payment list | view/download | payments | Plan & Billing tab | keep canonical route, link | MEDIUM | MEDIUM |
| Orders | `/orders` | Billing | One-time purchases | Plan & Billing → Orders | MERGE | order list | view | orders | Plan & Billing tab | keep canonical route, link | LOW | LOW |
| Setup Greplio | `/setup-greplio` | Help | Guided setup | Help & Setup → Setup guide | MERGE | role-aware checklist + links | read, follow links | — | Help & Setup default section | keep route | LOW | LOW |
| How Greplio Works | `/greplio-documentation` | Help | Product guide | Help & Setup → How it works | MERGE | documentation | read | — | Help & Setup section | keep route | LOW | LOW |
| Explore the demo | `/sales-demo` | Help | See a sample business | Help & Setup → Demo | MERGE | demo guards + sample tenant | open demo | — | Help & Setup card | keep route | LOW | LOW |

TOTALS: KEEP 20 · MERGE 14 · EMBED 2 · MOVE 3 · DEPRECATE 1 = 40.

---

## 7. CAPABILITY PRESERVATION LEDGER

| CAPABILITY | CURRENT_HOME | PROPOSED_HOME | AUTOMATED? | HUMAN_ACTION? | VISIBLE? | PRESERVED? | RISK |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Google profile/review import | monitor loop | same | YES | no | System Health | YES | LOW |
| Review reply drafting | Reviews | Reviews | YES (prepare) | approve/publish | YES | YES | LOW |
| Review reply approval | Reviews (contextual) | Reviews | partial | YES | contextual | YES | LOW |
| Review reply publish | Reviews | Reviews | no (human) | YES | YES | YES | LOW |
| Risk detection | monitor loop | Risk Alerts | YES | triage | YES | YES | LOW |
| Reportability analysis | monitor loop | Reportable Reviews | YES | report | YES | YES | LOW |
| Profile health findings | monitor loop | Google Profile Health | YES | act | YES | YES | LOW |
| Google post copy/image | content manager | Google Posts | YES (prepare) | approve/publish | YES | YES | LOW |
| Google post publish + reconcile | scheduler | Google Posts | reconcile YES | publish YES | YES | YES | LOW |
| Local visibility scan | weekly scheduler | Local Visibility | YES | read | YES | YES | LOW |
| Suggestions | daily scheduler | Suggestions | YES | accept/dismiss | YES | YES | MEDIUM |
| Content ideas/sources | manual | Google Posts → Sources | no | YES | contextual | YES | LOW |
| QR generation | QR Assets | QR Assets | no | YES | YES | YES | LOW |
| QR scan tracking | QR Assets | QR Assets | YES | read | YES | YES | LOW |
| Review request campaigns | Review Requests | Review Requests | send pipeline YES | approve/send | YES | YES | LOW |
| Customer data ingestion | Customer Data Sources | Integrations | YES | connect | YES | YES | LOW |
| Multi-source reputation mapping | Review Sources | Integrations | no | YES | YES | YES | MEDIUM |
| Staff tasks + escalation | Staff Tasks | Staff Tasks | reminders YES | YES | YES | YES | LOW |
| Alerts | Alerts | Alerts | YES | triage | YES | YES | LOW |
| Notification delivery/read | Greplio Notifications | Greplio Notifications | YES | read state | YES | YES | LOW |
| Notification preferences | Notification Preferences | Notifications | n/a | YES | YES | YES | LOW |
| Working-hours gating | Staff Schedules | Staff Schedules | YES | configure | YES | YES | LOW |
| Autonomy gates | Autonomy | Autonomy | n/a | YES | YES | YES | LOW |
| Brand voice | Brand Voice | Brand Voice | n/a | YES | YES | YES | LOW |
| Daily/Weekly/Monthly/Custom reports | WeeklyReports + services | Reports | YES | generate | YES | YES | MEDIUM |
| Customer weekly brief | Your Summary | Reports → Weekly | YES | read | YES | YES | MEDIUM |
| Monthly value review | Monthly Review | Reports → Monthly | YES | read | YES | YES | MEDIUM |
| HQ/portfolio report | HQ Reports | Reports → Portfolio | YES | generate | YES | YES | MEDIUM |
| Growth/outcome history | Growth & Issues | Reports → Outcomes | YES | read | YES | YES | MEDIUM |
| Trust/audit history | Trust & Activity | System Health → History | YES | read | YES | YES | LOW |
| Location grouping + scoping | Location Groups | Locations → Groups | no | YES | contextual | YES | MEDIUM |
| Portfolio intelligence | HQ Intelligence | Reports → HQ Intelligence | no | read | YES (multi) | YES | LOW |
| Plan/entitlements | Plan And Usage | Plan & Billing | n/a | upgrade | YES | YES | LOW |
| Subscription/payments/orders | SaaSykit | Plan & Billing | lifecycle YES | manage | YES | YES | MEDIUM |
| Team access + invitations | Users + Invitations | Members | invitations YES | YES | YES | YES | MEDIUM |

No capability becomes invisible or orphaned.

---

## 8. LOCATION ACTIVATION FLOW

DATAFORSEO_ROLE: read-only monitoring. DataForSEO supplies Google profile data
and review sync (`greplio:check-dataforseo-review-tasks`,
`greplio:check-dataforseo-business-profile-tasks`, `greplio:monitor-daily`).
It never publishes anything.

BUNDLE_SOCIAL_ROLE: action/publishing channel. Bundle.social provides the Google
Business binding used for posting and review replies
(`BundleSocialPortalService`, `BundleGoogleBusinessConnectionService`,
`SocialConnectionService`), always with explicit reconciliation after OAuth.
No automatic posting.

GOOGLE_CONNECTION_FLOW (current, verified): Locations → Add location from Google
→ creates location + `ExternalLocationIdentity` → review/profile sync starts →
Locations → Connect Google (Bundle.social portal) → return → `reconcile()` →
binding verified per location.

CURRENT_GAPS:

1. Readiness requires a Google connection and review data
   (`GreplioGoLiveReadinessService`), and `operations_owner` is a **required**
   dimension — but the UI does not present "assign a responsible person" as a
   first-class activation step; users meet it as a blocker.
2. QR readiness is not part of the activation narrative even though it is the
   cheapest first win.
3. Per-location readiness exists (`locationReadiness`) but the portfolio view
   does not summarise "what is missing for this location" in one sentence.

Recommended activation narrative (no new schema):

ADD LOCATION → monitoring sync starts → CONNECT GOOGLE (action capability) →
ASSIGN RESPONSIBLE PERSON (default: workspace owner) → CREATE ONE QR ASSET
(recommended) → MONITORING OPERATIONAL → ACTIVATE.

---

## 9. RESPONSIBLE PERSON DESIGN

CAN CURRENT DATA MODEL SUPPORT RESPONSIBLE_MANAGER: **YES**
WITHOUT_NEW_SCHEMA: **YES**

Evidence:

- `LocationUserAssignment` already stores `assignment_role`
  (`regional_manager`, `location_manager`, `staff`, `compliance_reviewer`,
  `read_only`), `receives_alerts`, `receives_tasks`, `receives_reports`,
  `is_primary`, scoped by tenant + location.
- `Location::userAssignments()`, `assignedUsers()`, `teamAssignments()` exist,
  with Filament relation managers on the Location resource.
- The Users page already edits `receives_alerts` / `receives_tasks` /
  `receives_reports`.
- Invitations carry `PendingInvitationLocationAssignment` with the same flags,
  so a person can be assigned before they join.
- `GreplioNotificationRoutingService` routes by `assignmentFlag(eventType)`;
  `WeeklyReportDeliveryService::canReceiveWeeklyReport()` uses
  `receives_reports`; task escalation uses assignee + HQ fallback.
- `GreplioGoLiveReadinessService::operationsOwnerState()` already resolves a
  responsible owner: tenant default owner → location manager → admin fallback,
  and marks the dimension **required**.

Recommended KISS design:

- Keep activation blocked when no responsible person resolves (already true),
  but make it a visible, guided step rather than a surprise blocker.
- Default the responsible person to the workspace owner for solo tenants.
- Allow multiple responsible people via the existing `receives_*` flags.
- Routing stays: alerts → `receives_alerts`, tasks → `receives_tasks`,
  reports → `receives_reports`, with the existing HQ/admin fallback.

---

## 10. DASHBOARD + OVERVIEW (OVERVIEW_MIGRATION_BLUEPRINT)

| Overview fragment | Decision |
| --- | --- |
| Top locations by QR scans | KEEP_AND_MIGRATE → QR Review Assets summary |
| Top locations by review requests | KEEP_AND_MIGRATE → Review Requests summary |
| Alert severity split | KEEP_AND_MIGRATE → Dashboard attention block (compact) |
| Free-form calendar date range | DROP_AS_LOW_VALUE (Dashboard already has rolling periods via `GreplioAllLocationsWidget`) |
| Data-source legend | MOVE_ELSEWHERE → System Health |

Overview itself: REDIRECT `/overview` → Dashboard after the three migrations.
Dashboard stays executive and uncluttered — no legacy matrix returns.

---

## 11. LOCATIONS + PORTFOLIO

PORTFOLIO_NAVIGATION_NEEDED: **NO**

- Locations owns the managed estate (add, connect, per-location detail,
  assignments) and gains a **Groups** tab.
- Dashboard owns current portfolio status.
- Reports owns historical portfolio reporting.
- HQ Intelligence keeps its distinct job (cross-location priorities, org-wide
  recurring issues, peer benchmarks) but moves under **Reports** as the
  multi-location analysis view.

LOCATION_GROUPS_TARGET: **Locations → Groups tab** (same service
`LocationGroupService`, same `LocationAccessService` scoping).

HQ_INTELLIGENCE_TARGET: **Reports group, standalone page**, still gated to
tenants with more than one accessible location.

---

## 12. REPUTATION_FINAL_BLUEPRINT

Reviews, Risk Alerts, Reportable Reviews and Google Profile Health stay
standalone with unchanged routes. Step24D.1's evidence (distinct decisions,
distinct action sets, independent state machines, distinct customer-visible
columns, and Reviews' own hand-off to the risk/reportability workflow) still
holds in the current code. No tabs are proposed.

Two small improvements worth planning (not implementing now):

1. Each Reputation page should make its difference from Reviews explicit in the
   subtitle.
2. Reviews keeps its contextual hand-off actions unchanged.

---

## 13. GROWTH FLOW

- Google Posts: output/publish workflow (keep).
- Local Visibility: sampled local positions (keep).
- Suggestions: opportunity center (keep — distinct decision: accept/plan/
  dismiss vs approve/publish).
- Ideas & Sources → **EMBED** as Google Posts → "Sources" panel; stays
  routable, stops competing with Posts as a peer growth workflow.
- Growth & Issues → **EMBED** in Reports → "Outcomes"; it is read-only today
  (no buttons at all), has unique longitudinal outcome data, and is not a
  Growth workflow.

---

## 14. POST_SUGGESTION_ROW_OWNERSHIP_BLUEPRINT

Current reality: `GooglePostResource` = `LocationSeoSuggestion` where
`suggestion_type IN POST_TYPES`; `LocationSeoSuggestionResource` = the same
table excluding `event_post_draft`. The same row can appear in both lists with
two status fields (`status` vs `publish_status`).

Ownership rule (one row, one owner):

- **Google Posts owns every row whose suggestion is a publishable post** (a
  post-type suggestion that has entered preparation: copy, image, schedule,
  publish state).
- **Suggestions owns the opportunity until a post is prepared.** When a user
  chooses "Prepare Google post" / "Create Google post", the row is handed to
  Google Posts and no longer appears as an actionable opportunity in
  Suggestions (shown as "moved to Posts", not as a duplicate actionable row).
- Profile-type suggestions (`profile_optimization`, `photo`, article) never
  appear in Google Posts; Suggestions remains their home.

Practical filter for a future implementation: Suggestions excludes rows with a
non-null post preparation state; Google Posts continues to own `POST_TYPES`.
The Suggestions customer job (opportunity triage) is preserved.

---

## 15. GET MORE REVIEWS FLOW

QR_ACTIVATION_FLOW: Create QR asset → download/print → customers scan → scans
tracked per location → optional staff reminder to use it.

REVIEW_REQUEST_ACTIVATION_FLOW: optional, later — configure sender/compliance →
import audience → prepare campaign → approve → send → track.

HOW_THEY_WORK_TOGETHER: QR is the zero-setup first step and works with no
audience data; campaigns are the scaled step once consent/compliance is
configured. The QR asset's resolved Google review link is the same link a
campaign uses (`ReviewRequestReviewLinkResolver`).

---

## 16. QR READINESS RULE

QR_READINESS_RULE: **RECOMMENDED** (not required, not hard-blocking). Some
businesses (online-only, B2B, clinical, back-of-house) have no natural scan
moment. Activation should show "Recommended: create one QR asset" with a
one-click path, never a blocker.

REMINDER_RULE: surface the recommendation on the Dashboard attention block and
in Setup & Go-Live readiness as OPTIONAL; remind at most weekly until one asset
exists, then stop. Never nag after the first asset is created.

---

## 17. REPORTS FLOW

TARGET: one **Reports** destination with sections/tabs:

- Latest report (highest-cadence artifact available)
- Generate now (daily / weekly / monthly / custom)
- Schedules
- Recipients
- History (all report types)
- Outcomes (Growth & Issues longitudinal data)

Report types already supported by the code: Daily, Weekly, Monthly, Custom
(`ReportPeriodType::options()`), plus internal `customer_weekly`, `first_month`
and `monthly_value_review` artifacts.

WHAT ALREADY EXISTS:

- Generation: `WeeklyReportService` (`generateDailyReport`,
  `generateWeeklyReport`, `generateMonthlyReport`, `generateCustomReport`),
  `GreplioWeeklyExecutiveReportBuilder`, `ReputationReportService`.
- Persistence + scope: `weekly_reports` with `period_type`, `location_scope`,
  `location_scope_key`.
- Delivery: `WeeklyReportDeliveryService` (per-user channels, delivery rows,
  preference gating), scheduled via `greplio:send-weekly-reports`.
- Briefs: `GreplioCustomerSuccessLoopService` (weekly),
  `GreplioMonthlyValueReviewService` (monthly, idempotent per tenant/month).
- Metrics: `Reporting/LocationScorecardService`, `QrScanMetricsService`,
  `ReviewRequestMetricsService`.

WHAT CAN BE REUSED: all generation, persistence, scoping, delivery, scheduling,
and the existing HQ generate form (period type + location scope + custom
range).

WHAT IS MISSING (design-level, not built):

1. One navigation destination presenting the artifacts together.
2. A schedule configuration surface (cadence + scope + recipients) exposed to
   the customer.
3. Extra-email recipients (today recipients are tenant users only).
4. A consistent report-type label set across artifacts.

WHAT WOULD REQUIRE NEW FEATURE WORK: customer-editable schedule CRUD,
extra-email recipients, and report recipient preferences beyond the current
`receives_reports` flag.

Recommendation: **compose, do not rewrite.** Keep `weekly_reports` and the
existing generation/delivery services canonical; build Reports as a hub over
them. No hourly reporting.

---

## 18. REPORT GENERATION VS DELIVERY

| Concern | Existing owner |
| --- | --- |
| Report content | `WeeklyReportService`, `GreplioWeeklyExecutiveReportBuilder`, `GreplioMonthlyValueReviewService`, `ReputationReportService`, `GrowthAndIssuesSummaryService` |
| Report generation | commands + schedulers (`greplio:send-weekly-reports`, `greplio:monthly-value-review:run`, `greplio:customer-success:run`) |
| Report scheduling | `routes/console.php` schedule entries (fixed cadence today) |
| Report delivery | `WeeklyReportDeliveryService` + `WeeklyReportDelivery` rows |
| Report recipients | tenant users with all-location access or `receives_reports` on a location assignment |
| Report history | `weekly_reports` + `weekly_report_deliveries` |

One Reports destination can orchestrate all of this without touching canonical
generation.

---

## 19. TEAM FLOW

MEMBERS_MERGE_SAFE: **PARTLY** (safe as a hub; do not rewrite identity).

IMPLEMENTATION_APPROACH: create a **Members** destination that presents the
existing Users and Invitations screens as its tabs/sections, keeping the
SaaSykit routes canonical underneath and redirecting the old navigation
entries. Permissions, invitation lifecycle, role management and location
assignment stay untouched. Safer fallback if that is judged too risky: keep
`/users` and `/invitations` as-is and only relabel the group — but the customer
job ("who has access?") is genuinely one job, so the hub is the better end
state.

Staff Tasks stays standalone: it receives work from alerts, Business Issues,
Needs You and review workflows, and carries escalation + overdue reminders.

---

## 20. STAFF SCHEDULES

Confirmed: the current implementation only gates notification timing
(`AlertNotificationDispatcherService` reads `StaffWorkingSchedule` per
tenant+user; no schedule → no restriction). No task assignment, availability,
escalation or coverage logic uses it.

Recommendation: **KEEP the visible page under Team.** It is real configuration
that explains how Greplio times notifications; hiding it would reduce
comprehension for the teams that care. Add a cross-link from Notifications. Do
not relocate it in the first consolidation phase.

---

## 21. TEAM_REVIEW_ROUTINE (plan only)

Goal: lightweight reminders and micro-guidance for staff working today
("remember to ask satisfied customers for a Google review"), with no LMS.

Proposed flow:

1. The scheduler determines who is working today (existing
   `StaffWorkingSchedule`, already timezone/day aware).
2. A scheduled reminder goes out through the **existing notification pipeline**
   (channels + preferences already exist; quiet hours already respected).
3. The reminder contains one short tip (when to ask / how to ask / no
   incentives / no pressure) and the location's QR asset link.
4. Optional manager visibility: a Staff Task or a line in the weekly report
   showing that the routine ran.

Answers to the required questions:

- New DB needed? **Minimal** — a per-tenant/per-location opt-in flag and a
  reminder-delivery record; both can reuse existing preference and delivery
  tables. No new subsystem.
- Scheduler needed? **Yes**, one daily scheduled command reusing existing
  conventions.
- Existing notification pipeline reusable? **Yes** (routing, preferences,
  quiet hours, delivery log).
- Per-location opt-in? **Yes** — default off, enable per location.
- Frequency? **At most once per working day per staff member**, one tip per
  day.
- Anti-spam rules: respect quiet hours and preferences; skip when the location
  is paused; if no QR asset exists, include a create-QR link; weekly cap; never
  repeat the same tip more than once per week.

Reuses: `StaffWorkingSchedule`, notification preferences + delivery, Staff
Tasks, QR assets, Review Requests link resolver. No courses, modules, quizzes
or certification.

---

## 22. SETTINGS PLAN

| Proposed target | Verdict |
| --- | --- |
| Brand Voice + Autonomy → "Automation & Brand" | **KEEP_SEPARATE** — 21 vs 12 controls with different semantics (voice vs risk gates). A tabbed page is acceptable later, but merging today creates a mixed-purpose page. |
| Customer Data Sources + Review Sources → "Integrations" | **MERGE_SAFE** — both answer "what outside data do we trust?", both are thin, and tabs preserve both jobs. |
| Notification Preferences + Staff Schedules | **CONTEXTUALIZE** — keep Notification Preferences as the destination and cross-link Staff Schedules; do not fold working hours into a notification list. |
| Advanced Monitoring (+ Trust & Activity) → "System Health" | **MERGE_SAFE** — both are health/history surfaces; tabs keep diagnostics and audit separate but co-located. |
| Setup & Go-Live | **KEEP** — the functional activation console. |

---

## 23. AUTOMATION & BRAND

Decision: **keep two pages.** Brand Voice edits how Greplio writes; Autonomy
gates what Greplio may do without a human. Combining 21 writing controls with
12 execution/approval controls produces an oversized page where a mis-click can
change publishing behaviour. Discoverability is already solved by sibling
entries in the same Settings group.

---

## 24. INTEGRATIONS

External systems map:

- DataForSEO → monitoring (profile/reviews). Location-scoped.
- Bundle.social → Google action binding (posts, replies). Location-scoped.
- Customer Data Sources → inbound customer/visit feeds. Tenant + location
  mapped.
- Review Sources → extra review-platform mapping. Location-scoped, gated by
  `multi_source_reputation`.
- Social account binding → Bundle.social workspace/team binding. Location.
- Email/SMS/Slack/Teams → notification channels (tenant/global config +
  per-user preferences).

Distinction to preserve: **location connection status must stay visible in
Locations** (per-location Google binding); global/tenant integration
configuration lives in Settings → Integrations. Integrations must not become
the only place to see whether a location is connected.

---

## 25. SYSTEM HEALTH

CUSTOMER_SYSTEM_HEALTH (inside System Health):

- Is monitoring working? (last review sync, last profile sync, last live check)
- Which locations are stale or failing?
- Google review policy cache freshness.
- Notification delivery health (failed/skipped counts).
- Trust & Activity history (what Greplio actually did).

OPERATOR_ONLY_DIAGNOSTICS (stay out of the customer default surface):

- Raw sync-run payloads, provider task ids, queue names, Horizon internals,
  DataForSEO/Bundle task bookkeeping. These remain reachable in the internal
  admin panel, not in the customer navigation.

---

## 26. ACCOUNT / BILLING

PLAN_BILLING_SINGLE_ENTRY_SAFE: **YES** (as a hub over canonical SaaSykit
screens).

Plan & Billing becomes one navigation destination whose sections link to the
existing canonical screens for plan/usage, subscriptions, payments and orders.
No billing lifecycle is rewritten; no routes are removed; no mutations change.

---

## 27. HELP

HELP_SINGLE_ENTRY_SAFE: **YES** (as a hub).

Help & Setup presents three visible cards/sections: Setup guide (Setup Greplio),
How Greplio Works, and Explore the demo. All three routes stay; demo guards
(`GreplioDemoGuardService`) are unchanged.

---

## 28. ACTIVITY

Recommendation: **retain a two-item Activity group** (Alerts + Greplio
Notifications) and move Trust & Activity into Settings → System Health.

Rationale: Alerts ("what needs attention?") and Greplio Notifications ("what
was sent to me / what is unread?") are distinct questions with distinct actions
and state machines (Step24D.1). Trust & Activity is a read-only audit trail and
belongs with system health/history. This keeps three distinct jobs visible
instead of hiding them to reduce a link count.

---

## 29. TOPBAR / GLOBAL SEARCH

GLOBAL_SEARCH_KEEP: **YES**

Verified live: the topbar global search is present and returns real results
(e.g. Locations by name, Staff Tasks by title). It is not dead UI.

WHAT IT SHOULD SEARCH (recommended scope, no implementation now): locations,
reviews (reviewer/locator), staff tasks, review request campaigns, and review
sources. It must never expose provider or technical records.

---

## 30. FINAL DESTINATION TEST

| Destination | What is it for? | When opened | Main action | Runs without opening | Sub-capabilities | Discovery |
| --- | --- | --- | --- | --- | --- | --- |
| Dashboard | Current status + what needs me | Daily/weekly | Act on attention items | monitoring, drafting, reports | attention, KPIs, trends | default landing |
| Locations | Manage the estate | Setup + changes | Add/connect/assign | sync, monitoring | groups, per-location detail, assignments | nav |
| Reviews | Respond to reviews | Daily | Approve/post reply | import, analysis, drafting | drafts, approvals, risk/reportability hand-off | nav + dashboard |
| Risk Alerts | Triage risky reviews | When alerted | Resolve/dismiss | risk detection | triage detail | nav + dashboard |
| Reportable Reviews | Policy reporting | Occasionally | Mark reported, update status | policy analysis | export | nav + review row |
| Google Profile Health | Fix profile gaps | Weekly | Act on finding | profile checks | findings | nav |
| Google Posts | Publish content | Weekly | Approve/publish post | detection, copy, image | sources, images, schedule | nav + dashboard |
| Local Visibility | Local ranking | Weekly | Read positions | weekly scan | per-search detail | nav |
| Suggestions | What to do next | Weekly | Accept/plan/dismiss | suggestion generation | opportunity detail, hand-off to Posts | nav |
| QR Review Assets | Printable review links | Setup + occasional | Create/download | scan tracking | per-location assets | nav + setup |
| Review Requests | Campaigns | Occasional | Approve/send campaign | send pipeline | recipients, templates, settings | nav |
| Reports | Proof of value | Weekly/monthly | Read/generate report | generation + delivery | schedules, recipients, history, outcomes | nav + email |
| HQ Intelligence | Portfolio analysis | Weekly (multi) | Read/drill | rollups | priorities, benchmarks | Reports group |
| Members | Who has access | Setup + changes | Invite/manage | routing by assignment flags | invitations, roles, location access | nav |
| Staff Tasks | Execute follow-up | Daily/weekly | Complete task | reminders, escalation | assignment, due dates | nav + alerts |
| Staff Schedules | Working hours | Setup | Edit hours | notification timing | per-user hours | nav + notifications link |
| Alerts | What needs attention | Daily | Resolve/dismiss | alert generation | filters, severity | nav + dashboard |
| Greplio Notifications | What was sent/unread | Weekly | Mark read | channel delivery | retry, related links | nav + topbar |
| Setup & Go-Live | Activate portfolio | Setup | Activate readiness | sync, readiness checks | import, profile apply, notifications | nav |
| Integrations | Outside data trust | Setup/occasional | Connect/map | ingestion, sync | customer sources, review sources | Settings |
| Brand Voice | How Greplio writes | Setup/occasional | Edit voice | drafting uses it | voice config | Settings |
| Autonomy | What may run alone | Setup/occasional | Set modes | gates external actions | modes + limits | Settings |
| Notifications | Which alerts reach me | Setup/occasional | Enable/test | routing + quiet hours | channels | Settings |
| System Health | Is monitoring healthy | Occasionally | Read diagnostics | watchdog alerts | diagnostics, audit history | Settings |
| Plan & Billing | Plan + money | Rare | Upgrade/view invoices | entitlements + billing lifecycle | plan, subscription, payments, orders | Account |
| Help & Setup | Learn/onboard | Occasional | Follow guide | — | setup guide, docs, demo | Help |

---

## 31. REDIRECT / BOOKMARK SAFETY

| Old route | Recommendation |
| --- | --- |
| `/overview` | REDIRECT → Dashboard |
| `/customer-summary` | REDIRECT → Reports (Latest/Weekly) |
| `/monthly-value-reviews` | REDIRECT → Reports (Monthly) |
| `/weekly-reports` | REDIRECT → Reports (Portfolio) |
| `/users` | REDIRECT → Members |
| `/invitations` | REDIRECT → Members (Invitations) |
| `/customer-data-connections` | REDIRECT → Integrations (Customer data) |
| `/reputation-source-locations` | REDIRECT → Integrations (Review sources) |
| `/plan-and-usage` | REDIRECT → Plan & Billing |
| `/subscriptions`, `/transactions`, `/orders` | REMAIN_UNCHANGED canonical SaaSykit routes, linked from Plan & Billing |
| `/setup-greplio`, `/greplio-documentation`, `/sales-demo` | REMAIN_UNCHANGED, presented inside Help & Setup |
| `/location-groups` | REMAIN_HIDDEN_BUT_ROUTABLE (contextual tab inside Locations) |
| `/growth-and-issues` | REMAIN_HIDDEN_BUT_ROUTABLE (embedded in Reports) |
| `/location-content-ideas` | REMAIN_HIDDEN_BUT_ROUTABLE (embedded in Google Posts) |
| `/advanced-monitoring` | REMAIN_UNCHANGED (System Health default tab) |
| `/trust-activity` | REMAIN_UNCHANGED (System Health tab) |

---

## 32. DISCOVERABILITY CONTRACT (examples)

```
CURRENT: Your Summary
TARGET: Reports
DISCOVERABILITY: Reports default "Latest" view, dashboard deep link, email
delivery link, and a Reports history filter for Weekly.
```

```
CURRENT: Monthly Review
TARGET: Reports
DISCOVERABILITY: Reports → Monthly tab, latest monthly card, history, and a
dashboard "monthly review ready" line.
```

```
CURRENT: Users + Invitations
TARGET: Members
DISCOVERABILITY: Members default tab lists people; pending invitations shown as
a count badge and second tab; invite action in the header.
```

```
CURRENT: Location Groups
TARGET: Locations → Groups
DISCOVERABILITY: Locations tab plus a "Manage access" link from the Members
location-access editor.
```

---

## 33. MOBILE MODEL

MOBILE_PRIMARY_DESTINATIONS: Dashboard and Locations first, then the groups —
26 destinations across 10 groups.

MOBILE_NAV_DEPTH: 2 (group → destination). No third-level navigation; embedded
sections live inside their parent page as tabs/sections.

MOST_CROWDED_FINAL_PAGE: Reports (latest + generate + schedules + recipients +
history + outcomes). Mitigation: tabs, not one long page.

MOBILE_RISK: MEDIUM — the Reports and Integrations hubs carry more content than
today's pages. Tabs/sections keep the 390px experience a single column.

---

## 34. FIRST 15 MINUTES (new customer, 1 location, owner only)

1. Land on Dashboard → "Add location".
2. Add the location from Google → confirm details (the owner is auto-assigned as
   the responsible person).
3. Review sync starts automatically; Dashboard shows a waiting state.
4. Connect Google in Locations (Bundle.social) → binding verified.
5. Setup & Go-Live shows readiness: connection ready, review data pending,
   operations owner ready.
6. Create one QR asset (recommended) → download.
7. Activate monitoring.
8. Dashboard fills in over the next sync; Review Requests offered as the next
   optional step.

---

## 35. MULTI-LOCATION FIRST DAY (5 locations, owner + managers)

1. Bulk import locations (CSV) or add from Google one by one.
2. Assign a responsible manager per location (Members, or the Location
   assignments relation manager).
3. Connect Google per location; the readiness table shows per-location state.
4. Create one QR asset per customer-facing location.
5. Activate the ready locations; blocked ones keep a clear reason.
6. HQ Intelligence becomes available (>1 location) with portfolio priorities.
7. Configure notification recipients (managers) and optional quiet hours.

---

## 36. NORMAL WEEK FLOW (established customer, weekly login)

1. Dashboard: check the attention block and the weekly trend.
2. Reviews: approve/publish prepared replies; hand off anything risky.
3. Risk Alerts / Reportable Reviews: handle the few exceptions.
4. Google Posts: approve or schedule the prepared post(s).
5. Reports: read the weekly brief; open the monthly review when it lands.
6. Staff Tasks: clear overdue/assigned follow-ups.
7. Get More Reviews: check QR scans and any campaign performance.

---

## 37. ZERO-LOGIN 30 DAYS

Runs automatically: review/profile sync, risk detection, reportability
analysis, profile health checks, reply drafting, post preparation, local
visibility scan, suggestions, report generation, alert routing, task reminders,
overdue escalation, autonomy policy evaluation.

Waits for approval: publishing replies, publishing Google posts, sending review
request campaigns, and any external action gated by Autonomy.

Who gets notified: recipients per location assignment flags, with HQ/admin
fallback and existing quiet-hours gating.

Reports delivered: scheduled weekly reports to `receives_reports` recipients;
the monthly value review is generated and surfaced on the next login; alerts
continue per preferences.

---

## 38. MAIN PRODUCT STORY (12 steps)

1. Add your business location to Greplio.
2. Connect the Google Business Profile Greplio should manage.
3. Assign the person responsible for that location.
4. Greplio starts monitoring reviews, profile information and local visibility.
5. Greplio prepares reply drafts and flags risky or reportable reviews.
6. You approve and publish replies; Greplio never posts them for you.
7. Greplio prepares Google posts with copy and images for your approval.
8. You put a QR review asset in front of customers to earn more reviews.
9. Greplio keeps the right people notified and the follow-up work assigned.
10. Greplio reports what changed and what it prepared, weekly and monthly.
11. You review the few things that genuinely need a human decision.
12. Greplio repeats the loop automatically.

---

## 39. IMPLEMENTATION PHASES

Each phase ships customer value on its own.

**PHASE A — Responsible person + activation clarity** (no new schema)
Surface the existing `operations_owner` requirement as a guided step, default
the owner, and show per-location readiness reasons. Independently valuable.

**PHASE B — Settings consolidation** (Integrations hub; System Health hub)
Move Customer Data Sources + Review Sources into Integrations; Advanced
Monitoring + Trust & Activity into System Health. Low risk, high clarity.

**PHASE C — Reports hub**
One Reports destination over existing generation/delivery; migrate Your
Summary, Monthly Review, HQ Reports and Growth & Issues (Outcomes); retire
Overview last with its three fragment migrations.

**PHASE D — Team + Account + Help hubs**
Members (Users + Invitations), Plan & Billing hub, Help & Setup hub.

**PHASE E — Growth + Locations tidy-up**
Ideas & Sources into Google Posts; Location Groups into Locations;
post/suggestion row ownership rule.

**PHASE F — QR readiness polish**
One recommended QR asset per customer-facing location, with reminders.

**PHASE G — Team review routine**
Scheduled reminders + micro-tips through the existing notification pipeline.

---

## 40. WHAT NOT TO BUILD

- No chatbot or AI navigation assistant.
- No training LMS, courses, modules, quizzes or certificates.
- No new reporting engine — compose `weekly_reports` and existing services.
- No second notification system.
- No duplicate billing lifecycle or billing rewrite.
- No duplicate team/identity subsystem — reuse SaaSykit +
  `LocationUserAssignment`.
- No new schema for "responsible manager" — the model already supports it.
- No hourly reporting.
- No merge of Reviews / Risk Alerts / Reportable Reviews.
- No merge of Customer Data Sources and Review Sources into one data model —
  only one Integrations **page** with two sections.
- No removal of routes without a redirect and a discoverability contract.

---

## 41. SAFETY

PRODUCT_CODE_CHANGED: NO
NAVIGATION_CHANGED: NO
DATABASE_SCHEMA_CHANGED: NO
MIGRATIONS_RUN: 0
AI_CALLS: 0
PROVIDER_CALLS: 0
EXTERNAL_WRITES: 0

NEXT: STOP. HUMAN APPROVAL REQUIRED BEFORE IMPLEMENTATION.
