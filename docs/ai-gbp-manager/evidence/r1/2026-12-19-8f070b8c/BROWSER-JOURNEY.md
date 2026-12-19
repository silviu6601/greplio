# Browser interaction evidence

Operator: Codex implementation agent using an automated headless Chromium
browser (Playwright). No genuine business owner participated.

## Local application

- URL: `http://127.0.0.1:8003`
- Revision at capture time:
  `aaa5699dc14b70e1d292aa1d3c8c4f4aada7ca06`

## What was actually observed

1. `search-screen-1440.jpg` and `search-screen-390.jpg`
   - The public no-login page at `/free-business-analysis` rendered with the
     Google Places search field, the "Get my free audit" button and the
     "Connect Google Business Profile" button.
2. Business-search autocomplete
   - The Google Maps JavaScript API loaded and the component's autocomplete
     initialized, but Google returned zero Places suggestions in this
     headless local environment. Therefore no real suggestion click could be
     captured. This is a local browser/provider limitation, not a
     DataForSEO budget reservation or an application crash.
3. `report-open-1440.jpg`
   - The Roto-Rooter report opened through the normal public route
     `/prospect/report/{token}` and rendered 26 sections and 8 expandable
     details.
4. `expanded-evidence-1440.jpg`
   - The first expandable evidence detail was opened and displayed.
5. `calculator-interaction-1440.jpg`
   - The break-even calculator inputs were changed to an illustrative
     `$500` customer value and `3` customers per month. The page computed and
     displayed the additional monthly and annual revenue illustration.
6. `cta-destination-1440.jpg`
   - Shows the visible "Get started with Greplio" CTA in the report.

## CTA destination verification

The report CTA is a CSRF-protected POST to
`/prospect/report/{token}/continue` (`prospect-reports.convert`). A direct
HTTP POST without a valid CSRF token returns 419 as expected. With a valid
session, the controller stores the conversion context and redirects to
`plan.start`; `plan.start` then redirects to the registration route:

```text
POST /prospect/report/{token}/continue
302 Location: /plan/start
GET  /plan/start
302 Location: https://127.0.0.1:8003/register
```

The headless browser attempt ended on a Chrome error page because the local
artisan server does not serve the forced HTTPS registration URL. The
server-side redirect chain above was verified independently with curl. In a
real HTTPS deployment the CTA lands on the registration page.

## Data provenance

- Search screen: live local application, no paid provider call.
- Report screenshots: retained real provider evidence rendered by the local
  application.
- No fresh DataForSEO, no AI generation and no paid provider call were
  performed for this evidence set.
