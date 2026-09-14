# Greplio Step24G.1 — Final KISS Product Pruning + Customer Flow Decision

RESEARCH / DECISION ONLY. No product code, navigation, schema, feature, AI,
provider or external write was changed.

- HEAD_BEFORE: `ca346d341173a62add0a7c11be0dcb73a81c8653`
- Branch: `greplio/original-product-evolution`
- This plan supersedes the preservation-oriented Step24G blueprint where they
  disagree. Simplicity now outranks preserving historical pages.

---

## 1. FINAL PRODUCT PRINCIPLES

1. The customer understands Greplio in one sentence: **"Grow and protect your
   business on Google."**
2. The sidebar contains only destinations a customer would intentionally seek.
3. Automation runs the loop; humans handle meaningful exceptions.
4. Configuration lives with the job it configures, not in a technical appendix.
5. Nothing provider-internal becomes a customer mental model.
6. Lifecycle-aware visibility: setup for new tenants, performance for
   established tenants.
7. Honest capability names; no renaming to hit a page count.
8. One row, one owner; one report engine; one notification system.

---

## 2. FINAL CUSTOMER FLOW

```
NEW CUSTOMER
  Add location  →  Greplio monitors  →  Connect Google (actions)
  →  Confirm responsible person  →  Create QR review asset  →  Go live

ESTABLISHED CUSTOMER (weekly loop)
  Dashboard (what changed / what needs me)
  →  Reviews (approve replies, hand off risky)
  →  Google Posts (approve content)
  →  Reports (what happened, what Greplio did)
  →  occasional Get More Reviews / Team / Settings
```

Ten customer steps:

1. Add a location.
2. Greplio starts monitoring.
3. Connect Google for actions.
4. Assign the responsible person.
5. Create the review QR asset.
6. Go live.
7. Greplio monitors reviews, profile and visibility continuously.
8. Greplio prepares or performs safe actions according to Autonomy.
9. Humans handle only meaningful exceptions.
10. Team members are reminded to ask for reviews — and reports are generated and
    delivered automatically.

---

## 3. FINAL NAVIGATION — 20 VISIBLE DESTINATIONS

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

TEAM
  Members
  Staff Tasks

SETTINGS
  Brand Voice
  Autonomy
  Notifications
  Integrations

ACCOUNT
  Plan & Billing

HELP
  Help & Setup
