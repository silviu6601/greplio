# Package 03B.1 — Ranking Intelligence Accuracy and Actionability

Date: 2026-12-18. Branch: `refactor/ai-gbp-manager`.
Baseline: `800fe7ae`. Package 03 remains `Awaiting independent acceptance`.

## Root causes fixed

1. `LocalVisibilityService::offeringRanking()` built verified offerings from
   `service_keyword_intelligence.by_service`, which is derived from keyword
   fragments. Candidate phrases such as "pediatric near", "cat" and
   "near union station" were therefore rendered as verified offerings.
2. `confirmed_offerings` and `candidate_offerings` in the shared
   `service_inventory` lost their canonical `id`, and `needs_improvement`
   (an existing profile service needing a better description) was incorrectly
   placed with unconfirmed candidates.
3. `scanProfile()` missed "Plumber" / "Plumbing service", so Roto-Rooter was
   treated as a 1 km storefront while Deljo correctly received a 5 km
   service-area scan.
4. Geographic keyword selection favoured low-volume offering fragments such as
   "new coffee shops chicago" and "best coffee shop to work in chicago" over
   stronger local discovery terms.
5. Ranking interpretation did not surface deterministic near/far visibility
   direction, and the stored AI interpretation was not consumed by the report.
6. The report rendered unmeasured offerings as misleading 0/0 statistics and
   did not separate unconfirmed offerings from verified offerings.

## Changes

- `LocalVisibilityService`
  - `offeringRanking()` now consumes canonical `service_inventory` rows and the
    `confirmed_offering` links in `service_keyword_intelligence.by_keyword`.
  - Each verified offering is reported as `measured`, `not_measured` or
    `lacking_keyword_evidence`; unmeasured rows no longer expose 0/0 metrics.
  - Candidate offerings are returned separately with `measurement=unconfirmed`.
  - Added `geographicPatterns()` for deterministic inner/outer sampled-area
    comparisons.
  - Fixed service-area detection for plumbing and related trade categories.
- `ComprehensiveProfileAuditService`
  - Preserves canonical `id` values in confirmed and candidate offerings.
  - Moves `needs_improvement` into confirmed offerings.
- `KeywordIntelligenceService`
  - `selectGeoTracking()` excludes unverified English venue characteristics
    unless the term matches a confirmed offering, then ranks eligible terms by
    local demand, scope and verified-offering signal.
- `RankingInterpretationService`
  - Sends deterministic `geographicPatterns()` to the AI and consumes the
    stored adaptive interpretation in the rendered report.
- New migration `2026_12_18_000000_update_local_ranking_prompt_v2.php`
  - Registers `local_ranking.ranking_interpretation` v2 and retires v1.
- `ProspectReportPresentation` and report templates
  - Lead with the adaptive interpretation, per-keyword visibility, sampled
    direction and verified-offering states; unconfirmed offerings remain
    clearly separated and unmeasured items use honest wording.
- `MeasurementPreflight` now includes grid dimensions in the scan fingerprint
  so changed configurations are never compared as ranking movement.

## Before / after examples

Before: Downtown Dental's verified offerings included `pediatric near`, Blue
Bottle's included `cat` and `near union station`, and Deljo's unconfirmed
website candidates were presented as verified offerings.

After: Downtown Dental reports zero verified offerings and five clearly
unconfirmed website candidates; Blue Bottle reports zero verified offerings
and zero unconfirmed candidates; Deljo reports zero verified offerings and
twenty clearly unconfirmed website candidates. Roto-Rooter reports twenty
verified profile-service offerings, of which two are measured and eighteen
are honestly labelled as not measured yet.

Before: Roto-Rooter used a 1 km storefront scan. After: Roto-Rooter uses a
5 km service-area scan. Deljo remains 5 km, hotels remain 3 km, and
visit-based businesses remain 1 km.

Before: Blue Bottle tracked "new coffee shops chicago" and
"best coffee shop to work in chicago". After: Blue Bottle tracks
"coffee near me", "coffee shop south loop chicago" and
"coffee shop hyde park chicago".

## Fresh evaluation

Fifteen businesses were generated through the normal application pipeline with
fresh DataForSEO calls and actual AI generation:

- La Umbreluțe
- Roto-Rooter Plumbing & Water Cleanup
- Deljo Heating, Cooling & Plumbing
- Downtown Dental - Loop
- The Godfrey Hotel Chicago
- Cramer-Krasselt
- Blue Bottle Coffee
- Charles Ifergan Salon
- Chicago Music Exchange
- North Center Auto Service
- Lou Malnati's Pizzeria
- Village West Veterinary
- Hotel Chicago Downtown, Autograph Collection
- The Berghoff Restaurant
- National Underground Group

