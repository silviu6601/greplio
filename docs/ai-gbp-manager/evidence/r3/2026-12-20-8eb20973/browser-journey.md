# Browser journey — automated operator

## Real DEV (NeoQRcode)

1. Log in with the permanent QA account (credentials kept private).
2. Open the dashboard through the normal authenticated route.
3. Click `Manage location` -> `Profile growth plan` for NeoQRcode.
4. Capture 1440px desktop and 390px mobile, then reload and verify the same
   profile URL persists.

Artifacts: `html/dev-dashboard-*.html`, `html/dev-profile-*.html`,
`screenshots/01-*.jpg`, `screenshots/02-*.jpg`,
`dev-navigation-desktop-1440.json`, `dev-navigation-mobile-390.json`.

## Local simulated connected profile (Radiant)

Baseline services: Drain Cleaning, Emergency Plumbing.

1. Open the Profile Growth Plan through the location menu.
2. Click `Prepare improvement` for Water Heater Repair.
3. Inspect the exact proposed service list.
4. Click `Approve this exact change`.
5. Click `Run simulated execution`.
6. Confirm the verified simulated state, then reload and confirm it persists.

Artifacts: `html/sim-before-prepare.html`, `html/sim-prepared.html`,
`html/sim-approved.html`, `html/sim-verified.html`,
`html/sim-verified-after-reload.html`, matching `screenshots/10-15*.jpg`.

Operator: automated browser. Data classification: `SIMULATED CONNECTED PROFILE`.
