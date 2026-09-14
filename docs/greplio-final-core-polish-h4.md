# Greplio Step24H.4 — Final Core Product Polish

Navigation target reached: **20 visible destinations**.

| # | Item | Status |
| --- | --- | --- |
| 1 | Ideas & Sources → contextual Google Posts → Sources | DONE |
| 2 | Suggestions / Google Posts ownership rule | DONE |
| 3 | Customer-editable report automation (schedule + recipients) | NOT IMPLEMENTED (see §3) |
| 4 | Lightweight Team Review Routine | DONE |
| 5 | Dashboard onboarding vs activation separation | VERIFIED |

---

## 1. Ideas & Sources is contextual

`LocationContentIdeaResource::$shouldRegisterNavigation` now returns false; the
resource keeps its Growth group/label and its route stays routable. Google Posts
header gained a visible **Sources** action linking to it, so the capability is
discoverable from the content workflow it feeds.

## 2. One row, one owner (Suggestions ↔ Google Posts)

Rule enforced:

- **Suggestions owns an opportunity until post preparation begins.**
  `LocationSeoSuggestionResource::getEloquentQuery()` now excludes
  `metadata->prepared_as_post_id`.
- **Google Posts owns it after preparation begins.** `CreateGooglePost`
  (`afterCreate`) marks the source suggestion with
  `metadata.prepared_as_post_id = <new post id>` whenever a post is created from
  an existing suggestion, so the opportunity immediately leaves the Suggestions
  queue and is owned by Google Posts.

Both queues share `LocationSeoSuggestion`; no schema change was needed (the
existing `metadata` JSON column carries the hand-off marker), and no rows are
deleted.

## 3. Report automation — NOT IMPLEMENTED

Status: **blocked in this wave**, deliberately and explicitly.

What exists and is verified: Reports (`/reports`) shows the latest artifact,
history, outcomes, multi-location priorities and delivery rules, and can
generate Daily / Weekly / Monthly / Custom reports on demand using
`ReputationReportService`.

Why customer-editable automation could not ship safely in this turn:

1. It needs a new tenant-scoped `report_schedules` table (tenants have no
   settings column) — schema change.
2. A schedule-aware dispatcher must coordinate with the two canonical
   schedulers (`greplio:send-weekly-reports`, `greplio:monthly-value-review:run`).
   Without explicit skip-guards, an enabled schedule would **double-send**
   report emails, which the requirements forbid.
3. External email recipients need a delivery path outside
   `WeeklyReportDelivery` (whose `user_id` is non-nullable with a
   unique-per-recipient index), plus duplicate-send protection and
   deliverability handling.

Recommended narrow follow-up (single step, no other scope):

- migration `report_schedules` (tenant_id unique, cadence, day_of_week,
  day_of_month, timezone, scope, location_group_id/location_id,
  send_to_responsible_people, extra_recipients JSON, is_enabled,
  last_dispatched_period, last_dispatched_at, created_by_user_id);
- `ReportSchedule` model + `ReportScheduleService` (due calculation with
  timezone, human-readable cadence, period keys);
- command `greplio:reports:dispatch-schedules` reusing `ReputationReportService`
  and `WeeklyReportDeliveryService` (unique recipient index already prevents
  duplicate team deliveries) + a report-only external email path;
- skip-guards in the canonical weekly/monthly dispatchers for tenants with an
  enabled schedule;
- tests: due/idempotency (same period dispatched once), timezone correctness,
  tenant isolation, recipient scoping, external email validation, no duplicate
  sends on retry.

## 4. Team Review Routine (implemented)

- Per-location opt-in: `team_review_routines` (tenant_id, location_id unique,
  is_enabled, created_by_user_id). One minimal table; no delivery schema.
- UI: Locations row action **Review reminders** with a single toggle
  (review-management permission, tenant-scoped).
- Command `greplio:team-review-routine:dispatch`, scheduled daily at 06:30:
  - only for enabled routines at ACTIVE locations;
  - only when at least one assigned staff member is scheduled to work that day
    (`StaffWorkingSchedule` day flags, location timezone);
  - only when an assigned person has `receives_alerts`;
  - one short reminder with the location's review link (or a "create a QR
    review sign" message when no link exists);
  - delivered through the canonical alert/notification pipeline
    (`GreplioAlertService::createCustomAlert`), so notification preferences,
    quiet hours and working-hours gating already apply;
  - idempotent: the alert key is `team_review_routine:{location}:{working date}`,
    and alerts are created with `firstOrCreate`, so a second run the same day
    creates nothing (verified by test).
- No LMS, no courses, no new notification system, no new navigation
  destination.

## 5. Dashboard onboarding vs activation — verified distinct

- Workspace onboarding card (`data-greplio-getting-started-card`): "Setup
  required" + "Setup progress" checklist for configuring Greplio.
- Location activation card (`data-greplio-activation-card`): "Activate" for the
  first location that is not activation-ready, with Connect Google /
  responsible person / QR guidance, and it disappears once every location is
  ready.

The activation card is also registered in the Dashboard page widget list (it
previously existed but was never rendered, because the Dashboard page overrides
the panel widget list). Tests assert exactly one of each card on a new tenant
and that a fully activated tenant sees no first-time activation.

---

## Navigation (20)

```
Dashboard
Locations
REPUTATION        Reviews · Risk Alerts · Reportable Reviews · Google Profile Health
GROWTH            Google Posts · Local Visibility · Suggestions
GET MORE REVIEWS  QR Review Assets · Review Requests
REPORTS           Reports
TEAM              Members · Staff Tasks
SETTINGS          Integrations · Brand Voice · Autonomy · Notifications
ACCOUNT           Plan & Billing
HELP              Help & Setup
```

Ideas & Sources route (`/location-content-ideas`) remains routable and is
reachable from Google Posts → Sources.

## Safety

DATABASE_SCHEMA_CHANGED: YES — one table only
(`team_review_routines`, tenant-scoped, opt-in). MIGRATIONS: 1.
PAGE_RENDER_AI_CALLS: 0 · PAGE_RENDER_PROVIDER_CALLS: 0 · REAL_EXTERNAL_WRITES: 0.
