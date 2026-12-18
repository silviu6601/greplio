# Package 03C.1 — Competitor Intelligence Accuracy and Actionability

Date: 2026-12-18. Branch: `refactor/ai-gbp-manager`.
Baseline: `87aeffaf8511c1eaba5ba225fc471bd51139eca0`.

Package 03 remains `Awaiting independent acceptance`.

## Root causes fixed

1. Competitor identity was keyed first on a sometimes-present CID and then on
   place ID. DataForSEO returns a CID for some coordinate observations and
   only a place ID for others, so the same listing could be counted twice and
   genuine same-name branches were mixed with duplicate sightings.
2. Other locations of the audited business were only skipped when name and
   address both matched. A legacy comparison row with the same business name
   but no address could therefore be presented as a direct competitor.
3. Competitor classification used primary-category token overlap only, before
   competitor profile services were available. Related-category competitors
   and search-result-only appearances were therefore less stable than the
   underlying evidence.
4. The interpretation prompt did not receive canonical offering, keyword or
   profile evidence, so the AI could repeat measurements or ask questions the
   deterministic layer had already answered.
5. The Admin AI Brain evaluation registry had no competitor-intelligence
   specification, and the existing evidence scripts scored structural
   completeness instead of identity, evidence consistency, specificity and
   actionability.

## Implementation

- `GeographicRankingScanService` now retains `cid` and `address` for every
  observed competitor, not just `place_id`, name and category.
- `CompetitorIntelligenceService` now:
  - merges sightings by stable place ID, CID, or normalized name and address
    before classification;
  - separates other locations of the audited business into a `branches`
    bucket instead of direct competitors;
  - reclassifies after profile enrichment using category overlap plus
    confirmed-offering overlap;
  - builds per-keyword competitive comparisons on the same sampled grid,
    including target visibility, leading relevant competitors, coverage and
    branded-search flags from canonical search demand;
  - builds deterministic profile comparisons for the audited business and its
    strongest direct/service-specific competitors; and
  - consolidates service gaps into distinct per-offering opportunities.
- The competitor interpretation prompt was versioned to v2 with canonical
  business, offering, keyword and profile evidence. It never changes measured
  facts and never asks a question the supplied evidence already answers.
- The Competitor Intelligence HTML now leads with the strongest competitive
  differences, then per-keyword comparisons and service gaps, with the
  exhaustive business comparison kept in expandable details.
- Added an Admin AI Brain evaluation specification and deterministic
  competitor-intelligence evaluation covering identity deduplication, branch
  separation, unrelated-competitor rejection and confirmed-offering-only gaps.

## Before / after examples

- Roto-Rooter before: the same `Rescue Plumbing` listing could appear twice
  because one coordinate observation had a CID and another only a place ID.
  After: sightings are merged by place ID/CID, so one listing is one row.
- Blue Bottle Coffee before: a legacy `Blue Bottle Coffee` row with no address
  was shown as a direct competitor. After: it is separated as another location
  of the audited business.
- Downtown Dental before: related-category competitors were classified before
  their profile services were considered. After: classification is recomputed
  after enrichment using both category and confirmed-offering overlap.

## Evaluation

Fourteen reports were evaluated with a deterministic structural rubric across
identity, branch separation, confirmed-offering integrity, keyword evidence,
profile evidence, business specificity and actionable investigations:

- Existing fixtures: La Umbreluțe, Roto-Rooter, Deljo, Downtown Dental, Blue
  Bottle Coffee, Chicago Music Exchange, The Godfrey Hotel, National
  Underground Group, Cramer-Krasselt, The Berghoff Restaurant, Village West
  Veterinary.
- Previously unseen: Manny's Cafeteria & Delicatessen, The Chicago Theatre,
  Lincoln Park Zoo.

Average structural score: 100/100, zero critical failures. This is a
deterministic Codex structural evaluation, not independent intelligence or
visual acceptance; Greplio does not self-award independent acceptance.

## Costs

Measured development costs are split between fresh end-to-end provider+AI
generation and the deterministic replay used to apply the identity fix without
new provider spend:

- Fresh end-to-end provider spend: USD 1.5826.
- Fresh end-to-end AI estimated spend: USD 0.072439.
- Replay AI estimated spend: USD 0.013733.
- Total measured development spend: USD 1.668772.

Detailed operation-level records are in the evidence archive.

## Regression

Full suite: 932 passed, 1 failed. The only failure is the known unrelated
`MetricServiceTest` ARPU baseline (`10.0` expected versus `0.51` actual).
Targeted competitor validation: 13 passed, 37 assertions.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/1wEw0mztVbpKtgRabC6i5A3wkjcGHbE5X167ddZ4IED24ppyC09TaixuI3R0Rqv9

Immediately previous La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/tzE6BS0WT0YpmGbgGxn9RQZid5EdCJUtfjheA6QMW1DQVT9xjvrpGL6Qv3tQgOP1

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/Ut7MeBDk6aVvJ41DcJuCeQVzTQbDbaH1r4jhH0yF1z5Zz4kvC652KfEIwHvskDph

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/BacfUWzodEhCXYZBDoKTDvTwx3NckLimMimC0RY2PmO8dzsO7RhwOxHxbA8o2r8A

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/MGh3UmhR3fWwlcHDTLm9pPU0oJRJ4TnDJkAOPln3nbeN5RVr6qVspU46r3CMX6Ji

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/VJCMPhSFX0gVX5zfRMFx85y1H1UMrJgZUZ4vJ3t8sJxyjPjq1MnCt2kBvZe9Nfkz

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/btipTf4XUnUcHFgmUzqLPRvyFVNTpPgjDhbEJX64mLPZu7Gg5biWjY0ls9bxLh4T

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/8IVpUiDjqBGOzUILKPxdyo2C6SNZNnmGa4DvJQCj7fs5dQubldtH4QW7zQmHQ8S1

