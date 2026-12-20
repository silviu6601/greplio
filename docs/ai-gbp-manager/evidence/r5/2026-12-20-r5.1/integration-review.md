# R5.1 integration review notes

## Corrected from the independent R5 increment review

1. Report scope: area leaders, area target and same-category comparison now use
   only the current 10x10 headline scan. Denominators are explicit. The
   competitor narrative and measurement basis are regenerated from the current
   scope, so HTML, PDF and JSON agree.
2. Print PNG clipping: business names are wrapped to measured pixel width and
   shrink to fit before drawing; long single-token names are hard-broken.
3. Monthly attribution: immutable events carry their own timestamps; later
   verification is not retro-fitted to an earlier month; prepared-only work is
   reported; ranking is as-of the period end.
4. Monthly focus: eligibility now excludes declined/deferred/superseded/
   insufficient-evidence states and traces owner decisions and prepared actions.
5. Entitlement: product-scoped, zero-quantity safe, worker-time revalidated.
6. ARPU: test fixture isolation without changing billing calculation; full
   suite is green (1074 passed / 4670 assertions at the time of writing).

## Still open

See [limitations.md](limitations.md).
