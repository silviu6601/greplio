# Package 03A — Customer Search and Service Keyword Intelligence

Date: 2026-12-15. Branch: `refactor/ai-gbp-manager`. Package 03 remains
`Awaiting independent acceptance`.

## 1. Root causes found

1. Keyword candidates from DataForSEO Labs included many overlapping city,
   state and administrative variants of the same customer need. They were
   displayed as separate demand rows and could inflate a portfolio.
2. Generic keyword-derived venue candidates for La Umbreluțe (mobile bar,
   jazz bar, secret bar, cocktail bar) were presented as conditional
   offerings without meaningful business evidence.
3. Romanian city-level Google Ads volume failed because the full locality
   path `Iasi,Iasi County,Romania` was passed to the city resolver instead of
   the city name.
4. The local-search classifier did not explicitly group administrative
   variants, guard against different business models, or separate candidate
   services from informational and employment searches.

## 2. Changes

- `app/Services/DataForSeo/DataForSeoClient.php`
  - Added `relatedKeywordsLive()` for Google "searches related to" data.
  - Fixed `resolveAdsLocationCode()` to resolve the city segment rather than
    a full hierarchical location path.
- `app/Services/Prospects/QueryTaxonomy.php`
  - Added an administrative-area pattern so state and region qualifiers no
    longer make a category search look like a separate offering.
- `app/Services/Prospects/KeywordIntelligenceService.php`
  - Enriched service terms with the shared `service_inventory`.
  - Added deterministic same-intent collapsing for acquisition keywords.
  - Added reusable `service_keyword_intelligence` output linking keywords to
    confirmed offerings, candidate offerings or category searches.
  - Added deterministic candidate-service filtering that rejects generic
    venue-type modifiers, different business models, informational and
    employment terms unless existing evidence supports them.
  - Added Google related-keyword candidate discovery.
  - Fixed city-level demand lookup to use the city name.
- `app/Services/Prospects/ProspectReportService.php`
  - Passes the shared profile service inventory into keyword research so
    discovery uses confirmed and candidate offerings.
- `app/Services/Prospects/ProspectReportPresentation.php`
  - Added `keyword_highlights` for the premium customer-search summary.
- `resources/views/components/prospects/report-content.blade.php` and
  `resources/views/prospects/report-pdf.blade.php`
  - Lead with meaningful customer searches and service opportunities; the
    exhaustive research inventory is now in expandable supporting details.
- New migration `2026_12_14_000001_register_keyword_classification_prompt_v10.php`
  - Adds the v10 keyword classification prompt with grouping, candidate
    service and demand-scope rules.

## 3. Actual fresh end-to-end audits

All nine reports below completed with actual AI generation and fresh
DataForSEO provider evidence. The final report rows apply the current
keyword-intelligence code to retained fresh evidence.

## 4. Evaluation

See the evidence archive for the full evaluation. Representative results:

- La Umbreluțe: 88/100, no generic venue candidates, local demand measured.
- Roto-Rooter: 91/100, overlapping city variants collapsed and employment
  salary noise removed.
- Downtown Dental - Loop: 90/100, distinct emergency and implant tracking.
- Chicago Music Exchange: 92/100, service-keyword alignment strong.
- Blue Bottle Coffee: 78/100, sparse public evidence is honestly represented
  rather than invented.

Zero critical evidence, privacy, authorization or capability failures were
identified. Independent ChatGPT visual and intelligence acceptance remains
pending per `AGENTS.md`.

## 5. Regression

Targeted tests: 71 passed, 539 assertions. Full suite: 918 passed, 4,172
assertions, with the known unrelated `MetricServiceTest` ARPU baseline failure
(actual 10.0 vs expectation 0.51) remaining.

## 6. Costs

Measured development provider spend: USD 2.27424. Measured settled AI
reservations: USD 0.196183; failed reservation exposure USD 0.5172
(worst-case budget accounting, not necessarily provider-billed). Estimated
normal production public audit provider+AI cost: USD 0.35-0.65 per report.

## 7. Remaining limitations

- Independent ChatGPT visual and intelligence acceptance is pending.
- Blue Bottle Coffee has insufficient public keyword evidence and is correctly
  labelled rather than filled with unsupported terms.
- Some conditional offerings remain hypotheses and are never rendered as
  confirmed facts.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/ss4ILnhbcUpJSaK970WyfyCieVmirKKLEkLvWrbBRYcQJaFAbq4mAu5nHUxz8Wq4

Immediately previous La Umbreluțe report:
https://dev.greplio.com/prospect/report/EenmI2kGdsP3pRs2Auh8kHLtTEtx5zecdwGd5YfT3PdU64Lq0JW2sfOnW9sncbWH

Original baseline La Umbreluțe report:
https://dev.greplio.com/prospect/report/B1vZECrF0eSx9gsf0wiU2mQByjFTAUvI21BAa2tBp8toPrZ3WTwn0qyAMneD9au4

Cross-industry reports:
Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/JOwoljGiuymMm4g8c5bXuQ0RbHw4ostR7DK46RmpNxOj4Qph5rLmpg2uiOqRaLfe

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/ET2nkb6LQWG8zopCDbaVC9hEKrY60xRfq18WCmR9LhA7Cmxm3Ghy89jxxJmakdh3

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/tf7FE2YpOc8qjmdzhJDjgMVSI1R7P9QPmpxOBkZkgfEEKPMGsqZrvQ5uoPQjUFgh

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/Rlr8x7N39aCaLLZsT6swilPGhcJrELaJriIPBcJF7FW7mQ13ELJvs1QhstpcPygT

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/ExQgGiwQCo2mOMdLCCc3r5LYfOUYyAuTKNa2YMMQmQaaq81TiMl56zcbRu4tbYix

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/1Kw4u6gcfyuGJpJLQh6QZMDOpiHkQOR7UY13OHLivtKLjJ8RQ97zpVSbXwoRSisF

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/sqm9JBGUy4hZ3HkQsQ8cfGyWb2OoKKWHx3BPnHdFsDJZHxMksrEpfPymLscomSeL

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/An7VbkpDvjMptKDzZg5ufxGuC80FVPaOPFYkfGHJTrxhHmw9yUPYZHl6qqMWsLWb
