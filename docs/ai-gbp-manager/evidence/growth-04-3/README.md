# GROWTH-04.3 evidence — real local search intelligence and measurement integrity

Tested revision: `2800f195` on `feature/customer-dashboard` (DEV origin serves the working tree).
Signed-in DEV QA account, connected Romanian dental clinic location 106, after a fresh
owner-visible cycle.

## What changed

- One measurement truth: an all-unavailable Maps scan no longer advances ranking freshness and is
  shown as "Map positions: not measured yet" everywhere, matching the Rankings screen.
- The last successful Maps reading is preserved when a later attempt fails; the failed attempt is
  recorded separately and the SVG labels unavailable points as unavailable.
- Legacy discovery rows without provenance are no longer owner/Google-confirmed. AI/legacy
  English suggestions stay uncertain in a Romanian market instead of becoming primary targets.
- Competitor gap links land on the exact persisted Growth Opportunity, whose details and id are
  rendered on the page.

## Verification

- Full PHPUnit suite: 1592 tests, 9241 assertions, 0 failures.
- Signed-in Playwright at 1440/768/390/320 px across Home, Keyword Research, Growth Opportunities,
  Competitor Intelligence and Google Maps Rankings: 0 console/page/network errors.
- `walkthrough.json` records the nine machine checks, all passing, including the exact competitor
  opportunity navigation.

## Provider diagnostic

One Live Advanced Maps request for `cabinet stomatologic` at the business coordinates returned 20
result rows including rating, review count, category and place ID. A 3×3 diagnostic batch returned
162 rows across 8 of 9 points (1 provider-unavailable) for $0.014. Sanitized summary:
`diagnostic-provider.json`.

## Remaining limitations

- The nine historical async Maps tasks still have no usable points; the live endpoint works, but
  the async recovery path has not yet been re-exercised end to end on a fresh grid.
- Competitor ratings/reviews are now demonstrably available from the live provider response but
  are not yet persisted into the customer Competitor Intelligence screen.
- Notification simplification is partial; independent acceptance is still required.
