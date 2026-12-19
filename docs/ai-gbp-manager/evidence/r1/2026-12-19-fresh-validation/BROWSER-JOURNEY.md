# Browser journey

Operator: Codex implementation agent using automated Chromium. No genuine
business owner participated.

The live journey used the local development server with `APP_ENV=local` and
`APP_URL=http://127.0.0.1:8003`.

## Observed steps

1. `01-empty-search-1440.jpg` / `01-empty-search-390.jpg`
   - Public audit page rendered without login.
2. `02-autocomplete-suggestions-1440.jpg`
   - Google Places returned a real suggestion for
     "Radiant Plumbing & Air Conditioning Austin TX".
3. `03-selected-business-1440.jpg`
   - The correct listing was selected.
4. `04-audit-configuration-candidate-1440.jpg`
   - The application confirmed the exact listing before generation.
5. `05-report-generation-1440.jpg`
   - The normal queued/progress report view was shown.
6. `06-report-open-1440.jpg`
   - The completed inline report opened.
7. `07-expanded-evidence-1440.jpg`
   - Expandable report evidence was opened.
8. `08-calculator-before-1440.jpg` / `09-calculator-after-1440.jpg`
   - The commercial calculator was changed to `$500` and `3` customers and
     recalculated.
9. `10-registration-destination-1440.jpg`
   - The inline report CTA went to the Google/Bundle.social connection flow,
     which is the current inline conversion path.
10. `11-standalone-report-1440.jpg` and
    `12-standalone-cta-registration-1440.jpg`
    - The standalone public report CTA was clicked and landed on
      `http://127.0.0.1:8003/register`.

## Autocomplete root cause

The earlier headless failure was caused by the test harness waiting for
`networkidle` instead of waiting for Google Maps to initialize. With the
correct wait, Google Places returned suggestions and the customer selection
step passed.

## HTTPS registration root cause

The earlier local registration failure was caused by `APP_URL` forcing
`https://127.0.0.1:8003`. Running the local server with
`APP_URL=http://127.0.0.1:8003` produced the correct local HTTP redirect to
`/register`. Production HTTPS is unchanged.
