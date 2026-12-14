# Package 02B — Evidence Discovery and Actionable Profile Intelligence

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 02 remains
`Awaiting independent acceptance`.

Starting revision: `734a2f6714287150d0a034743c23ff612029c6ab`.

Final revision: recorded in Git history after the Package 02B push.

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

See the final completion report for the full verified HTTPS URL list.
