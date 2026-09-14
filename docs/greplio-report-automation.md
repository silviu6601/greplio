# Greplio Report Automation (Step 24H.4.1)

Customer-editable automatic reports inside the existing **Reports** destination.
No new sidebar entry, no second report engine: this layer only decides WHEN,
WHAT, SCOPE and WHO, then reuses the canonical generator and delivery services.

## Cadence → report artifact mapping

| Cadence | Customer label | Canonical artifact |
| --- | --- | --- |
| daily | Daily | `ReputationReportService::generateDailyReport` |
| weekly | Weekly | `ReputationReportService::generateWeeklyReport` |
| monthly | Monthly | `ReputationReportService::generateMonthlyReport` |
| custom | Selected weekdays | weekly artifact for the current week (refreshed on each selected weekday) |

No hourly/minute cadence, no cron expressions, and no arbitrary
cadence/artifact combinations.

## Scope

- **All locations** (default).
- **One location** (shown only when the tenant has more than one accessible
  location).
- **A location group** (shown only when groups exist and the tenant has more
  than one accessible location).

Every scope is intersected with what the tenant — and, when applicable, the
acting user — may access. Inactive or deleted targets never fall back
elsewhere: the occurrence is recorded as `skipped` with a reason.

## Timezone

The schedule stores the tenant's **business timezone** (first location timezone,
else `app.timezone`). The customer chooses a local send time; the runner runs
hourly and compares against the schedule's local clock. Tests cover the
UTC↔Europe/Bucharest boundary so local time is never treated as server UTC.

## Recipients

1. **People responsible for the scope** (`include_responsible_people`, default
   on) — users whose location assignment has `receives_reports`.
2. **Selected workspace members** — chosen in the schedule form.
3. **External report-only email addresses** — never a user, member, contact,
   lead or subscriber; no access is granted and no invited account is created.

Email normalization + deduplication: every recipient address is lowercased and
trimmed, so a member and an external address with the same inbox receive exactly
one copy per report occurrence. Invalid addresses are ignored at save time.

External emails reuse the canonical report rendering (`HqReportMail` with the
same PDF pipeline as internal delivery), so recipients receive no authenticated
links and no unrelated tenant data. Delivery is refused for demo tenants via the
existing demo guard.

## Persistence (3 tables, one migration)

| Table | Purpose | Key constraints |
| --- | --- | --- |
| `report_schedules` | tenant, creator, cadence, weekdays/day_of_week/day_of_month, send_time, timezone, scope_type, scope target, include_responsible_people, is_enabled | FK tenant cascade, FK creator nullOnDelete, FK group/location nullOnDelete, index (tenant_id, is_enabled) |
| `report_schedule_recipients` | member (`user_id`) or external (`email`) recipient | unique (report_schedule_id, recipient_key) |
| `report_schedule_occurrences` | occurrence ledger: key, status, generated report, delivered recipients, error, timestamps | **unique (report_schedule_id, occurrence_key)** |

## Idempotence and retry safety

- **Occurrence**: `occurrenceKey()` is stable per cadence (`D2026-09-14`,
  `W2026-W38`, `M2026-09`). The runner uses `firstOrCreate` on
  (schedule, occurrence) and the database unique index is the real guard, so a
  second command run, a queue retry, a worker restart or two racing workers can
  never execute the same occurrence twice. Completed/skipped occurrences
  short-circuit.
- **Recipient**: `delivered_recipients` persists the normalized addresses that
  already succeeded. A retry only attempts recipients that have not succeeded —
  recipient A is never re-emailed because recipient B failed.
- **Internal recipients**: `WeeklyReportDelivery` keeps its own
  unique (report, user, channel) row, so internal delivery is duplicate-proof at
  the database level too.

## Legacy default behavior and duplicate guards

| Tenant state | Behavior |
| --- | --- |
| No enabled customer schedule | Unchanged legacy behavior: weekly report email on Mondays, monthly review notification on the first day. |
| Enabled weekly or selected-weekday schedule | The legacy weekly **delivery** is suppressed for that tenant (`hasEnabledOverlappingSchedule(WEEKLY)`); generation is untouched. |
| Enabled monthly schedule | The legacy monthly **notification** is suppressed; monthly review generation continues (`notifyReviewReady` returns false). |
| All customer schedules disabled or deleted | Legacy weekly/monthly delivery resumes automatically. |

Generation and delivery are deliberately separate: suppression only removes the
duplicate email/notification, never the canonical report artifact.

## Customer UI

Reports → **Automatic reports**:

- empty state explains the real default (“Greplio currently sends the standard
  weekly and monthly reports…”) and that deleting all custom schedules resumes
  those defaults;
- each row shows report type, scope, human-readable “when” (e.g. *Every Monday
  at 08:00 Europe/Bucharest*), recipient count, next delivery and status;
- actions: **Edit**, **Enable/Disable**, **Delete** (with confirmation);
- **Add automatic report** is a header action with a plain-language form
  (What should Greplio send? Which locations? How often? What time? Who should
  receive it?) and a live human-readable summary in the modal description.

Scheduled reports land in the canonical Reports **History** — no second history
product. Operators can diagnose state through the occurrence ledger
(`pending/generated/delivered/partial/failed/skipped` + `error_message`).

## Authorization

Creating, editing, enabling, disabling and deleting schedules requires the
existing report-management permission (`PERMISSION_MANAGE_REVIEWS`); viewing
Reports keeps the existing `PERMISSION_VIEW_REVIEWS` requirement. No new
permissions subsystem.
