# Greplio R2 final functional closure evidence

Date: 20 December 2026 · Active release R2

This package is the consolidated R2 closure. It does not award acceptance;
independent ChatGPT review, live Google OAuth, DEV HTTPS, and an observed owner
session remain the external gates.

Tested implementation revision: `0cbb4630ec98e06928b5303e1cc8e5817c04b803`.

## Data classification

- **REAL AUTHENTICATED DEV**: `tomtoe6600@gmail.com` through
  `https://dev.greplio.com/login`, tenant `Tom Toe Workspace`, location
  `NeoQRcode` (Google location id ends in `929`) — authenticated dashboard,
  location selection and profile connection status.
- **SIMULATED CONNECTED PROFILE**: local isolated environment, QA location
  `Radiant Plumbing, Air Conditioning, & Electrical (simulated connection)`,
  used for the ready/prepare/approve browser journey because the live DEV
  location's profile review is blocked by the monthly AI budget.
- **SYNTHETIC REGRESSION FIXTURE**: PHPUnit fixtures for claim, lifecycle,
  approval and content rules.

No live Google write, external publication, customer message, charge, or
production change was performed.

## Browser evidence

Desktop is 1440px and mobile is 390px. HTML is application-rendered and was
not hand-edited.

| # | State | Desktop | Mobile | HTML |
| --- | --- | --- | --- | --- |
| 01 | Login page (real DEV) | screenshots/01-login-desktop-1440.jpg | screenshots/01-login-mobile-390.jpg | html/dev-login.html |
| 02 | Authenticated dashboard (real DEV) | screenshots/02-dashboard-desktop-1440.jpg | screenshots/02-dashboard-mobile-390.jpg | html/dev-dashboard.html |
| 03 | Business/location selection (real DEV) | screenshots/03-location-selection-desktop-1440.jpg | — | html/dev-location-selection.html |
| 04 | Profile connection status (real DEV) | screenshots/04-profile-connection-status-desktop-1440.jpg | screenshots/04-profile-connection-status-mobile-390.jpg | html/dev-profile-status.html |
| 05 | Ready to prepare, no duplicate (simulated) | screenshots/05-sim-ready-to-prepare-desktop-1440.jpg | screenshots/05-sim-ready-to-prepare-mobile-390.jpg | html/sim-ready-to-prepare.html |
| 06 | Prepared for approval (simulated) | screenshots/06-sim-prepared-desktop-1440.jpg | — | html/sim-prepared.html |
| 07 | Approved + manual handoff (simulated) | screenshots/07-sim-approved-desktop-1440.jpg | screenshots/07-sim-approved-mobile-390.jpg | html/sim-approved.html |

The simulated journey clicked the rendered "Prepare improvement" and
"Approve this exact change" controls, waited for the state to change, and then
captured the resulting application HTML.

## Deterministic tests

- R2 targeted regression: 54 tests, 164 assertions.
- AI manager dashboard focused: 2 tests, 12 assertions.
- Full application suite: 1016 passed, 1 known unrelated MetricServiceTest
  ARPU baseline failure (see BASELINE-TESTS.md).

The reported counts above are generated from the delivered logs in
`test-logs/`.

## Known limitations

- The real DEV location has a completed Google connection but its profile
  review is blocked by "Monthly AI budget has been reached"; the DEV profile
  page records this truthfully. The complete ready/prepare/approve journey is
  therefore demonstrated against the clearly labelled simulated connected
  location.
- Visual layout review requires an independent vision-capable reviewer.
  DOM and rendered HTML checks alone are not visual acceptance.
