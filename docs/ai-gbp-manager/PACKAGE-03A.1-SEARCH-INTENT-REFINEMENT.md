# Package 03A.1 — Search Intent and Service Opportunity Refinement

Date: 2026-12-16. Branch: `refactor/ai-gbp-manager`. Baseline: `1782ced7`.
Package 03 remains `Awaiting independent acceptance`.

## Root causes found

1. Distinct searches in the same geographic scope received identical
   category-based explanations because `ProspectReportPresentation::customerNeed()`
   used only `QueryTaxonomy::scope()` and ignored the AI classifier's
   per-keyword `why_it_matters`.
2. Provider intent labels were shown as if they were Greplio intent. An
   unbranded "near me" or category-plus-city search could therefore appear as
   navigational or informational instead of local discovery.
3. The crowded classification set could drop generated local candidates such
   as "near me" terms before they reached the AI call.
4. One 40-record AI batch could exceed the structured-output token budget and
   fail schema validation for a large category such as auto repair.
5. Generic neighbourhood qualifiers (downtown, west loop, Lincoln Park) were
   classified as offerings rather than locations, producing unnecessary
   service-confirmation questions.
6. `reclassify()` did not recompute `search_demand.status` after a previously
   unavailable portfolio became available.
7. Candidate offerings from `service_inventory.candidate_offerings` were
   treated as confirmed service seeds during discovery.

## Changes

- `app/Services/Prospects/ProspectReportPresentation.php`
  - Uses the AI `why_it_matters` sentence for each keyword, with the
    deterministic location reading only as fallback.
  - Derives customer-facing intent from the verified query taxonomy:
    local discovery, service search, information search, branded search or
    unverified opportunity.
  - Keeps candidate offerings explicitly unverified in the rendered copy.
- `app/Services/Prospects/KeywordIntelligenceService.php`
  - Guarantees generated and local candidates are classified before broad
    provider suggestions when the set is crowded.
  - Reduces `CLASSIFICATION_BATCH_SIZE` from 40 to 20.
  - Adds a safe deterministic fallback: only category-plus-place searches are
    accepted when AI classification is unavailable; offering and brand terms
    remain unverified.
  - Fixes `reclassify()` status computation.
  - Stops seeding candidate offerings as confirmed service terms.
  - Retains a full `research_candidates` list for independent inspection.
  - Prioritizes measured local demand, local wording and specific offerings
    ahead of broad national head terms.
- `app/Services/Prospects/QueryTaxonomy.php`
  - Recognizes generic neighbourhood and area qualifiers as location wording,
    not an offering, while leaving distinct city names such as Chicago Heights
    out of that rule.
- New migration
  `2026_12_15_060450_register_keyword_classification_prompt_v11.php`
  - Adds independent interpretation, intent discipline and candidate-service
    explanation rules to the Admin AI Brain prompt.

## Actual fresh end-to-end reports

Twelve businesses were generated through the normal application pipeline with
fresh DataForSEO evidence and actual AI generation. La Umbreluțe, Roto-Rooter,
Deljo, Downtown Dental, The Godfrey, Cramer-Krasselt, Blue Bottle Coffee,
Charles Ifergan Salon and Chicago Music Exchange repeat the Package 03A
fixtures. North Center Auto Service, Lou Malnati's Pizzeria and Village West
Veterinary are previously unseen industries.

North Center Auto Service initially exhausted the classification token budget;
it was replayed from retained evidence after the batch-size and fallback
fixes and now carries a partial, evidence-safe keyword portfolio.

## Evaluation

Evaluator: Codex preliminary evaluation. Independent ChatGPT visual and
intelligence acceptance remains pending per `AGENTS.md`.

Preliminary scores: La Umbreluțe 91, Roto-Rooter 92, Deljo 87,
Downtown Dental 91, The Godfrey 89, Cramer-Krasselt 88, Blue Bottle 86,
Charles Ifergan 87, Chicago Music Exchange 94, North Center Auto Service 86,
Lou Malnati's 89, Village West Veterinary 88. Zero critical evidence, privacy,
authorization or capability failures were identified.

