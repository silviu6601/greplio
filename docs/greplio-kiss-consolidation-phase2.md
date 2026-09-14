# Greplio Step24H.3 — KISS Consolidation Wave (Phase 2)

Customer-facing navigation reduced from **39 → 21** visible destinations by
composing existing functionality into hubs. No feature was rewritten, no data
model merged, no route removed.

---

## Final Step24H.3 navigation (21)

```
Dashboard
Locations

REPUTATION        Reviews · Risk Alerts · Reportable Reviews · Google Profile Health
GROWTH            Google Posts · Local Visibility · Suggestions · Ideas & Sources
GET MORE REVIEWS  QR Review Assets · Review Requests
REPORTS           Reports
TEAM              Members · Staff Tasks
SETTINGS          Integrations · Brand Voice · Autonomy · Notifications
ACCOUNT           Plan & Billing
HELP              Help & Setup
```

Removed groups: Portfolio, Activity, Billing. Added group: Account.
Ideas & Sources intentionally remains in Growth until the next wave.

---

## Hubs

### Reports (`/reports`)
One destination for "what happened, what Greplio prepared, what changed".
Sections: **Latest** (newest artifact, any type), **What changed** (canonical
weekly brief), **Outcomes** (`GrowthAndIssuesSummaryService`), **Multi-location**
(`GreplioHqIntelligenceService`, multi-location only), **History** (recent
artifacts with open links), **Delivery** (current automatic cadence + recipient
rule).
Header action **Generate report** reuses `ReputationReportService`
(Daily / Weekly / Monthly / Custom range × All locations / One location).
Customer-facing type labels map internal `period_type` values:
`weekly`+`customer_weekly` → Weekly, `monthly`+`monthly_value_review`+`first_month`
→ Monthly, `daily` → Daily, `custom` → Custom range.

### Members (`/members`)
One answer to "who has access and what are they responsible for", composing the
existing SaaSykit Users screen and the Invitations resource. Header CTA
`Invite member` when the user may invite. Identity, roles, permissions, location
assignment and invitation lifecycle are unchanged.

### Integrations (`/integrations`)
Two clearly separate jobs: **Customer data sources** and **Review sources**.
The data models are not merged, and per-location Google connection deliberately
stays in Locations (the hub says so explicitly).

### Plan & Billing (`/plan-and-billing`)
Hub over canonical SaaSykit screens: plan/usage, subscription, payments,
orders. No billing lifecycle, route or webhook behaviour changed.

### Help & Setup (`/help-and-setup`)
Getting started (Setup Greplio), How Greplio works, and Explore the demo.
Lifecycle rule: the demo entry is hidden for established live customers and
shown for demo/prospect/trial tenants. Demo guards unchanged.

---

## Compatibility

| Old destination | New customer home | Compatibility |
| --- | --- | --- |
| Your Summary | Reports → Latest | hidden but routable |
| Monthly Review | Reports → History / Latest | hidden but routable |
| HQ Reports | Reports → History + Generate | hidden but routable |
| HQ Intelligence | Reports → Multi-location | hidden but routable |
| Growth & Issues | Reports → Outcomes | hidden but routable |
| Overview | Dashboard | **redirect** to Dashboard |
| Users | Members | hidden but routable |
| Invitations | Members → pending invitations | hidden but routable |
| Staff Schedules | Settings → Notifications → Working hours | hidden but routable |
| Alerts | Dashboard → "View all attention items" | hidden but routable (full workspace) |
| Greplio Notifications | topbar inbox | hidden but routable |
| Trust & Activity | Reports/Dashboard proof + support access | hidden but routable |
| Advanced Monitoring | Locations/Integrations + support | hidden but routable |
| Customer Data Sources | Integrations | hidden but routable |
| Review Sources | Integrations | hidden but routable |
| Plan And Usage / Subscriptions / Payments / Orders | Plan & Billing | hidden but canonical routes retained |
| Setup Greplio / How Greplio Works / Explore the demo | Help & Setup | hidden but routable |
| Location Groups | Locations → Location groups action | hidden but routable |
| Setup & Go-Live (Step 24H.2) | Locations | hidden but routable |

No blind 404s: every hidden route remains routable, and Overview redirects.

---

## Accepted feature loss

- Overview page (matrix, free-form date range, data-source legend) — retired.
- Activity group and its three sidebar entries — replaced by Dashboard /
  topbar / support access.
- Advanced Monitoring as a customer destination.
- Separate billing and help sidebar entries.

## Report scheduling status

`REPORT_SCHEDULE_SCHEMA_REQUIRED: YES`.

Reports currently surfaces the canonical automatic behaviour that already
exists (weekly report every Monday, monthly value review on the first day of
each month, delivery to people with `receives_reports`). Customer-editable
cadence/recipients and additional external email recipients are **not**
implemented in this wave: `tenants` has no settings column, so this needs one
minimal tenant-scoped table plus a schedule-aware command, and external email
delivery needs its own deliverability/duplicate-send testing.

Recommended next step: one narrow step adding
`report_schedules` (tenant-scoped, one row per tenant: cadence, day, enabled,
extra recipient emails, idempotent `last_dispatched_period`) plus a command
that reuses `ReputationReportService` + `WeeklyReportDeliveryService`.

---

## Safety

DATABASE_SCHEMA_CHANGED: NO · MIGRATIONS: 0 · PAGE_RENDER_AI_CALLS: 0 ·
PAGE_RENDER_PROVIDER_CALLS: 0 · REAL_EXTERNAL_WRITES: 0.
