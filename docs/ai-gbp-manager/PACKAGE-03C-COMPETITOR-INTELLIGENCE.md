# Package 03C — Competitor and Service Gap Intelligence

Date: 2026-12-18. Branch: `refactor/ai-gbp-manager`.
Baseline: `2b75ad1b0ffc0ce7f2eb467f7958a942668e149d`.

Package 03 remains `Awaiting independent acceptance`.

## Root causes fixed

1. Competitor discovery only compared same-category businesses from one-shot
   search sightings. It did not separate direct, service-specific and
   search-result competitors, and did not reuse the canonical competitor
   counts already present in every geographic scan.
2. Competitors were never enriched with public profile evidence, so the
   comparison table could not show meaningful category, service, description,
   hour, website or media differences.
3. There was no per-offering or per-keyword competitor gap analysis, and the
   stored AI interpretation was not wired into the rendered section.
4. The HTML section was a basic rating/review table rather than a
   business-owner view of which searches were competitive and which service
   gaps mattered.

## Implementation

- Added `CompetitorIntelligenceService`.
  - `discover()` merges deterministic scan competitor cells with the legacy
    comparison and classifies direct, service-specific and search-result
    competitors from primary-category overlap only.
  - `enrich()` retrieves public Business Info for up to five strong direct or
    service-specific competitors using their exact `place_id` or `cid`.
    Provider failures are recorded as unavailable, never as a competing fact.
  - `serviceGaps()` links canonical confirmed offerings to measured keywords
    and reports only competitors that appeared in the top three more often
    than the audited business. Candidate offerings are never used.
  - `interpret()` consumes the new Admin AI Brain module; deterministic code
    owns all competitor counts, shares and relationships.
- Registered `competitor_intelligence` and `competitor_interpretation` v1 in
  the Admin AI Brain via
  `2026_12_18_000001_add_competitor_intelligence.php`.
- Added the `competitor_intelligence` column to `prospect_reports` and
  included it in immutable presentation snapshots.
- Reworked the Competitor Intelligence HTML section to lead with same-category
  competitors and their public profile signals, then service gaps and
  investigations, with the full business comparison expandable.
- Added deterministic regression coverage in `GrowthAuditValidationTest` for
  competitor classification and confirmed-offering-only service gaps.

## Before / after examples

- La Umbreluțe before: a single "compared with N businesses" table. After:
  16 same-category bars, 7 related bar/cocktail businesses and 15
  search-result-only businesses are separated, with public profile evidence
  for the strongest competitors and five concrete investigations.
- Roto-Rooter before: a generic comparison. After: 36 same-category plumbing
  businesses, 5 search-result businesses, and eight deterministic service
  gaps. The largest gap is `water heater repair Chicago`, where a competitor
  appeared in the top three at 100% of sampled points against 0% for the
  business.
- Downtown Dental before: category-only relevance. After: five same-category
  dental businesses are separated from 29 search-result-only appearances, so
  the owner is not told that every nearby business is a direct competitor.

## Fresh evaluation

Eleven businesses were generated through the normal application pipeline with
fresh DataForSEO calls and actual AI generation, then replayed once from
retained evidence to apply the deterministic service-gap fix without new
provider spend:

- La Umbreluțe
- Roto-Rooter Plumbing & Water Cleanup
- Deljo Heating, Cooling & Plumbing
- Downtown Dental - Loop
- Blue Bottle Coffee
- Chicago Music Exchange
- The Godfrey Hotel Chicago
- National Underground Group
- Cramer-Krasselt
- The Berghoff Restaurant
- Village West Veterinary

Codex deterministic preliminary evaluation: 100/100 structural for all eleven
fixtures, zero critical failures. This is a deterministic evidence-integrity
check, not independent intelligence or visual acceptance; Codex does not
self-award acceptance.

## Costs

Measured fresh provider spend for the eleven end-to-end reports: USD 1.8422.
Measured AI reservations across fresh generation and the deterministic replay,
including failed development attempts: USD 0.567731 estimated. Detailed
per-operation records are in the evidence archive.

## Regression

Targeted competitor tests: 11 passed, 30 assertions. Relevant report parity
and revision tests pass. The known unrelated `MetricServiceTest` ARPU baseline
failure remains unchanged.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/Yk27fr9g3sV1N2Y1zB5WOKnVYiH9HCD5kcnX2xYWYb3M5c9BVUJxU3c0ceYbF6kA