National Underground Group:
https://dev.greplio.com/prospect/report/l7cmQLNOkF4SoSFZVvN3u4tZDxPVpauJkygV8NG1dNZulayCjqPcGJOtDsVumN4D

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/fXpF9jVYZ3YZVn7eaJHLtV9LzxQiXIeUzLKVpY36owCWoR7oszCmomL4kWYjSZQ4

The Berghoff Restaurant:
https://dev.greplio.com/prospect/report/sed31Xk6SGPQ5ZiEBGqnpDzyqVHfgPPztIejh7RW2e2TVbgO7cIbFjEIrNfzHNvZ

Village West Veterinary:
https://dev.greplio.com/prospect/report/UmdVMzeRJxAvZzGSTA6brHcAWH05altHDRIOYkKHhoXKJQ3kcsegep5a8n9ABYFs

Previously unseen — Manny's Cafeteria & Delicatessen:
https://dev.greplio.com/prospect/report/JrzKvIrFYPj6MDaMdpCc0Ri4GTyJ1DulnFBkiUmL034kYah8qQSNGa0G1KpIDQ6p

Previously unseen — The Chicago Theatre:
https://dev.greplio.com/prospect/report/xl7ffLnyf9RVHhQuXYhBvCGcJzpXxhxQMsNu264GBhIjQIQbESUtDzUz7xkvXJFD

Previously unseen — Lincoln Park Zoo:
https://dev.greplio.com/prospect/report/cgJ7yBrFcvoK2XC2F8M7iZHZS9Ky5i5xarjsjIxsbsHESTOBGjk0wANRDhYSWU5O

Downloadable self-contained HTML artifacts:
https://dev.greplio.com/package-03c1-evidence/standalone-html/la-umbrelute.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/roto-rooter-plumbing-water-cleanup.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/deljo-heating-cooling-plumbing.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/downtown-dental-loop.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/blue-bottle-coffee.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/chicago-music-exchange.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/the-godfrey-hotel-chicago.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/national-underground-group.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/cramer-krasselt.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/the-berghoff-restaurant.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/village-west-veterinary.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/mannys-cafeteria-delicatessen.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/the-chicago-theatre.html
https://dev.greplio.com/package-03c1-evidence/standalone-html/lincoln-park-zoo.html

Desktop and mobile full-report screenshots:
https://dev.greplio.com/package-03c1-evidence/screenshots/la-umbrelute-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/la-umbrelute-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/roto-rooter-plumbing-water-cleanup-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/roto-rooter-plumbing-water-cleanup-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/deljo-heating-cooling-plumbing-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/deljo-heating-cooling-plumbing-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/downtown-dental-loop-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/downtown-dental-loop-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/blue-bottle-coffee-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/blue-bottle-coffee-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/chicago-music-exchange-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/chicago-music-exchange-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-godfrey-hotel-chicago-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-godfrey-hotel-chicago-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/national-underground-group-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/national-underground-group-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/cramer-krasselt-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/cramer-krasselt-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-berghoff-restaurant-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-berghoff-restaurant-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/village-west-veterinary-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/village-west-veterinary-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/mannys-cafeteria-delicatessen-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/mannys-cafeteria-delicatessen-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-chicago-theatre-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-chicago-theatre-mobile-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/lincoln-park-zoo-desktop-full.png
https://dev.greplio.com/package-03c1-evidence/screenshots/lincoln-park-zoo-mobile-full.png

Competitor Intelligence section screenshots:
https://dev.greplio.com/package-03c1-evidence/screenshots/la-umbrelute-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/roto-rooter-plumbing-water-cleanup-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/deljo-heating-cooling-plumbing-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/downtown-dental-loop-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/blue-bottle-coffee-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/chicago-music-exchange-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-godfrey-hotel-chicago-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/national-underground-group-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/cramer-krasselt-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-berghoff-restaurant-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/village-west-veterinary-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/mannys-cafeteria-delicatessen-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/the-chicago-theatre-competitor-intelligence.png
https://dev.greplio.com/package-03c1-evidence/screenshots/lincoln-park-zoo-competitor-intelligence.png

Evaluation results:
https://dev.greplio.com/package-03c1-evidence/evaluation.json

Effective AI prompts:
https://dev.greplio.com/package-03c1-evidence/effective-competitor-prompts.json

Cost records:
https://dev.greplio.com/package-03c1-evidence/costs.json
https://dev.greplio.com/package-03c1-evidence/cost-detail.json
https://dev.greplio.com/package-03c1-evidence/development-costs.json

Complete evidence archive (signed, expires 2026-12-20 UTC):
https://dev.greplio.com/evidence/download/greplio-package-03c1-competitor-intelligence.zip?expires=1797776014&signature=17b037ae2829ebd0a70be967c1963e3c73d4af75a05cc6ae0b2fb4af54ed2f9e

GitHub commit:
https://github.com/silviu6601/greplio/commit/3757a7288311acc491c9d83cd6ed2850eccd3505