## Regression

Targeted search-intelligence tests: 62 passed, 478 assertions. Full suite:
922 passed, 4,196 assertions, with one known unrelated `MetricServiceTest`
ARPU baseline failure (actual 0.51, expected 10.00).

## Costs

Measured report provider cost: USD 1.7814. Measured report AI cost:
USD 0.100647. Settled keyword-classification AI reservations: USD 0.071953.
Failed keyword-classification reservation exposure: USD 1.0944 worst-case;
these are not necessarily provider-billed. Estimated normal production cost
per public audit remains approximately USD 0.35-0.65.

## Remaining limitations

- Independent ChatGPT visual and intelligence acceptance is pending.
- Sparse-evidence businesses are represented honestly rather than filled with
  unsupported service keywords.
- Candidate offerings remain unconfirmed and are never rendered as facts.
- DeepSeek and OpenAI development balances were exhausted near the end of the
  run; North Center Auto Service uses the deterministic safe fallback plus a
  successful retained-evidence classification.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/n1bD2o1CBUK9OVOiFTQuZXg6e5uXGW78MTyn5t9fJvfkeLQodYMnjtTeVqMFW4jQ

Immediately previous La Umbreluțe report:
https://dev.greplio.com/prospect/report/ss4ILnhbcUpJSaK970WyfyCieVmirKKLEkLvWrbBRYcQJaFAbq4mAu5nHUxz8Wq4

Original baseline La Umbreluțe report:
https://dev.greplio.com/prospect/report/B1vZECrF0eSx9gsf0wiU2mQByjFTAUvI21BAa2tBp8toPrZ3WTwn0qyAMneD9au4

Cross-industry and unseen reports:

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/SXxeT2q06nm3Js1VtGruB8Wq7dwNVl1QKRsxAbf2xkRLJqFszeLQrYJeLYyDUWO1

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/zzXNNyM3f5Rquk4lJDg0QRImUcz2ql4splmxngWYzzhYUdPzhqhYw5FsQYwqD0rS

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/BEZGvu5vOc2oyWULk03EPqHONxp94RqxRPB7YmJeDk5PwWe8CxVN5TOV5eHM2WNh

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/P20BLew6DYE5rVI5ZdNacFJXc1vhDz21RGsnIF3CFmreyVfaUQSdZXFaHrHc0JkA

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/5Hu64QIHedc7YPFyxqtObgt4UwGNV2vZ9OlkkybZOzhqZbjpO8gC2vIqfSy8ykO4

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/OAwoaH8mGaHeUa54KDHWqZ0QZ03Li4AIb8Qe8ATdeg7A5IpMyly3rnqVtxdZEK6k

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/oNWrX7BdDB1iLRMIAflGS0XDYJ05u80ofdZpjnZlvt8uboVG9voeJ62ajOJBxxoT

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/MArfcnyEstsMWFEnjxpJLNc2N4HhQaDlD3R9OY6H145ZmSZuXKNZHhhv2Fb5cmye

North Center Auto Service:
https://dev.greplio.com/prospect/report/00sUKmWwbGXa8aGq1dSlemGcokjpCFNaD4bueJmsFT6Kay4L8KAn142IozvmDKBc

Lou Malnati's Pizzeria:
https://dev.greplio.com/prospect/report/x0UbX3zoEILzlQjrgUPMZbsRMKMbsDooU1gB8ZNwaNG27R9gDc6srYSLbcOWnbMl

Village West Veterinary:
https://dev.greplio.com/prospect/report/CFYREKK2uxdBF51BJqA1dXc5O2Z5c8kQTqJ13kOKooWDPsPXFnPVg4jkyQcV2z2E

Complete evidence archive:
https://dev.greplio.com/evidence/download/greplio-package-03a1-search-intent-refinement.zip?expires=1797709143&signature=de14cb6067cc3b75700cbe5820d4c78bdd1affd311ad699cc72d34c04f6a6b53
