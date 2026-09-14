# Greplio Final Core Product (frozen scope after Step24H.4.1)

## Product

“Grow and protect your business on Google.”

## Navigation — 20 destinations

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

## Core flows

1. **Activation** — Add location → Connect Google → confirm responsible person →
   create QR review sign (recommended) → Go live. Owned by Locations, mirrored as
   a Dashboard onboarding/activation prompt that disappears once complete.
2. **Reputation** — Reviews (reply workflow) with Risk Alerts (triage) and
   Reportable Reviews (policy) as separate, intentional destinations.
3. **Growth** — Google Posts owns publishing; Suggestions owns opportunities
   until a post is prepared, then Google Posts owns the row.
4. **Get more reviews** — QR assets (zero setup) and review requests (campaigns).
5. **Reports** — latest, history, outcomes, multi-location intelligence, and
   customer-editable automatic reports (daily/weekly/monthly/selected weekdays).
6. **Team** — Members (users + invitations) and Staff Tasks; Staff Schedules is
   contextual under Settings → Notifications.
7. **Activity** — Dashboard is the attention surface with a link to the full
   Alerts workspace; the topbar is the notification inbox.

## Safety invariants

- AI replies are drafts only; a human approves and publishes.
- No fake reviews, incentives, review gating or auto-posted AI replies.
- Official Google rating/review counts come from latest Google profile data.
- Tenant and location isolation is preserved everywhere, including report
  scheduling and external email recipients.
- No external sends, provider writes or AI calls happen on page render.

## Report automation

See `docs/greplio-report-automation.md` for cadence mapping, scope rules,
timezone handling, recipient resolution, external email behavior, legacy
duplicate guards, occurrence/recipient idempotence and retry semantics.