Codex deterministic preliminary evaluation: 95/100 across all fifteen
fixtures, zero critical failures. Independent ChatGPT visual and intelligence
acceptance remains pending; Codex does not self-award acceptance.

## Costs

Measured fresh-report provider cost: USD 4.403. Measured fresh-report AI cost:
USD 0.142837. Detailed per-operation provider and AI reservation records,
including failed development retries, are in
`cost-detail.json` in the evidence archive.

## Regression

Full suite: 928 passed, 1 known unrelated `MetricServiceTest` ARPU baseline
failure (`0.51` actual vs `10.0` expected in the order-dependent assertion).

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/rhfI73Xr8AzP9lVawRRyils9B8JzWYGbrg17rHnYvEgPMI37TsNxHDckOnNN5shd

Immediately previous La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/n1bD2o1CBUK9OVOiFTQuZXg6e5uXGW78MTyn5t9fJvfkeLQodYMnjtTeVqMFW4jQ

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/SK5nhFGPilU2iAjkC5Jy9zA04AK0Ouefwd9CZvgajWFMqLpaXu6xAbCfNPSBVak3

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/5pW3MmdrEU2RJ9VfHBmWrYUNn6AlNFRSxNIaKtUwXzi1YB98iBxkl2inSNkYsYN2

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/ZbJTCVITa6lFRhR5TiC1a0yWRs8cLU90qwCz2fj0RBxuI2jU8jka5qiChuLS4NyU

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/P5KJAdIg3CQGYlxauhNFHaeE6g81F6PNTm6AuIueYC5onvfNEHCk0PkrU90salsK

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/lWKEM76YMWDlRdnkDenEhNaYHgAzOUZLPLqvMXVy1Ji3H3PadGJ4nTT0lCNFwBbk

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/qMXM8RaOFjHWmCgdA8lQqMRcP14Aqd8CNBufYZuEj9StLwENU8jxsPrH2FrM7QvJ

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/htZBSSqg5p6EstEzpufqTBA9QNVgayBxZ0rTFY6hM3ulkxW7STdjVJqxCUzFbLuA

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/PPk482uJ9Dgs9aG19wTC3aF7zmjkU7F4nNA0KlwYhlPmY5me0d4LMSW89eisTNYw

North Center Auto Service:
https://dev.greplio.com/prospect/report/rsIUeZsh5dncwpHzmSlesO7oOyCB2P78mkJDBth8JGWblHXRiOFFsdpXsivZXDBJ

Lou Malnati's Pizzeria:
https://dev.greplio.com/prospect/report/hDjqJAa7gPp3MaAMM3SvQid4QZCUzWJ0ahf26pF6x9Ndt96qDtqmIlbY8OS4nRnW

Village West Veterinary:
https://dev.greplio.com/prospect/report/2GDRH4pxwIjCtSyjAJdEgZqR549AvfyPvtCyytvi2F5gOwwoyVuVAIL0U00yTcW3

Hotel Chicago Downtown, Autograph Collection:
https://dev.greplio.com/prospect/report/xItvoJw3gmnv6MefkISEvfE4Ywz6jrwrobn9SHM1t8PmPhHRmdhzruN9DayjTKQY

The Berghoff Restaurant:
https://dev.greplio.com/prospect/report/MFrdEmC2ZpeCOKWcJJEwo5C5VIH3NE4KVlQhRrIpxEcUye9yRYRrayN6tOIIKn5s

National Underground Group:
https://dev.greplio.com/prospect/report/Pv9Ywgi3NjG9FeaUI53sKYYokfurIzuTPPC8oPGOiUzzrS6h5Ld0R6hoW1iYZ4D8

Complete evidence archive (signed URL, expires 2026-12-20 UTC):
https://dev.greplio.com/evidence/download/greplio-package-03b1-ranking-intelligence.zip?expires=1797762807&signature=576f00964130e6c2d2810e89f942951591e6b672f06173b56303d44c0510d361

Evaluation results:
https://dev.greplio.com/package-03b1-evidence/evaluation.json

Effective ranking prompts:
https://dev.greplio.com/package-03b1-evidence/effective-ranking-prompts.json

Cost records:
https://dev.greplio.com/package-03b1-evidence/costs.json

La Umbreluțe desktop full report:
https://dev.greplio.com/package-03b1-evidence/screenshots/la-umbrelute-desktop-full.png

La Umbreluțe mobile full report:
https://dev.greplio.com/package-03b1-evidence/screenshots/la-umbrelute-mobile-full.png

La Umbreluțe Geographic Ranking Intelligence section:
https://dev.greplio.com/package-03b1-evidence/screenshots/la-umbrelute-geographic-ranking.png
