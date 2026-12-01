# Phase 2 — Communication identity + onboarding and Google connection

Date: 2026-11-30. Status: **functional requirements 1–9 implemented and
verified; live Google OAuth qualification remains blocked on account-owner
participation. Phase 2 is not yet complete.** No production data was deleted
and no public post, reply, email or SMS was sent.

## Product identity and voice

Greplio is a personal, proactive, done-for-you AI growth manager for Google
Business Profile. The canonical rule is
`COMMUNICATION-PRINCIPLES.md`: when the manager speaks to a customer it uses
first person ("I", "I've", "I'll"), addresses the customer as "you"/"your",
and stays personal, concise, honest and clearly AI. It never claims unverified
completion and never guarantees rankings, reviews or growth. Public Google
posts and review replies use the customer's business voice.

The rule is now part of the Definition of Done in `AGENTS.md` and `CLAUDE.md`,
with a reference to the canonical spec rather than duplicated examples.

## Welcome screen

The dashboard welcome uses the approved copy exactly:

- **Welcome to Greplio!**
- I'm your AI growth manager for Google Business Profile.
- I'll help you rank higher on Google, get more genuine reviews and grow your
  business while you focus on what you do best.
- Primary action: **Connect Google Business Profile**

The duplicate page heading is suppressed, leaving one visible `<h1>`. The
layout uses existing Filament primary colours and components, with wider
desktop spacing (`max-w-2xl`, generous vertical rhythm) and a mobile-first
full-width button. Tenants with locations see a simple location list in the
manager's voice and a connection action for unconnected locations.

## Admin AI Brain

`Communication & Engagement Intelligence` is registered in the shared feature
registry (`communication_engagement`, planned). Its scope covers effective
communication, personalisation, engagement, notification effectiveness and
fatigue, clear actions, brand consistency, customer psychology/usability and
localisation. UI/UX & Accessibility Intelligence is registered alongside it.
The registry now contains 14 modules; the prompt table remains empty because no
production AI prompt exists yet.

## Shared design system

`DESIGN-SYSTEM.md` records the final scoped design decision: public,
authentication and admin retain the original SaaSykit/Filament palette, while
the customer dashboard registers a native Filament teal action palette derived
from `#00C9B5`. Primary buttons use dark teal text, lighter teal hover states,
visible focus and native disabled opacity; relevant dashboard action icons use
accessible palette shades. All text-bearing buttons use weight 700.
Semantic roles remain centralized in `resources/css/greplio-ui.css`, using
native SaaSykit/Filament components. Verification covers
320/390/768/1440, light/dark rendering, hover/focus, contrast, touch targets and
real interactions. The UI/UX & Accessibility module is registered in the same
AI Brain registry, and both `AGENTS.md` and `CLAUDE.md` reference the canonical
UI specification in their Definition of Done.

## Onboarding and Google Business Profile connection

The Google-first Phase 2 flow is implemented:

1. **Connect Google Business Profile** — the dashboard creates a
   tenant/user-scoped pending setup and one isolated bundle.social team, then
   redirects through the direct Google OAuth custom UI flow.
2. **Google authorization** — bundle.social owns Google OAuth and tokens.
   Google handles sign-in, permission and account screens.
3. **Reconcile** — the authenticated callback reads the connected Google account,
   verifies its type/team and maps `externalId` to exactly one returned channel.
4. **Complete automatically** — Greplio imports that verified location, assigns
   the creator as manager and returns directly to locations with inline success.
   When no target is selected, the customer chooses from authorized businesses
   on Greplio's native radio page. A single eligible business needs no redundant
   radio step.
5. **Resume or cancel** — “Finish later” preserves the pending setup for later;
   confirmed cancellation cleans up the isolated remote team when present.

Provider calls happen only on explicit customer actions (connect/check/select)
or the OAuth callback — never while rendering a page. Errors use clear,
non-technical first-person messages. Tenant and location authorization is
checked on every page/action/callback; no OAuth token is stored by Greplio.

Location create, connect/changing and assignment permissions are enforced
server-side. Location managers can connect or disconnect their assigned
locations; viewers are read-only. Workspace admins can assign manager/viewer
access and remove locations through confirmed customer actions.

