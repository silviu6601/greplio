# Greplio R2 final safety gate evidence

Date: 20 December 2026 · Active release R2 · This is the bounded safety and
functional gate before R3. It is not an acceptance verdict.

Starting revision: `bb60d3d3792a49fbbf382f81c0564032b7a4aab9`.

## Data classification

- **REAL AUTHENTICATED DEV**: `[REDACTED]` on `https://dev.greplio.com`, tenant
  `Tom Toe Workspace`, location `NeoQRcode`. Desktop and fresh mobile captures.
- **SIMULATED CONNECTED PROFILE**: isolated QA location `Radiant Plumbing, Air
  Conditioning, & Electrical (simulated connection)` for the stale-proposal and
  duplicate-draft workflows.
- **SYNTHETIC REGRESSION FIXTURE**: PHPUnit fixtures.

No live Google write, external publication, customer message, charge or
production change was performed.

## What changed

- **R2-G1 secure budget activation**: `TestingSpend` now depends only on the
  trusted deployment tier (`GREPLIO_DEPLOYMENT_TIER`) and never on HTTP Host or
  forwarded headers. Negative tests cover production tier with spoofed
  dev/localhost headers.
- **R2-G2 reset-command guard**: `r2:reset-simulated` and the new
  `r2:simulate-provider-change` refuse outside a development deployment and
  require the isolated `simulated-team-` QA identity before any deletion.
- **R2-G3 lifecycle states**: the profile at-a-glance summary is now derived
  from authoritative action/opportunity state, so "prepared" is never claimed
  while the page still offers "Prepare improvement".
- **R2-G4 content duplicate prevention**: topics with an existing draft show a
  "Draft saved" state and repeated generation returns the existing item without
  a second paid AI call.
- **R2-G5 stale recovery in browser**: prepare → provider change → stale
  rejection → regenerate (four services preserved) → approve → reload
  persistence, captured end to end.
- **R2-G6 real DEV desktop and mobile**: fresh 390px mobile session, sidebar
  initially closed, completed `NeoQRcode` review visible; the served DEV theme
  asset matches the tested local build.
- **R2-G7 R3 provider capability matrix**: [R3-PROVIDER-CAPABILITY-MATRIX.md](../../R3-PROVIDER-CAPABILITY-MATRIX.md).

## Browser evidence

See [index.html](index.html). The stale-recovery state transitions are in
[state/stale-recovery-final-state.json](state/stale-recovery-final-state.json)
and the DEV application identity check in
[state/dev-application-identity.json](state/dev-application-identity.json).

## Known limitations

- The 320-search demand shown for the simulated Water Heater Repair topic is a
  synthetic fixture value, not a fresh provider measurement.
- Visual layout judgment remains with an independent vision-capable reviewer.
- Live Google OAuth writes, provider read-back and an observed owner session
  remain the R3 gates.
