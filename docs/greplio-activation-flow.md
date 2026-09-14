# Greplio Activation Flow (Step 24H.1)

Customer-facing first-time flow. No provider names, no queue or task jargon.

```
ADD LOCATION
  → Greplio is starting monitoring
  → CONNECT GOOGLE
  → CONFIRM RESPONSIBLE PERSON
  → CREATE QR REVIEW SIGN   (recommended, never required)
  → GO LIVE
```

## Where each step lives

| Step | Surface | Notes |
| --- | --- | --- |
| Add location | Locations (existing Google discovery flow) | Unchanged; monitoring continues automatically in the background |
| Monitoring | Locations table + location Activation card | Customer copy: "Greplio is starting monitoring" |
| Connect Google | Location Activation card → Connect Google | Existing per-location connection + reconciliation; copy describes the outcome ("publish approved replies and posts") |
| Responsible person | Location Activation card + `Responsible person` header action | Reuses `LocationUserAssignment`; defaults to the workspace owner |
| QR review sign | Location Activation card "Recommended" block + location table "Next step" | Deep-links into the existing QR asset create form with the location preselected (`?location_id=`) |
| Go live | Existing readiness + activation | Required conditions unchanged |

## Location readiness grammar

One glance per location. Five customer-facing states, no internal provider
state:

| State | Meaning | Typical reason shown |
| --- | --- | --- |
| Ready | Required steps complete | "This location is set up and monitored." |
| Needs setup | A required step is missing | "Connect Google" · "Responsible person missing" |
| Waiting for data | Connected, first sync not complete | "Waiting for the first review data" |
| Connection issue | Google connection blocked/failed | connection reason |
| Paused | Location is not active | "This location is paused." |

Implementation: `App\Services\Greplio\Activation\LocationActivationSummaryService`
wraps the existing `GreplioGoLiveReadinessService` dimensions and the existing
responsibility records. Read-only: no writes, no provider calls, no AI calls on
render.

## Required vs recommended vs optional

- **Required** (blockers, unchanged): location exists, Google connection ready,
  review data available, responsible person resolved, background jobs ready.
- **Recommended** (never a blocker): create a QR review sign.
- **Optional**: review request campaign readiness, notification recipients,
  advanced configuration.

QR is deliberately non-blocking: online-only, B2B, clinical or back-of-house
locations may have no natural scan moment.

## Responsible person

- Data: `LocationUserAssignment` (`assignment_role`, `receives_alerts`,
  `receives_tasks`, `receives_reports`, `is_primary`). No new schema.
- Default resolution: tenant default operations owner → location manager →
  workspace admin with review-management permission (existing readiness rule).
- Solo workspaces therefore resolve automatically to the owner.
- Multiple responsible people are supported through the existing flags; one may
  be primary, and assigning a new primary clears the previous one.
- Routing is unchanged: alerts → `receives_alerts`, tasks → `receives_tasks`,
  reports → `receives_reports`.
- Managed from the location page: `Responsible person` header action, plus the
  existing "Assigned Staff" relation manager.

## Dashboard lifecycle behavior

`GreplioActivationStatusWidget` shows a compact activation card for the first
location that still needs activation:

- title "Finish setting up Greplio" + the location name
- customer-facing status and reasons
- required checklist
- one primary CTA (the next incomplete step)
- a "Recommended: Create a QR review sign" line when no asset exists

It disappears automatically once every accessible location is ready. It never
turns the Dashboard into a wizard, and it does not replace the existing
onboarding widget.

## Setup & Go-Live parity ledger

Setup & Go-Live stays a visible destination in this phase because several
functions have no safe replacement yet.

| Function | New home | Preserved | Discoverable | Status |
| --- | --- | --- | --- | --- |
| Portfolio readiness overview | Locations (per-location status + readiness) | Yes | Yes | Parity reached per location |
| Location readiness details | Location Activation card | Yes | Yes | Parity reached |
| Responsible owner assignment | Location `Responsible person` action + Members | Yes | Yes | Parity reached |
| Notification setup | Settings → Notifications | Yes | Yes | Parity reached |
| External review source readiness | Integrations / Review Sources | Partly | Yes | Follow-up in Phase 2 |
| Automation posture | Settings → Autonomy | Yes | Yes | Parity reached |
| Owner/organization profile apply | none yet | No | No | BLOCKED_FOR_NAV_RETIREMENT |
| Bulk location import | none yet | No | No | BLOCKED_FOR_NAV_RETIREMENT |
| Activation action (go live) | none yet | No | No | BLOCKED_FOR_NAV_RETIREMENT |

Conclusion: `SETUP_GO_LIVE_NAV_VISIBLE: YES` until bulk import, profile apply
and the activation action have contextual homes. No navigation change was made
in this phase.

## Safety

- No new schema, no migrations.
- No provider calls, AI calls or external writes on render or in QA.
- Tenant/location isolation preserved: assignment writes reject users outside
  the tenant; the QR deep-link only prefills locations the user can access.
- Approval boundaries unchanged: replies, posts and campaigns still require a
  human decision.
