# GROWTH-04.2.2 evidence — keyword meaning and measurement status

Tested revision: `ee0f678b` on `feature/customer-dashboard` (DEV origin serves the working tree,
so the same revision is deployed). Signed-in DEV QA account, connected Romanian dental clinic
location 106, after re-running the owner-visible "Check my opportunities now" cycle.

## What was wrong and what changed

- `cabinet stomatologic Iași`, `… Tătărași`, `… prețuri`, `… non stop`, `… CAS` were asked as
  service-confirmation questions. A new `SearchInterpretation` contract now separates the business
  category from service identity, geographic modifier, price, opening-hours and insurance modifiers.
  These searches stay research candidates without becoming owner questions; `implant dentar Iași`
  and `prețuri implant dentar` still resolve to one `implant dentar` question.
- An unavailable Google Ads run advanced demand freshness. `ObservationBuilder::fromEvidence` and
  `ObservationMerge` now only advance demand freshness when at least one volume was measured.
- A failed 9-point Maps scan was shown as "0 of 0 points". Maps screens now distinguish an
  observed point from a failed point and show "Not measured"/"Unknown" when nothing was observed.
- Competitor gap links opened the general Growth Opportunities page. They now carry the persisted
  opportunity id and open that exact opportunity.

## Verification

- Full PHPUnit suite: 1589 tests, 9235 assertions, 0 failures.
- Signed-in Playwright walkthrough at 1440/768/390/320 px on Home, Keyword Research, Growth
  Opportunities, Competitor Intelligence and Google Maps Rankings: 0 console errors, 0 page errors,
  0 failed requests, no sideways overflow.
- `walkthrough.json` records page text per width and the four machine checks:
  rankings no longer claim "0 of 0"; "Not measured" is visible; no geographic service questions
  remain; Home no longer says research is "up to date" when demand is unmeasured.

## Remaining limitations

- The nine Maps tasks in provider purchases 1945–1953 completed at the provider but returned no
  usable points; the customer screen now reports this truthfully. No new paid Maps run was made.
- Opening-hours and insurance questions are routed through the existing profile recommendations
  where supported; a dedicated insurance-affiliation question is not yet implemented.
- An authenticated admin-page capture was not run (no admin credential in this environment).
