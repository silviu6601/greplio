# Greplio R2 final functional correction evidence

Date: 20 December 2026 · Active release R2 · Candidate delivery is not an
acceptance verdict. Independent ChatGPT review, live Google OAuth, DEV HTTPS
and an observed owner session remain the external gates.

Starting revision: `6d466c0d9db35dc4b7118b6d32be0203a5cc8783`.

Tested implementation revision: `63fe5038` (rebased on `546715dd`).

## Data classification

- **REAL AUTHENTICATED DEV**: `[REDACTED]` through `https://dev.greplio.com/login`,
  tenant `Tom Toe Workspace`, location `NeoQRcode`. Authenticated dashboard,
  real location-menu navigation and profile connection status.
- **SIMULATED CONNECTED PROFILE**: local isolated environment, QA location
  `Radiant Plumbing, Air Conditioning, & Electrical (simulated connection)`,
  used for the ready/prepare/approve and content journeys.
- **REAL AI GENERATION**: one DeepSeek Flash Google post draft generated
  through the centralized AI Brain (prompt version 1, `deepseek-flash`,
  settled cost USD 0.000264).
- **SYNTHETIC REGRESSION FIXTURE**: PHPUnit fixtures for claim, lifecycle,
  approval, budget and content rules.

No live Google write, external publication, customer message, charge or
production change was performed. All HTML exports are sanitized before they
enter the tracked evidence tree; CSRF tokens, Livewire state and private
account identifiers are replaced with `[REDACTED]`.

## What changed in this correction

- R2-F01: shared evidence sanitizer, stricter sensitive-content scan, tests,
  and the previous closure evidence folder was re-sanitized and re-zipped.
- R2-F02: mobile drawer stays below the topbar on every breakpoint; captures
  use fresh mobile contexts and settled resize instead of mid-transition shots.
- R2-F03: DEV and simulated journeys navigate through the real location menu
  (`Manage location` → `Profile growth plan`), with reload persistence and a
  two-location switching capture.
- R2-F04: development hosts (DEV + local QA) now use the shared USD 100/day
  ceiling instead of the legacy USD 30 monthly AI limit. See
  `budget-reconciliation.json`.
- R2-F05: verified profile facts stay visible when AI recommendations fail.
- R2-F06/F07: duplicate service opportunities are superseded across scopes and
  unknown evidence coverage no longer renders as a misleading 0%.
- R2-F08: a stale proposal regenerates in place against changed evidence
  without dropping existing services.
- R2-F09: one genuine saved AI draft, verified after reload.
- R2-F10: DEV HTTPS and navigation verified; deployed revision verification
  remains open (see `RELEASE-CHECKPOINTS.md`).

## Real DEV profile review result

After restarting the DEV queue worker with the shared-budget fix, the
authenticated `NeoQRcode` profile review completed successfully instead of
reporting "Monthly AI budget has been reached". The resulting customer view is
[dev-review-completed.html](html/dev-review-completed.html) with screenshot
[27-dev-review-completed-1440.jpg](screenshots/27-dev-review-completed-1440.jpg).

## Browser evidence index

See [index.html](index.html) and [requirement-matrix.md](requirement-matrix.md).

## Known limitations

- Visual layout judgment is pending an independent vision-capable reviewer;
  the deterministic DOM checks in `sim-mobile-sidebar-state.json` and the
  sanitized HTML are not visual acceptance.
- The real DEV `NeoQRcode` location has one real business; the multi-location
  switching evidence uses the isolated simulated workspace.
- The DEV deployment serves this workspace's application and assets (the
  frontend build and backend messages match the tested revision), but this is
  still an operator observation, not an independent deployed-SHA audit.