```

Justification, one sentence each:

| Destination | Why it is a destination |
| --- | --- |
| Dashboard | The cockpit: current health, what changed, what needs a human. |
| Locations | Owns the full location lifecycle: add, connect, assign, groups, readiness, pause. |
| Reviews | The place customers read feedback and approve/post replies. |
| Risk Alerts | A distinct triage decision for sensitive/risky reviews. |
| Reportable Reviews | A distinct Google-policy reporting decision with its own evidence and status. |
| Google Profile Health | A distinct "what is missing or wrong on my profile" job with recommended fixes. |
| Google Posts | The content production and publishing workflow with human approval. |
| Local Visibility | The only place real sampled local-search positions are shown. |
| Suggestions | The opportunity center: what Greplio recommends doing next. |
| QR Review Assets | The zero-setup review-growth action with real scan tracking. |
| Review Requests | The scaled review-invitation campaign workflow. |
| Reports | The single proof-of-value surface: latest, generate, schedule, recipients, history. |
| Members | One answer to "who has access to Greplio?". |
| Staff Tasks | Operational follow-up work with assignment, due dates and escalation. |
| Brand Voice | Tells Greplio how to write; affects every draft. |
| Autonomy | The human-in-the-loop control over what Greplio may do without approval. |
| Notifications | Which alerts reach which person and how (incl. working hours). |
| Integrations | Global/tenant data connections and platform mappings. |
| Plan & Billing | One account entry for plan, usage, subscription, payments and orders. |
| Help & Setup | One help entry: setup guide, how it works, demo (lifecycle-aware). |

---

## 4. LIFECYCLE-AWARE VISIBILITY

| State | What changes |
| --- | --- |
| No location yet | Dashboard is a setup cockpit; Help & Setup opens the guide; Locations is the primary CTA. |
| Location added, not activated | Locations shows a guided checklist: connect Google, assign responsible person, create one QR asset, go live. Dashboard mirrors the same next step. |
| Single location | No HQ/portfolio concepts anywhere. Reports shows single-location views only. |
| Multi-location | Reports gains an "All locations" view; location scoping appears; Members gains group assignment. |
| No QR asset | Get More Reviews shows a "create your first asset" CTA; Dashboard nags at most weekly. |
| No campaigns configured | Review Requests shows a lightweight setup path, not an empty table. |
| Established + configured | Setup guidance disappears from primary surfaces; performance and exceptions lead. |
| Prospect/trial demo | Explore the demo is visible; for established paid tenants it is retired from Help. |

---

## 5. CURRENT → FINAL PAGE MAP (all 40 current destinations)

Final values: KEEP · EMBED · MOVE · RETIRE.

| # | CURRENT PAGE | GROUP | CUSTOMER_OUTCOME | INTENTIONAL? | STANDALONE? | IF NO → PARENT | DROP? | WHAT THEY LOSE | VALUE | COMPLEXITY | FINAL |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Dashboard | — | See status and what needs me | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 2 | Locations | — | Manage locations end-to-end | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 3 | Reviews | Reputation | Read and answer reviews | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 4 | Risk Alerts | Reputation | Triage risky reviews | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 5 | Reportable Reviews | Reputation | Handle policy violations | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 6 | Google Profile Health | Reputation | Fix profile gaps | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 7 | Google Posts | Growth | Publish approved content | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 8 | Local Visibility | Growth | See local ranking | YES | YES | — | NO | — | MEDIUM | LOW | KEEP |
| 9 | Suggestions | Growth | Decide what to do next | YES | YES | — | NO | — | MEDIUM | LOW | KEEP |
| 10 | Ideas & Sources | Growth | Feed content inputs | NO | NO | Google Posts → Sources | PARTLY | A separate list of sources | LOW | MEDIUM | EMBED |
| 11 | Growth & Issues | Growth | See recurring issues/outcomes | NO | NO | Reports → Outcomes | PARTLY | A standalone issues page | MEDIUM | MEDIUM | EMBED |
| 12 | Review Requests | Get More Reviews | Run review campaigns | YES | YES | — | NO | — | HIGH | MEDIUM | KEEP |
| 13 | QR Review Assets | Get More Reviews | Printable review links | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 14 | Your Summary | Reports | Read the weekly brief | NO | NO | Reports → Latest | YES (page) | "Your Summary" as a named page | MEDIUM | MEDIUM | MOVE |
| 15 | Monthly Review | Reports | Read the monthly value review | NO | NO | Reports → Monthly | YES (page) | A separate monthly list page | HIGH | MEDIUM | MOVE |
| 16 | HQ Reports | Reports | Portfolio report history | NO | NO | Reports → History/Portfolio | YES (page) | A separate HQ report list | MEDIUM | MEDIUM | MOVE |
| 17 | Overview | Reports | Legacy analytics wall | NO | NO | Dashboard | YES | The legacy matrix + 2 low-value fragments | LOW | HIGH | RETIRE |
| 18 | HQ Intelligence | Portfolio | Portfolio analysis | PARTLY | NO | Reports → All locations | PARTLY | A separate HQ nav entry | MEDIUM | MEDIUM | MOVE |
| 19 | Location Groups | Portfolio | Group and scope locations | NO | NO | Locations → Groups | PARTLY | A separate groups page | MEDIUM | MEDIUM | MOVE |
| 20 | Users | Team | Who has access | YES | NO | Members | NO | — | HIGH | LOW | EMBED |
| 21 | Invitations | Team | Pending invites | NO | NO | Members → Invitations | PARTLY | A separate invites page | MEDIUM | LOW | EMBED |
| 22 | Staff Tasks | Team | Do follow-up work | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 23 | Staff Schedules | Team | Working hours | NO | NO | Settings → Notifications → Working hours | PARTLY | A Team nav entry | LOW | LOW | MOVE |
| 24 | Alerts | Activity | What needs attention | NO | NO | Dashboard → Needs you + deep links | YES (page) | A standalone triage inbox | MEDIUM | MEDIUM | EMBED |
| 25 | Trust & Activity | Activity | What Greplio did | NO | NO | Reports proof + admin/support history | PARTLY | A customer audit page | LOW | LOW | MOVE |
| 26 | Greplio Notifications | Activity | What was sent / unread | NO | NO | Topbar inbox | YES (page) | A sidebar notifications entry | MEDIUM | LOW | MOVE |
| 27 | Setup & Go-Live | Settings | Activate the portfolio | NO | NO | Locations (guided) + Dashboard | YES (page) | A permanent setup module | MEDIUM | MEDIUM | EMBED |
| 28 | Customer Data Sources | Settings | Connect external feeds | NO | NO | Integrations | NO | — | LOW | MEDIUM | EMBED |
| 29 | Review Sources | Settings | Map review platforms | NO | NO | Integrations | NO | — | LOW | MEDIUM | EMBED |
| 30 | Brand Voice | Settings | How Greplio writes | YES | YES | — | NO | — | MEDIUM | LOW | KEEP |
| 31 | Autonomy | Settings | What may run alone | YES | YES | — | NO | — | HIGH | LOW | KEEP |
| 32 | Notification Preferences | Settings | Which alerts reach me | YES | YES | — | NO | — | MEDIUM | LOW | KEEP (renamed Notifications) |
| 33 | Advanced Monitoring | Settings | Is monitoring healthy | NO | NO | Locations connection health + admin/support | YES (page) | A customer diagnostics page | LOW | MEDIUM | RETIRE |
| 34 | Plan And Usage | Billing | Plan/usage/upgrade | NO | NO | Plan & Billing | NO | — | MEDIUM | MEDIUM | EMBED |
| 35 | Subscriptions | Billing | Manage subscription | NO | NO | Plan & Billing → Subscription | NO | — | MEDIUM | MEDIUM | EMBED |
| 36 | Payments | Billing | Invoice history | NO | NO | Plan & Billing → Payments | NO | — | LOW | LOW | EMBED |
| 37 | Orders | Billing | One-time purchases | NO | NO | Plan & Billing → Orders | NO | — | LOW | LOW | EMBED |
| 38 | Setup Greplio | Help | Guided setup | NO | NO | Help & Setup → Setup guide | NO | — | MEDIUM | LOW | EMBED |
| 39 | How Greplio Works | Help | Product guide | NO | NO | Help & Setup → How it works | NO | — | MEDIUM | LOW | EMBED |
| 40 | Explore the demo | Help | See a sample business | NO | NO | Help & Setup → Demo (prospect/trial only) | PARTLY | Demo entry for established tenants | LOW | LOW | MOVE |

Totals: KEEP 12 · EMBED 11 · MOVE 9 · RETIRE 2 (Overview, Advanced Monitoring as
customer page) · plus Alerts/Trust/Notifications/Setup & Go-Live pages retired
from navigation but preserved as embedded/topbar/support surfaces.

Net visible destinations: **40 → 20**.

---

## 6. DROP LEDGER

This plan deliberately accepts feature loss. It does **not** claim zero loss.

| # | FUNCTIONALITY | WHY_LOW_VALUE | WHAT_REPLACES_IT | CUSTOMER_IMPACT | RISK |
| --- | --- | --- | --- | --- | --- |
| 1 | Overview legacy analytics matrix | Superseded by Dashboard + Reports; H1 collision with Dashboard | Dashboard KPIs, attention, trends, location table | Low — same questions answered better | LOW |
| 2 | Overview free-form date range | Dashboard rolling periods already cover the customer question | Dashboard period selector | Low — power-user analytic removed | LOW |
| 3 | Overview data-source legend | Documentation fluff on a page customers rarely need | Help & Setup / Integrations copy | Low | LOW |
| 4 | Alerts as a standalone triage page | Dashboard Needs-You + contextual deep links already route every alert type to the right workflow | Dashboard "Needs you" with deep links to Reviews / Staff Tasks / Profile Health / Locations; route stays routable for direct links | Medium — no single alert table anymore | MEDIUM |
| 5 | Greplio Notifications as a sidebar page | It is a delivery/read log, not a workflow | Topbar notification inbox (route preserved) | Low | LOW |
| 6 | Trust & Activity as a customer page | Read-only audit history; customers never need it daily | Reports proof (what Greplio did) + admin/support history | Medium — power users lose a full audit view | MEDIUM |
| 7 | Advanced Monitoring as a customer page | Operator diagnostics exposed as product complexity | Locations connection health + Dashboard failures + admin/support | Medium — self-diagnosis moves to support | MEDIUM |
| 8 | Setup & Go-Live as a permanent module | Onboarding state, not a product module | Locations guided activation + Dashboard onboarding block | Low — same actions, better location | LOW |
| 9 | Staff Schedules as a sidebar page | Only gates notification timing | Settings → Notifications → Working hours (route preserved) | Low | LOW |
| 10 | HQ Intelligence as its own nav entry | Portfolio analysis is a report view, not a separate product | Reports → All locations (multi-location only) | Low for multi-location; none for single | LOW |
| 11 | Location Groups as its own nav entry | Grouping is location management | Locations → Groups | Low | LOW |
| 12 | Ideas & Sources as a peer Growth page | Input table for content generation | Google Posts → Sources (route preserved) | Low | LOW |
| 13 | Growth & Issues as a peer Growth page | Read-only outcome report | Reports → Outcomes | Low–Medium | MEDIUM |
| 14 | Users / Invitations as separate entries | One job: who has access | Members (tabs); canonical routes preserved | Low | MEDIUM |
| 15 | Your Summary / Monthly Review / HQ Reports as separate entries | Four names for one proof-of-value job | Reports (Latest / Monthly / History) | Low — fewer names, same artifacts | MEDIUM |
| 16 | Customer Data Sources + Review Sources as separate entries | Two thin tables answering one question | Integrations (tabs; both models preserved) | Low | MEDIUM |
| 17 | Plan And Usage / Subscriptions / Payments / Orders as separate entries | Standard account surfaces | Plan & Billing hub; canonical SaaSykit routes kept | Low | MEDIUM |
| 18 | Setup Greplio / How Greplio Works / Explore the demo as separate entries | Three help destinations | Help & Setup hub (sections); routes kept | Low | LOW |
| 19 | Demo entry for established paid tenants | Sales utility, not a customer workflow | Lifecycle-gated: visible for prospects/trials only | Low | LOW |

Nothing in the DROP ledger removes a core outcome, a safety gate, tenant/location
isolation, or the approval boundary for replies, posts and campaigns.

---

## 7. REPORTS DESIGN

One destination. Five concepts:

- **Latest** — the most recent report of any type, rendered inline.
- **Generate** — on-demand report for a chosen type/scope (reuses the existing
  HQ generate form: period type + location scope + custom range).
- **Schedule** — cadence configuration (see below).
- **Recipients** — who receives it.
- **History** — every persisted artifact with type/scope/period filters, plus an
  **Outcomes** section for the Growth & Issues longitudinal data.

Types (existing generators, no new engine):

| Type | Artifact today | Notes |
| --- | --- | --- |
| Daily | `ReportPeriodType::DAILY` | available on demand |
| Weekly | `ReportPeriodType::WEEKLY` + `customer_weekly` brief | the default customer cadence |
| Monthly | `ReportPeriodType::MONTHLY` + `monthly_value_review` | the value/renewal artifact |
| Custom | `ReportPeriodType::CUSTOM` | date range, no cron complexity |
| Portfolio (HQ) | HQ weekly/report scopes | multi-location only |

Schedule design (customer-facing, minimal):

- Cadence: Daily · Weekly · Monthly · Custom.
- Scope: All locations · Location group · Single location.
- Recipients: responsible people (default) + selected team members + optional
  external email addresses.
- Custom stays simple: a date range for on-demand generation, and a
  "weekly on <weekday>" / "monthly on <day>" choice for schedules. No cron
  expressions, no hourly cadence.

Implementation note: generation, persistence (`weekly_reports.period_type`,
`location_scope`, `location_scope_key`), delivery
(`WeeklyReportDeliveryService`, delivery rows), scheduling commands and
`receives_reports` recipient routing already exist. The missing pieces are the
hub UI, customer-editable schedules, and external email recipients.

---

## 8. LOCATION ACTIVATION

Locations owns the entire lifecycle. Setup & Go-Live stops being a navigation
destination.

```
ADD LOCATION
  → monitoring starts (read-only profile + review sync)
  → CONNECT GOOGLE (action capability, per location)
  → CONFIRM RESPONSIBLE PERSON (default: workspace owner)
  → CREATE ONE QR REVIEW ASSET (recommended, not required)
  → READINESS COMPLETE
  → GO LIVE (activate monitoring)
