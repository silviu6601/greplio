# Smaller grids against stored 100-point grids

Retrospective subsampling of 45 usable stored 10×10 grids (9 businesses, 45 searches) out of 78 stored. The other 33 have more than 5% unavailable points and are excluded, as the product excludes them; an earlier version of this document counted them and was wrong. Remaining unavailable points (at most 5 per grid) are left out of the shares. No provider request was made. This is not new measurement, and a 10×10 grid has no exact centre, so the subsets only approximate the 3×3 and 5×5 now used.

"Top three" and "first twenty" are shares of sampled points. "Changed actions" counts a move between this comparison's three simple classes: protect (top three at half or more), improve (found at half or more), build.

## All alignments

| Subset | Top-three difference mean / max | First-20 difference mean / max | Top three missed entirely | First 20 missed entirely | Changed actions |
|---|---|---|---|---|---|
| 3×3 {0,4,9} | 4.1 / 28.9 pp | 5.9 / 28.4 pp | 2 of 30 | 2 | 1 of 45 |
| 3×3 {0,5,9} | 4.4 / 28.9 pp | 5.8 / 38.4 pp | 4 of 30 | 3 | 1 of 45 |
| 3×3 {1,4,8} | 2.5 / 14.8 pp | 4.1 / 23.8 pp | 3 of 30 | 2 | 1 of 45 |
| 3×3 {1,5,8} | 2.5 / 14.9 pp | 2.6 / 11.7 pp | 3 of 30 | 2 | 1 of 45 |
| 5×5 {0,2,4,6,8} | 1.1 / 9.0 pp | 1.4 / 15.0 pp | 1 of 30 | 0 | 1 of 45 |
| 5×5 {0,2,4,7,9} | 1.5 / 13.0 pp | 2.9 / 22.0 pp | 2 of 30 | 1 | 1 of 45 |
| 5×5 {0,2,5,7,9} | 1.9 / 14.0 pp | 2.9 / 18.0 pp | 3 of 30 | 1 | 1 of 45 |
| 5×5 {1,3,5,7,9} | 1.0 / 11.0 pp | 1.8 / 10.0 pp | 2 of 30 | 1 | 1 of 45 |

## By business type

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| auto repair | 3 | 0.7 / 2.0 pp | 0 | 0.7 / 2.0 pp | 0 |
| bakery | 3 | 9.4 / 13.9 pp | 0 | 4.3 / 13.0 pp | 0 |
| dentist | 11 | 7.3 / 19.7 pp | 1 | 3.1 / 7.0 pp | 1 |
| florist | 3 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| hotel | 3 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| music retail | 5 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| plumber | 13 | 5.3 / 28.9 pp | 0 | 1.5 / 8.0 pp | 0 |
| restaurant | 4 | 1.5 / 6.1 pp | 0 | 0.2 / 1.0 pp | 0 |

## By strength on the full grid

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| absent | 5 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| low | 17 | 2.6 / 10.1 pp | 0 | 0.5 / 3.0 pp | 0 |
| strong | 14 | 2.9 / 19.7 pp | 1 | 0.9 / 5.0 pp | 1 |
| weak | 9 | 11.1 / 28.9 pp | 0 | 5.3 / 13.0 pp | 0 |

## By search wording

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| "near me" wording | 18 | 4.5 / 19.7 pp | 1 | 1.9 / 13.0 pp | 1 |
| service or category wording | 27 | 3.9 / 28.9 pp | 0 | 1.3 / 8.0 pp | 0 |

## The expansion rule

A 3×3 screen is "mixed" when some but not all points are in the top three, or none is but the business is still found.

| Screen | Grids | Top-three difference mean / max | Changed actions | Top three missed |
|---|---|---|---|---|
| Mixed (expand to 5×5) | 27 | 6.8 / 28.9 pp | 1 | 2 |
| All alike (keep 3×3) | 18 | 0.1 / 1.0 pp | 0 | 0 |

## Limits

- One stored observation period per grid; it says nothing about change over time.
- The sample is small and uneven across business types, so type rows are indications only.
- The product expands at most four searches per report; a fifth mixed search stays at 3×3 and is labelled with its own sample size.
