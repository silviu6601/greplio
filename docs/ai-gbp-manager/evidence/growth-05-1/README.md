# GROWTH-05.1 — from intelligence to Google profile improvements

Tested revision: `HEAD` on `feature/customer-dashboard` (code built on the
GROWTH-04.4 baseline `c852679b`). Environment: the DEV machine itself
(`APP_ENV=production`, `APP_URL=https://dev.greplio.com`). Verification business:
location 106, tenant 1, "Dental Clinic Demo Postify", Iași, Romania. Operator:
automated Playwright browser. Data source: retained provider evidence plus normal
manual weekly-manager cycles; no Google writes were performed.

## Requirement-to-evidence checklist

| ID | Owner task and expected result | Observed result | Evidence path | Status |
| --- | --- | --- | --- | --- |
| REQ-01 | Related search wordings become one owner question | `tratament …` searches consolidated to one question; navigational candidates removed | walkthrough.json, tests | Pass |
| REQ-02 | One understandable service inventory (On Google / offered / suggested + prepared changes) | Services renders the three sections and add/confirm controls | services screenshots, walkthrough.json | Pass |
| REQ-03 | Confirming a service persists the decision and prepares a supported improvement | Decision recorded; `GrowthActionBridge::prepareService` invoked (fixture) | ServiceInventoryTest | Pass |
| REQ-04 | Category questions accessible from Categories through the same records | Categories renders "Suggested categories" with the two category questions | categories screenshots, walkthrough.json | Pass |
| REQ-05 | Comparable-with-category vs in-top-three counted separately | Comparison summary reports both figures | OpportunityCandidates | Pass |
| REQ-06 | Home/Growth Opportunities deduplicate notifications | `services`/`categories` topics no longer double-count; generic service question removed | OwnerAttention, ProfileQuestionService | Pass |
| REQ-07 | Stale Maps freshness corrected | `lastChecked` prefers the latest intelligence check time | Overview | Pass |
| REQ-08 | Description drafting uses confirmed facts and requires approval | Existing approved draft flow retained; no prompt/model change | Business Profile | Pass |
| REQ-09 | bundle.social write capabilities verified without live writes | Adapters inspected; execution/read-back/stale/timeout paths already covered by tests | BundleSocialClient, execution tests | Pass |
| REQ-10 | Full suite, Pint | 1603 tests, 9282 assertions, 0 failures; Pint passed | phpunit log | Pass |
| REQ-11 | Signed-in DEV browser 1440/768/390/320 | 24 captures, 0 console/page errors, 0 overflow | walkthrough.json | Pass |

## Costs

- DataForSEO DEV spend during this package: USD 0.18 (two normal demand batches).
- AI spend: USD 0.0295 (approved DeepSeek Flash runtime tasks).
- No Google write, publication or messaging was performed.

## Status

DEV functional verification is recorded here. Independent review and independent
visual acceptance remain required. Live Google publication is intentionally out of
scope for this package and will be the next dedicated, authorized step.