```

Where each piece lives:

- Add / connect / assign / groups / pause / connection health → **Locations**.
- First-run guidance and the single next step → **Dashboard** onboarding block.
- Provider names never become the mental model. The customer sees
  "Connect Google" and "Monitoring", not DataForSEO or Bundle.social internals.

Readiness (existing `GreplioGoLiveReadinessService`) already requires a Google
connection, review data and an operations owner, and it already resolves the
owner as tenant default → location manager → admin fallback. The change is
presentation: a guided checklist inside Locations instead of a separate module.

---

## 9. TEAM REVIEW ROUTINE (plan only)

Not a navigation module.

```
staff working today (StaffWorkingSchedule)
  → one lightweight reminder through the existing notification pipeline
  → one short compliant tip (when to ask / how to ask / no incentives / no pressure)
  → location QR asset link
  → optional manager visibility in the weekly report
```

Rules: per-location opt-in (default off); at most one reminder per working day
per person; one tip per day and never repeated within a week; respects quiet
hours and notification preferences; skipped when the location is paused; if no
QR asset exists the reminder links to create one. Reuses the notification
preferences, delivery log, Staff Working Schedules, QR assets and staff tasks.
No LMS, courses, quizzes or certificates.

---

## 10. ZERO-LOGIN MODEL (30 days)

Runs automatically: review/profile sync, risk detection, reportability
analysis, profile health checks, reply drafting, Google post preparation, local
visibility scans, suggestion generation, report generation, alert routing,
notification delivery, task reminders, overdue escalation, autonomy policy
evaluation, and (once enabled) the team review routine.

Waits for a human: publishing replies, publishing Google posts, sending review
request campaigns, and any external action gated by Autonomy.

Notified: the responsible person per location (`receives_alerts` /
`receives_tasks` / `receives_reports`), with existing HQ/admin fallback and
quiet-hours handling. Reports continue on schedule; the monthly value review
surfaces at the next login.

Pages whose only purpose is "automation is incomplete" that this plan targets:
Setup & Go-Live (becomes a guided state), Alerts (becomes a Dashboard
projection), Advanced Monitoring (becomes support/diagnostics), Staff Schedules
(becomes a settings section).

---

## 11. FIRST 10 MINUTES (solo owner)

1. Dashboard: "Add your first location".
2. Choose the business from Google and confirm details.
3. Greplio starts monitoring immediately (reviews + profile).
4. "Connect Google" so Greplio can publish approved replies and posts.
5. Confirm the responsible person (already defaulted to the owner).
6. Create one QR review asset and download it.
7. Go live.

No mention of DataForSEO, Bundle.social, HQ, source mappings, monitoring
internals or report engines.

---

## 12. NORMAL WEEK (established customer)

Primary: Dashboard → Reviews (approve/hand off) → Google Posts → Reports.
Occasional: Get More Reviews, Members/Staff Tasks, Settings.

The customer never needs to open Locations, Integrations or Notifications in a
normal week.

---

## 13. IMPLEMENTATION PHASES

Three phases, each shipping value on its own.

**PHASE 1 — Activation + responsibility + navigation foundation**
Locations owns the lifecycle (connect, assign, groups, readiness, pause,
connection health); Dashboard gets the onboarding block; Setup & Go-Live becomes
contextual; Members hub (Users + Invitations); Alert routing moves to the
Dashboard attention model; topbar notification inbox.
Dependencies: none beyond current code. Highest customer value.

**PHASE 2 — Consolidation wave**
Reports hub (Latest/Generate/Schedule/Recipients/History/Outcomes) absorbing Your
Summary, Monthly Review, HQ Reports, HQ Intelligence and Growth & Issues;
Settings consolidation (Integrations, Notifications + working hours); Activity
retirement (Alerts embedded, Notifications to topbar, Trust & Activity to
Reports proof + support); Plan & Billing hub; Help & Setup hub.
Dependencies: Phase 1 navigation foundation.

**PHASE 3 — Growth, review growth and automation polish**
Ideas & Sources into Google Posts; one-row-one-owner rule for post-type
suggestions; QR readiness recommendation and reminders; team review routine;
lifecycle-aware demo visibility; final Overview retirement cleanup.
Dependencies: Phase 2 Reports hub for the Outcomes move.

---

## 14. ACCEPTED FEATURE LOSS

Explicitly accepted:

1. Standalone Alerts triage page (replaced by Dashboard attention + deep links).
2. Standalone Greplio Notifications page (topbar inbox).
3. Standalone Trust & Activity page (Reports proof + support history).
4. Standalone Advanced Monitoring page (Locations health + support).
5. Standalone Setup & Go-Live module (Locations + Dashboard).
6. Standalone Staff Schedules page (Settings → Notifications → Working hours).
7. Standalone HQ Intelligence nav entry (Reports → All locations).
8. Standalone Location Groups page (Locations → Groups).
9. Standalone Ideas & Sources page (Google Posts → Sources).
10. Standalone Growth & Issues page (Reports → Outcomes).
11. Overview page and its date-range/legend fragments.
12. Demo entry for established paid tenants (lifecycle-gated).

Not accepted: removing any core outcome, weakening approval gates, breaking
tenant/location isolation, duplicating systems, or hiding Reviews/Risk
Alerts/Reportable Reviews/Google Profile Health.

---

## 15. WHAT NOT TO BUILD

- No new reporting engine — compose `weekly_reports` and existing services.
- No second notification system — reuse preferences + delivery + quiet hours.
- No LMS, courses, modules or certificates.
- No chatbot or AI navigation assistant.
- No duplicate team/identity subsystem — reuse SaaSykit + location assignments.
- No duplicate billing lifecycle.
- No new schema for "responsible manager" — it already exists.
- No hourly reporting.
- No merge of Reviews / Risk Alerts / Reportable Reviews / Google Profile Health.
- No provider names as customer mental models.

---

## 16. SAFETY

PRODUCT_CODE_CHANGED: NO
NAVIGATION_CHANGED: NO
DATABASE_SCHEMA_CHANGED: NO
MIGRATIONS_RUN: 0
AI_CALLS: 0
PROVIDER_CALLS: 0
EXTERNAL_WRITES: 0

NEXT: STOP. HUMAN APPROVAL REQUIRED BEFORE IMPLEMENTATION.
