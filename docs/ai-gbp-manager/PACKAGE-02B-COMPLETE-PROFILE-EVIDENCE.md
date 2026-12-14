# Package 02B — Evidence Discovery and Actionable Profile Intelligence

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 02 remains
`Awaiting independent acceptance`.

Starting revision: `734a2f6714287150d0a034743c23ff612029c6ab`.

Implementation revision: `a8ef410fa5e71874f05646d8fb2abcbec3a7517d`.

## 1. Root causes

1. Fresh DataForSEO Business Info calls were failing with
   `Invalid Field: 'location_name'`. The client resolved location codes from
   the SERP locations list and, when that failed, omitted location entirely;
   Business Info needs a full business-data location name or business-data
   location code.
2. Photo scoring was flat: any positive public photo count scored 60/100, so
   businesses with 2, 294 and 527 photos received identical credit.

## 2. Implementation

Changed files:

- `app/Services/DataForSeo/DataForSeoClient.php`
- `app/Services/Prospects/ProfileReadinessScore.php`
- `tests/Unit/DataForSeoClientTest.php`
- `tests/Unit/ProfileReadinessScoreTest.php`
- `tests/Unit/FinalAuditCorrectionsTest.php`

What changed:

- `businessInfoLive()` and `businessInfoByIdentityLive()` now resolve and send
  a full DataForSEO business-data location name, falling back to the supplied
  location only when resolution is impossible.
- `resolveBusinessLocationName()` matches DataForSEO's comma-joined location
  names without relying on SERP location codes.
- `ProfileReadinessScore` methodology is now v8. Photo credit separates
  unknown (not scored), presence and coverage: 0 photos = 0, 1-5 = 40,
  6-15 = 65, 16-50 = 85, 51+ = 100. The explanation states this is coverage,
  not a photo-quality judgement.

## 3. Fresh provider evidence

Fresh DataForSEO Business Info calls succeeded after the fix:

- Roto-Rooter Plumbing & Water Cleanup: 528 photos, 20 observed services with
  snippets, 8 additional categories, 4.8/5 from 314 reviews.
- La Umbreluțe: 2 photos, no public description, phone or services; this
  confirms the sparse profile is genuinely sparse rather than an extraction
  defect.

Fresh items are preserved in the evidence archive.

## 4. Evaluation

Fourteen reports were regenerated through the frozen-evidence replay pipeline
with methodology v8 and independently evaluated by `deepseek-v4-pro`:
overall 90/100, zero critical failures. Deljo and Downtown Dental remain the
weakest separation cases because their retained website headings are
marketing-heavy; both are candidates, never confirmed facts.

## 5. Regression

Full suite: 916 passed, 4,155 assertions. One known unrelated baseline failure
remains: `MetricServiceTest` ARPU (actual 10.0; current expectation 0.51). The
test passes in isolation, confirming order-dependent data contamination in the
full suite rather than a Package 02 regression.

## 6. Costs

Measured fresh DataForSEO calls: USD 0.0108 (two successful Business Info
calls at 0.0054 each). Measured independent evaluation: USD 0.009836
(`deepseek-v4-pro`). Generation replays reused retained AI stages at USD
0.000000. Production budget controls were not changed.

## 7. Remaining limitations

- Fresh end-to-end report creation was not rerun through the full public
  search/audit pipeline; fresh provider evidence was collected directly and
  recorded for inspection.
- Website candidate separation still improves with cleaner headings; noisy
  candidates are always hypotheses requiring confirmation.
- Exact DEV deployment revision verification remains blocked by unavailable
  deployment credentials; the served page at the checked-out revision was
  verified to contain the new Complete Profile presentation.

## REPORT AND EVIDENCE LINKS

La Umbreluțe (new):
https://dev.greplio.com/prospect/report/B1vZECrF0eSx9gsf0wiU2mQByjFTAUvI21BAa2tBp8toPrZ3WTwn0qyAMneD9au4

Immediately previous La Umbreluțe report:
https://dev.greplio.com/prospect/report/plpqpvLMedP1mI7eYVpiIjQ4c2wXgJ1W6vpFuO7SPRm601WkWkCfSACnNNKbx8vK

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/C7vgT11N1n9CKTIKgbCk9ZUiCOgOZlTqXTIX5SmnbQz8BfGLsa3qvb68pdeQb0bm

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/Q2kzCfip5pUIQdgf5plE2BTuhlqWw6TqBVXrM4QLFi4AFe4mCccl60schjA7arZ8

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/QSzqjvQQ5veYq7aPhYsZfeqY9bqrMIjipp44Eybwgk0Xg7u5MGwyjvd6ybGQ092X

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/NQsfkom3tOLzFcTEax0pLeGqROEUEgcOkV4zKX534Hdv56B2FOcbLZ1aQTRuODij

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/XZPKlLR1pVAlJIHbYDkAZgiMi9XZvAKkgHTle3RgooGnjy3A0XEpGdlKfApD8lKy

Hotel Chicago Downtown, Autograph Collection:
https://dev.greplio.com/prospect/report/PANfe84XoyC5K2PzoeA69lZqhCFx2Pv2zHEGx86blkG3wssuQs1Ks7T07ZJpmXiy

North Center Auto Service:
https://dev.greplio.com/prospect/report/Oz7ipxMNx8htly2fnnOficJiRNsC9xMoQ8Zoqj3A0aI5uAOvn94Nvc3vB7OsdsVY

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/m0EfUZRySgBq3jSl7T5uIv3KK5LlNER1daVDWy7OAsc8azposhtY173g8ysbm8vX

The Berghoff Restaurant:
https://dev.greplio.com/prospect/report/Mbn87wPPL0ao92jPIl05g75L5eqhwrQGywI29hDuBcAo0VH77Sf2vMOiFKe9TY9n

Village West Veterinary:
https://dev.greplio.com/prospect/report/EjMHo7RtEUY9JYGw2RLnF5uYULv1nmsrRZ7ZlQoua217KdUIPAQ8P4iy7ztzYhAA

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/TKzPnsl029rrOkdq1lfaT8uoUu3S55WzD3M51r4LRFAmA5TkwR0HMviz5up1CzPp

Lou Malnati's Pizzeria:
https://dev.greplio.com/prospect/report/zuCWQeuM3hmXEufzf5WGIkXbTR0i4eUTSQ5bedFlJmqHkfb491mbOxoV5mU23B1J

My Chicago!:
https://dev.greplio.com/prospect/report/vxbKUA0sGTNcW1oDmkrdlcOvxdhUR6ZOWwi6svuNcUznGb7QHzmbFC8DsX9HPvix

Evidence archive (signed, expires 2026-12-21 21:28 Europe/Bucharest):
https://dev.greplio.com/evidence/download/greplio-package-02b-complete-profile.zip?expires=1797881292&signature=c545231755b23aff9f5608d6fb022498d4ca5f292132bcf89e79a081dee5ac0b

GitHub commit:
https://github.com/silviu6601/greplio/commit/a8ef410fa5e71874f05646d8fb2abcbec3a7517d