Immediately previous La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/tzE6BS0WT0YpmGbgGxn9RQZid5EdCJUtfjheA6QMW1DQVT9xjvrpGL6Qv3tQgOP1

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/tBsVqER2xxd7c7qHcWhmnnGWxFGAH248fwNWeu3AmZfV5KTOQVIjy4nm4kWgyUML

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/Wmyz23oyRxsSB81xxaCHgsElBgmfkQ9N4zCQxUolQvUUXiOkAf2Jrae7KXSXuR6w

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/t93CzaBiO6AKCuVpTVzUjgD4WxqZ18UxOMyps72jpUwmq8RT8R32GrxoOpXE2kq3

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/ym0sbIbXwFR8Xw0k2Q74CX1oa2keO3m9vbZUUhzG9CI2YkwIlyRL70EeBr9uCJzX

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/tbxJTiKrLiZepjNa4FQNnjDTNlp9UXxoN3G0eY5Ry9vshe9H88ovaxcjMq13kntG

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/JjHIWCwuFnObTSqfsW8EzJykVmVg4ubg0XN8knCcpiOVQS4Wtx9e1Pk70MCjCi0l

National Underground Group:
https://dev.greplio.com/prospect/report/yj038G1u5l3pzeLbnfkEnK7Tb1t9TRKExarDcOd04nbv9M43XQXpxTxcNz2ThJT3

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/mO3Lv6P5UClwBivQHxeNCzBrnH0dguupPTe5aFCDQRC4mK66LsIn8dmTdeGKudiU

The Berghoff Restaurant:
https://dev.greplio.com/prospect/report/CI5GRjpShar3FNG23SW36txeI1OlUWTnfeBqbXvP9nQDTOnoBvIMePoHBij8NapY

Village West Veterinary:
https://dev.greplio.com/prospect/report/lqO9c9C9cZhtwuWPzShQLafu9OP7rVtCmBY8ktir6jw4uDXk1QB5QnGbzAoQXnhN

Downloadable self-contained HTML artifacts:
https://dev.greplio.com/package-03c-evidence/standalone-html/la-umbrelute.html
https://dev.greplio.com/package-03c-evidence/standalone-html/roto-rooter-plumbing-water-cleanup.html
https://dev.greplio.com/package-03c-evidence/standalone-html/deljo-heating-cooling-plumbing.html
https://dev.greplio.com/package-03c-evidence/standalone-html/downtown-dental-loop.html
https://dev.greplio.com/package-03c-evidence/standalone-html/blue-bottle-coffee.html
https://dev.greplio.com/package-03c-evidence/standalone-html/chicago-music-exchange.html
https://dev.greplio.com/package-03c-evidence/standalone-html/the-godfrey-hotel-chicago.html
https://dev.greplio.com/package-03c-evidence/standalone-html/national-underground-group.html
https://dev.greplio.com/package-03c-evidence/standalone-html/cramer-krasselt.html
https://dev.greplio.com/package-03c-evidence/standalone-html/the-berghoff-restaurant.html
https://dev.greplio.com/package-03c-evidence/standalone-html/village-west-veterinary.html

Desktop and mobile full-report screenshots:
https://dev.greplio.com/package-03c-evidence/screenshots/la-umbrelute-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/la-umbrelute-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/roto-rooter-plumbing-water-cleanup-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/roto-rooter-plumbing-water-cleanup-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/deljo-heating-cooling-plumbing-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/deljo-heating-cooling-plumbing-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/downtown-dental-loop-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/downtown-dental-loop-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/blue-bottle-coffee-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/blue-bottle-coffee-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/chicago-music-exchange-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/chicago-music-exchange-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-godfrey-hotel-chicago-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-godfrey-hotel-chicago-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/national-underground-group-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/national-underground-group-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/cramer-krasselt-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/cramer-krasselt-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-berghoff-restaurant-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-berghoff-restaurant-mobile-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/village-west-veterinary-desktop-full.png
https://dev.greplio.com/package-03c-evidence/screenshots/village-west-veterinary-mobile-full.png

Competitor Intelligence section screenshots:
https://dev.greplio.com/package-03c-evidence/screenshots/la-umbrelute-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/roto-rooter-plumbing-water-cleanup-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/deljo-heating-cooling-plumbing-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/downtown-dental-loop-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/blue-bottle-coffee-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/chicago-music-exchange-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-godfrey-hotel-chicago-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/national-underground-group-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/cramer-krasselt-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/the-berghoff-restaurant-competitor-intelligence.png
https://dev.greplio.com/package-03c-evidence/screenshots/village-west-veterinary-competitor-intelligence.png

Evaluation results:
https://dev.greplio.com/package-03c-evidence/evaluation.json

Effective AI prompts:
https://dev.greplio.com/package-03c-evidence/effective-competitor-prompts.json

Cost records:
https://dev.greplio.com/package-03c-evidence/costs.json
https://dev.greplio.com/package-03c-evidence/cost-detail.json

Complete evidence archive (signed, expires 2026-12-20 UTC):
https://dev.greplio.com/evidence/download/greplio-package-03c-competitor-intelligence.zip?expires=1797769397&signature=1779ef4473682f0feeab8cebe33dd1b488f9713ab420abae68c8d53349848834

GitHub commit:
https://github.com/silviu6601/greplio/commit/e827ef2c1319691c82ebd989ae754fcc4bbdff34