New locations reject a Google Business Profile already connected elsewhere in
Greplio. Pending setup creation and channel selection are lock-protected and
idempotent.

## bundle.social contract used

Verified against the current official docs (`info.bundle.social`):

- `POST /api/v1/team/` — create the per-location isolated team.
- `POST /api/v1/social-account/connect` — direct Google OAuth URL for
  `GOOGLE_BUSINESS`.
- `POST /api/v1/social-account/set-channel` — select the verified Google
  location when the provider returns no preselected target.
- `GET /api/v1/social-account/by-type?teamId&type=GOOGLE_BUSINESS` — connected
  account and its Google location `channels`.
- `DELETE /api/v1/social-account/disconnect` — disconnect the Google account
  while retaining the local location and isolated team for reconnect.
- `DELETE /api/v1/team/{id}` — clean up an intentionally cancelled/removed
  isolated team.

Authentication uses `x-api-key` server-side. No webhook dependency is
introduced; state is reconciled explicitly as required by the project rules.

## Data model

`locations` contains the connected remote ids and Google display metadata.
`location_onboardings` stores a tenant/user-scoped pending Google setup and its
isolated team before a real location exists. A lookup index supports duplicate
Google-location detection.

## Test-account permissions and initialization

The preserved account's workspace membership had survived the Phase 1 cleanup,
but its `tenant_user` pivot had no role and therefore no permissions. The
workspace's legacy `created_by` value was also null. The global tenant `admin`
role and all 30 tenant permissions were otherwise healthy.

Forward repair migrations now restore missing owner roles from either
`created_by` or the unambiguous legacy single-member workspace shape. The
preserved account has been corrected in `greplio_clean`: tenant-admin role,
30 tenant permissions, default workspace, no platform super-admin privilege,
and the original password hash unchanged.

New registrations now create a default business workspace automatically and
assign the tenant creator role inside a transaction. If role assignment fails,
the workspace creation rolls back. Registration through a pending invitation
skips unrelated owner-workspace creation and retains the invited role.

The full detail and acceptance matrix are in
`PHASE-2-ACCOUNT-ACCEPTANCE.md`.

## Phase 1 → Phase 2 measurements

| Metric | Phase 1 | Phase 2 |
| --- | ---: | ---: |
| Application PHP files | 481 | 493 |
| Application lines of code | 35,760 | 37,678 |
| Migrations | 91 | 96 |
| Test files | 78 | 84 |
| Tests | 415 | 505 |
| Dev database tables | 75 | 76 |
| Scheduled commands | 5 | 5 |

## Verification

- `php artisan test --compact`: **505 passed, 0 failed, 0 risky** (1,966
  assertions, 58.72s).
- Responsive Chromium: 59 views and 67 interactions across 320/390/768/1440,
  including Google-first onboarding, resume/cancel and dark modes.
- Preserved-account Chromium: 10 views and 9 interactions covering onboarding,
  resume/cancel, management icons, removal confirmation/cancellation, disconnect
  and final welcome restoration.
- Functional management Chromium: 5 views and 7 interactions.
- 0 overflow, 0 console errors, 0 page errors and 0 CSP violations.
- Exact welcome copy, one `<h1>` and one primary action are asserted in the
  browser audit.
- Provider tests use `Http::fake`; no external OAuth, team creation or Google
  call is made by the test suite.
- Live non-destructive bundle.social health and authenticated team listing
  succeeded; no write or OAuth session was performed.

See `PHASE-2-FUNCTIONAL-VERIFICATION.md` for the requirement-by-requirement
acceptance matrix and `REVIEW-INDEX.md` for direct evidence.

## Known limitations

- Live Google OAuth and channel selection still require an approved test account
  owner to complete Google consent. The API contract and all surrounding flows
  are covered by automated tests.
- Google Business Profile review/post discovery is not part of this slice.
- The AI Brain research/evaluation/activation pipeline remains future work;
  only the registry and prompt transparency foundation exist.
- The exposed legacy `.env.save` remains in Git history; owner-led rotation and
  history remediation are still deferred.

The preserved development test account now has one workspace and zero
locations, so it presents the fresh welcome experience. Four unconnected QA
locations from earlier browser passes were removed from the isolated
`greplio_clean` database; the user and password hash were preserved.
