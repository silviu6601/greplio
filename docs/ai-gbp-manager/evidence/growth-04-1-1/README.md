# GROWTH-04.1.1 — API-first connected keyword research (live cycle)

DEV only. Not an independent acceptance. Tested revisions `48adbfa8` and
`f148d15e` on `feature/customer-dashboard`. Live cycle: connected location 106
(Dental Clinic Demo Postify) on 31 December 2026 (Europe/Bucharest), report 676.

## What the live cycle proved

- Market resolved from business evidence, not from the interface: Romania / `ro` /
  Iași, DataForSEO Maps `location_code=1011828`.
- API-first discovery: `keywords_for_keywords` returned 1618 Romanian dental
  keywords (e.g. `cabinet stomatologic` 590/mo, `implant dentar pret`), Google
  Autocomplete returned 10 local suggestions (`cabinet stomatologic iasi tatarasi`,
  `… niczolina`, etc.). `keywords_for_site` returned only hosting terms for the
  placeholder domain and was filtered out by the relevance gate.
- Competitor discovery: 19 relevant Maps competitors, 3 enriched with categories
  and 5 distinct competitor categories fed back into keyword discovery.
- Demand and geography: 20 keyword demand rows measured for Romania/ro/Iași and
  8 Google Maps scans around the listing coordinates.
- Deterministic vs AI: 1633 of 1641 discovered rows came from authorized APIs and
  competitor evidence; 8 (0.5%) came from the existing AI fallback prompt.
- Provider operations: 102 requests, all `completed`, USD 0.2558, each with
  endpoint, business, country, language, task id, duration, returned records and
  actual cost.

## Files

- `report.html` / `report.pdf` — application-generated Business Growth Report.
- `evidence.json` — retained provider evidence for the cycle.
- `api-discovery.json` — the API-derived keywords with sources and volumes.
- `competitor-evidence.json` — Maps competitors with categories/services.
- `demand.json` / `scans.json` — measured demand and map scans.
- `provider-operations.json` — administrator-visible provider operation history.
- `screens/` — signed-in DEV captures of Home, Keyword Research, Competitor
  Intelligence, Growth Opportunities and Business Twin at 1440/768/390/320 px.
- `manifest.json`, `checksums.sha256`, `growth-04-1-1-evidence.zip`.

## Remaining gaps

- The report store is still the internal retained-evidence carrier (acceptance #5);
  full decoupling from a report record remains a follow-up.
- Admin "Provider operations" page was implemented but not browser-captured: no
  admin credential was available to the QA account.
- The 31 December 05:22 Bucharest unattended Business Twin run is in the future
  at capture time; its acceptance is tracked separately.
- Independent acceptance is required; this evidence is not self-accepted.
