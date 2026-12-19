---
name: greplio-browser-qa
description: Use to exercise Greplio in a real browser with Playwright, capture screenshots, traces, videos, console errors and failed requests, and run deterministic functional checks.
license: MIT
metadata:
  author: greplio
---

# Greplio browser QA

Use the real application, not fixtures, for browser checks.

## Activation

Use for login/navigation, form completion, state persistence, responsive layouts, screenshots,
traces, videos and console/network error inspection.

## Responsibilities

- Load credentials from the gitignored `.env.playwright`; never commit them.
- Run a local app server with HTTP-safe overrides:
  `APP_URL=http://127.0.0.1:8010 SESSION_SECURE_COOKIE=false php artisan serve --host=127.0.0.1 --port=8010`.
- Use accessible roles/labels for locators; wait for observable state, not fixed sleeps.
- Treat `networkidle` as insufficient for external widgets/Google autocomplete.
- Record missing mandatory routes as blocked or failed; do not silently skip.

## Required inputs

- Base URL and a dedicated test account (user 88 / tenant 44 / location 75 in the local QA DB).

## Expected outputs

- Pass/fail test results plus screenshots, HTML artifacts, traces and console/network logs.

## Failure handling

- If a route is unavailable, record it as blocked; never relabel a failed check as passing.

## Commands

- `npm run qa:smoke` — fast desktop smoke.
- `npm run qa:mobile` — 390/320/768 viewports.
- `npm run qa:acceptance` — desktop + mobile with video/trace on.
- `npm run qa:visual` and `npm run qa:visual:update` — visual regression.

## References

- `playwright.config.ts`
- `tests/e2e/`
