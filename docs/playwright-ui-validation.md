# Playwright UI Validation

End-to-end browser testing and visual screenshots for the Greplio dashboard.

## Setup

```bash
npm run pw:install
```

Installs Chromium and required Linux dependencies.

## Required Environment Variables

Set these before running authenticated tests:

| Variable | Description |
|---|---|
| `PLAYWRIGHT_BASE_URL` | Base URL of the Greplio instance (e.g. `https://dev.greplio.com`) |
| `PLAYWRIGHT_EMAIL` | Login email for authentication |
| `PLAYWRIGHT_PASSWORD` | Login password for authentication |
| `PLAYWRIGHT_TENANT_UUID` | (Optional) Tenant UUID; defaults to demo tenant |
| `PLAYWRIGHT_STORAGE_STATE` | (Optional) Path to reuse stored auth state |

Copy `.env.playwright.example` and fill in your values:

```bash
cp .env.playwright.example .env.playwright
set -a && source .env.playwright && set +a
```

## Running Tests

### Location SEO UI Test

```bash
npm run pw:location-seo
```

Validates the Location SEO Suggestions page:

- Row action menu is flat (no nested dropdowns or overlapping panels)
- Each expected action appears exactly once
- "View action plan" opens a modal without breaking layout
- Desktop and mobile screenshots

### General Page Screenshots

```bash
npm run pw:screenshots
```

Captures desktop and mobile screenshots of known dashboard pages.

### All Playwright Tests

```bash
npm run pw:test
```

### View Report

```bash
npm run pw:report
```

## Output Files

| Path | Contents |
|---|---|
| `storage/app/greplio/exports/playwright-screenshots/` | Timestamped screenshot folders |
| `storage/app/greplio/exports/playwright-results/` | Test artifacts (traces, videos) |
| `storage/app/greplio/exports/playwright-report/` | HTML test report |
| `storage/app/greplio/exports/playwright-auth-state.json` | Reusable auth cookies |

## Never Commit

- `storage/app/greplio/exports/playwright-*` (screenshots, reports, results, auth state)
- `.env.playwright` (credentials)
- Video files (`*.webm`)
- Trace/archive files (`*.zip`)

## Inspecting Menu and Dropdown Bugs

The Location SEO test enforces a flat menu structure:

1. Only one `[role="menu"]` panel is visible at a time.
2. No nested `button[aria-haspopup="menu"]` inside the open menu.
3. Each action label appears exactly once.

If the test fails, inspect the screenshot `location-seo-menu-open.png`.

## Google Write Safety

These tests are read-only. They do not:

- Publish Google posts or updates
- Write to any Google API
- Modify production data
- Click destructive actions

Only screenshots and menu validation are performed.
