# Package 03B — Geographic Ranking Intelligence

Date: 2026-12-16. Branch: `refactor/ai-gbp-manager`. Baseline: `d2e4a761`.
Package 03 remains `Awaiting independent acceptance`.

## Root causes fixed

1. Every business used one fixed geographic radius regardless of its business
   model or catchment.
2. Geographic measurements were rendered as heatmaps only, without per-keyword
   or per-offering ranking intelligence.
3. The AI Brain had no dedicated local ranking module, so measured evidence
   could not be interpreted through the standard prompt/version/cost registry.
4. Historical reports predating `keyword_highlights` were served from stale
   cached presentation snapshots and could fail with a missing-key error.

## Changes

- `LocalVisibilityService`
  - Added adaptive `scanProfile()`: service-area businesses use a 5 km sample,
    lodging uses 3 km, storefront/visit-based businesses use 1 km.
  - Added `perKeywordRankings()` with found, not-found, top-three, top-ten,
    best position, average observed rank, strengths, weaknesses and gaps.
  - Added `offeringRanking()` linking verified offerings from
    `service_keyword_intelligence` to measured visibility.
- `ProspectReportService`
  - Uses adaptive scan profiles and reuses a prior scan configuration for the
    same keyword when one exists, so future measurements stay comparable.
  - Persists `ranking_interpretation` from the new AI module.
- New `RankingInterpretationService`
  - Uses Admin AI Brain `local_ranking.ranking_interpretation` with
    deterministic fallback when AI generation is unavailable.
- New migration `2026_12_16_202004_register_local_ranking_intelligence.php`
  - Registers the `local_ranking` feature and its structured prompt.
- `ReportSnapshot` now carries a presentation version, forcing historical
  snapshots to recompose instead of serving missing template keys.
- HTML/PDF Geographic Rankings sections now lead with the ranking narrative,
  per-keyword visibility, and verified-offering visibility before heatmaps.
- Historical report templates guard the new keyword-highlight keys.

## Fresh evaluation

Twelve businesses were generated through the normal pipeline with fresh
DataForSEO provider calls and actual AI generation, then replayed once to
persist the new ranking interpretation.

Codex preliminary scores: La Umbreluțe 91, Roto-Rooter 93, Deljo 91,
Downtown Dental 92, The Godfrey 90, Cramer-Krasselt 90, Blue Bottle 87,
Charles Ifergan 89, Chicago Music Exchange 94, North Center Auto 91,
Lou Malnati's 92, Village West Veterinary 90. Zero critical failures.
Independent ChatGPT visual and intelligence acceptance remains pending.

## Costs

Fresh report provider cost: USD 3.5628. Fresh report AI cost: USD 0.057904.
Ranking interpretation AI cost: USD 0.006623. Total measured development
cost: USD 3.627327. Estimated normal production public-audit cost remains
approximately USD 0.35-0.65.

## Regression

Full suite: 922 passed plus the known unrelated `MetricServiceTest` ARPU
failure. AiBrain feature-registry tests were updated for the new
`local_ranking` module.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/Sf5HQ9VYg2kWcCQhtQ92xQlkFJETVTZrApJerBae7dxA8fIJunEQP3XGxvpj4NpK

Immediately previous La Umbreluțe HTML report:
https://dev.greplio.com/prospect/report/n1bD2o1CBUK9OVOiFTQuZXg6e5uXGW78MTyn5t9fJvfkeLQodYMnjtTeVqMFW4jQ

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/1C1VGxcuRZvZ7CCuWl9sPqHUOsrV6UH9z0aRGCUJ6BpHXQwnIpiKK9j0NeeSWpfU

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/pfpKFOVuDzEugc7kX7PaHmeqvITDbyeoKitbBNEYukPUCe7h5bdcTizRY7lbCRqW

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/vn71ZFIWGq5UrJkGrKqkogDXouKuIUIvVCYKT4OHaotyVIFR52oF0JyDJJTOpwTA

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/gAgvv8tLgE3y1M5ptzsVUOp4V6VO2AlpxAUl1A30zCCErfM3ndVfMjk90OfhIh3E

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/PmeHVpuGLf9nFe8KuUKOfDy28yqdEfy3egp7AFxxm1F5wMcRGmYhRydNvcUBd0Kc

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/4nFbBAo0JKCnbz7Kn5kG7dj4muCXjwbTiyDTOpbwVTZeKp3E6dxTgmYf7d0uIYQo

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/2LpbSAkkl4w39vGOIBqRFtueye8A3M558BCqDz1gm0v8me3Fy9ytuaLbiT4Q6JLT

Chicago Music Exchange:
https://dev.greplio.com/prospect/report/QGzf4sMh4wqkpkEQsQwytJ6ypDc6iTUaIAegRmybSG9LVYtePPf1ZeSSOkT9H8p5

North Center Auto Service:
https://dev.greplio.com/prospect/report/QrSUg8Lnw5Un5AHngYbMxq2e7YiDWllvpBHnlJ8IRMuvh1r49hfbeQoia2salamt

Lou Malnati's Pizzeria:
https://dev.greplio.com/prospect/report/zvwDAEhy9UAGWTP4HjXvXB0InhJQ5ijixx34V0G5AJGFiEVkiLbhR2Oc0T8WqQtq

Village West Veterinary:
https://dev.greplio.com/prospect/report/iEfl6nXdLvLkFNlnXuDRBqFRJNXN559phumkzmK45rnscYLWNUHrzMXtifNNZNMP
