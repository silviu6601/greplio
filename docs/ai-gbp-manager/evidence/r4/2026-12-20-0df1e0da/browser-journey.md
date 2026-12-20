# Browser journey

Real authenticated DEV capture was run against `https://dev.greplio.com` with
the permanent QA account and the connected NeoQRcode location.

Captured:

- Dashboard desktop and mobile.
- Profile Growth Plan desktop and mobile.
- Review Center, Review Growth, Content Manager and Profile Guard desktop.

The Review Growth page correctly shows its honest empty state because Greplio
does not have a verified Google review destination for NeoQRcode yet. The
Weekly Summary page returned 500 on DEV because the R4
`weekly_manager_cycles` migration is not deployed there yet; its rendering is
covered by the local `WeeklySummaryPageTest`.

Sanitized screenshots are in `screenshots/`; sanitized application HTML is in
`html/`. The `r4-direct-navigation.json` and `browser-artifacts.json` files
record what was captured. Menu-driven navigation was only exercised up to the
Profile Growth Plan; the remaining pages were opened through their direct
authenticated URLs and are labelled as such.
