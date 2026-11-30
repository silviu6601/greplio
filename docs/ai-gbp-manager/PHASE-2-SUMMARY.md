# Phase 2 — Communication identity + onboarding and Google connection

Date: 2026-11-30. Status: **implemented and verified**. No production data was
deleted and no public post, reply, email or SMS was sent.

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
- Primary action: **Add your first location**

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

`DESIGN-SYSTEM.md` records the Phase 2C turquoise refresh:
`config('app.brand_palette')` and `resources/css/colors.css` define the same
accessible `#00C9B5` palette for public, customer and admin surfaces. Primary
buttons use dark teal text in light and dark modes; links, focus outlines,
selected navigation and active controls use coordinated shades. The existing
purple logo artwork was recolored and legacy purple tokens were removed.
Semantic roles remain centralized in `resources/css/greplio-ui.css`, using
native SaaSykit/Filament components. Verification covers
320/390/768/1440, light/dark rendering, hover/focus, contrast, touch targets and
real interactions. The UI/UX & Accessibility module is registered in the same
AI Brain registry, and both `AGENTS.md` and `CLAUDE.md` reference the canonical
UI specification in their Definition of Done.

## Onboarding and Google Business Profile connection

The approved Phase 2 slice is implemented:

1. **Add location** — `/dashboard/{tenant}/onboarding/location` asks one
   question ("What should I call this location?"), creates a tenant-scoped
   location and assigns the creator as a location manager.
2. **Connect Google** — `/dashboard/{tenant}/onboarding/google/{location}`
   creates one isolated bundle.social team per location and redirects to the
   hosted bundle.social OAuth flow scoped to `GOOGLE_BUSINESS`.
3. **Reconcile** — `/dashboard/{tenant}/google-callback` verifies tenant and
   location access, reads the connected Google account explicitly and lists its
   Google Business locations.
4. **Select** — the customer chooses the matching Google location; Greplio
   stores only the remote account/location ids, name and address and marks the
   location connected.

Provider calls happen only on explicit customer actions (connect/check/select)
or the OAuth callback — never while rendering a page. Errors use clear,
non-technical first-person messages. Tenant and location authorization is
checked on every page/action/callback; no OAuth token is stored by Greplio.

## bundle.social contract used

Verified against the current official docs (`info.bundle.social`):

- `POST /api/v1/team/` — create the per-location isolated team.
- `POST /api/v1/social-account/create-portal-link/` — hosted connect URL for
  `GOOGLE_BUSINESS`.
- `GET /api/v1/social-account/by-type?teamId&type=GOOGLE_BUSINESS` — connected
  account and its Google location `channels`.

Authentication uses `x-api-key` server-side. No webhook dependency is
introduced; state is reconciled explicitly as required by the project rules.

## Data model

`locations` gains: `bundle_team_id` (unique), `google_account_id`,
`google_location_id`, `google_location_name`, `google_location_address`,
`google_connection_status`, `google_connected_at`. No new table and no
`tenant_id` duplication beyond the existing location tenant scope.

## Phase 1 → Phase 2 measurements

| Metric | Phase 1 | Phase 2 |
| --- | ---: | ---: |
| Application PHP files | 481 | 488 |
| Application lines of code | 35,760 | 36,386 |
| Routes | 204 | 207 |
| Migrations | 91 | 92 |
| Test files | 78 | 80 |
| Tests | 415 | 427 |
| Dev database tables | 75 | 75 |
| Scheduled commands | 5 | 5 |

## Verification

- `php artisan test --compact`: **427 passed, 0 failed, 0 risky** (1,072
  assertions, 48.26s).
- Real Chromium at 390px and 1440px: login, registration, updated welcome,
  add-location, Google connection screen and Admin AI Brain — 12 views,
  0 overflow, 0 console errors, 0 page errors, 0 CSP violations.
- Exact welcome copy, one `<h1>` and one primary action are asserted in the
  browser audit.
- Provider tests use `Http::fake`; no external OAuth, team creation or Google
  call is made by the test suite.

See `PHASE-2-VERIFICATION.md` and `REVIEW-INDEX.md` for direct evidence.

## Known limitations

- Live OAuth/team creation was not executed in this environment; the contract
  is covered by faked HTTP tests and must be smoke-tested with an approved
  bundle.social test team before customer onboarding.
- Disconnect/reconnect, location switching and team-to-location assignment are
  deferred.
- Google Business Profile review/post discovery is not part of this slice.
- The AI Brain research/evaluation/activation pipeline remains future work;
  only the registry and prompt transparency foundation exist.
- The exposed legacy `.env.save` remains in Git history; owner-led rotation and
  history remediation are still deferred.

The preserved development test account now has one workspace and zero
locations, so it presents the fresh welcome experience. Four unconnected QA
locations from earlier browser passes were removed from the isolated
`greplio_clean` database; the user and password hash were preserved.
