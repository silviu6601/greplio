# R2 implementation notes

## Claiming the anonymous audit

The pre-login connected audit is short-lived and intentionally not attached to
a user. `FreeAuditClaimService` runs after registration and creates a tenant
`Location` bound to the same `bundle_team_id`, then records `tenant_id` and
`location_id` on the connection. This is the exact-location authorized claim
that turns a share link into manageable customer data without giving the share
link management rights.

## Remembering decisions

The existing `GrowthOpportunityEngine` persists owner decisions with tenant,
location and team scope. The claim step re-runs `refreshGrowthOpportunities`
with the claimed tenant and location, so decisions and opportunities are
available in the authenticated Profile Growth Plan.

## Safe service diff

`GrowthActionBridge::prepareService` already creates one exact, versioned
`BusinessAction` for a confirmed service. The authenticated page shows the
current and proposed values, requires approval of the exact payload, and keeps
publishing disabled in this environment.

## External limitations

- Live Google OAuth was not available in this environment, so the browser
  screenshots use a simulated connected location and are labelled as such.
- DEV deployment and signed `dev.greplio.com` delivery remain unavailable.
- Real live GBP mutation remains R3; no external publishing was attempted.
