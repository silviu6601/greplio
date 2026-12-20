# J1 UX reset — evidence

Tested application revision: `87cc9b07345501e7ac785460c9e1376c2db94985`
Branch: `refactor/ai-gbp-manager`
Environment: local application (`127.0.0.1:8010`) with real DataForSEO and AI Brain calls.
Operator: automated browser (Playwright). Data source: live provider + AI Brain.
Business: Radiant Plumbing, Air Conditioning, & Electrical (retained genuine identity).
Date: 21 Dec 2026 (Europe/Bucharest).

## What was implemented

- Greplio-specific public homepage with two acquisition actions and no SaaSykit
  boilerplate, demo revenue, or fake testimonials.
- Four-step public audit journey (find business, review search focus, analyze,
  view report) rendering one primary step at a time.
- New `ProspectAuditDraft` model and `DiscoverSearchFocusJob` for asynchronous
  step-2 keyword/demand discovery with editable keywords and geographic area.
- Real provider/AI keyword discovery shown before analysis; the full report
  reuses that portfolio instead of paying for demand discovery twice.
- Real queued-worker analysis with persisted, stage-based progress (no timers).
- Dedicated report route with copy-link and PDF controls.

## How to verify

1. `git show 87cc9b07345501e7ac785460c9e1376c2db94985` for the implementation.
2. Open `docs/ai-gbp-manager/j1-ux-reset/prototype.html` for the clickable design.
3. Open `screenshots/` for before/after homepage and all four journey steps at
   1440/390/320/768.
4. Open `exports/radiant-plumbing-air-conditioning-electrical/<uuid>/report.html`
   and `report.pdf` for the application-generated result, and the matching JSON
   files for the sanitized source trace.

## Requirement-to-evidence checklist

| ID | Requirement | Observed result | Evidence | Status |
| --- | --- | --- | --- | --- |
| J1-01 | Homepage removes SaaSykit placeholder content | No "Build your SaaS" / demo revenue / SaaS testimonials | screenshots/home-1440.png, before-home-1440.png | Pass |
| J1-02 | Homepage has two acquisition actions | "Get my free business audit" and "Connect my Google Business Profile" | screenshots/home-1440.png | Pass |
| J1-03 | Step 1: one primary search action, compact identity, Change business | Single search field + Continue; no duplicate confirmation card | screenshots/01-step1-desktop.png | Pass |
| J1-04 | Step 2: asynchronous keyword discovery with editable focus | Real DataForSEO demand and AI-classified keywords appeared; editable | screenshots/03-step2-ready.png, step2-text-1440.txt | Pass |
| J1-05 | Step 3: real queued analysis with backend-driven progress | Persisted stages queued → constructing report | screenshots/04-step3-running.png, exports/*/search-demand.json | Pass |
| J1-06 | Step 4: dedicated report with copy-link and PDF | Report route shows identity, top opportunities, copy/PDF controls | screenshots/06-report-1440.png, exports/*/report.html, report.pdf | Pass |
| J1-07 | No duplicate paid demand discovery | Preliminary portfolio reused by full build | search-demand.json, costs.json | Pass |
| J1-08 | Responsive 320/390/768/1440 | Captured at all four widths without console errors | screenshots/* | Pass |
| J1-09 | Automated tests | 4 new tests + 26 existing prospect tests pass | test logs below | Pass |

## Costs

- Provider (DataForSEO) settled for the verified report: USD 0.6648.
- AI settled for the verified run: USD 0.008108 (prioritization; additional
  keyword/classification AI is recorded in the export `costs.json`).
- Total well below the shared USD 100/day testing ceiling.

## Test logs

- `php artisan test --compact tests/Feature/ProspectAuditJourneyTest.php`:
  4 passed (18 assertions).
- `php artisan test --compact tests/Feature/ProspectIntelligenceTest.php`:
  26 passed (165 assertions).

## Remaining external gates

- DEV deployment and signed HTTPS download URL remain unavailable; the
  implementation and browser evidence were produced locally.
- Independent visual review is required (ChatGPT reviewer); no self-acceptance.
- Live Google OAuth connected flow was not exercised; the connected path keeps
  its existing simulated-connection QA.
- A fresh previously-unseen business was not run in this turn; the retained
  genuine Radiant identity was used to validate the new journey.

