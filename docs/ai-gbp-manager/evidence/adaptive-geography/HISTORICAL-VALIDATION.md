# Smaller grids against stored 100-point grids

Retrospective subsampling of 78 complete stored 10×10 grids (9 businesses, 78 searches). No provider request was made. This is not new measurement, and a 10×10 grid has no exact centre, so the subsets only approximate the 3×3 and 5×5 now used.

"Top three" and "first twenty" are shares of sampled points. "Changed actions" counts a move between this comparison's three simple classes: protect (top three at half or more), improve (found at half or more), build.

## All alignments

| Subset | Top-three difference mean / max | First-20 difference mean / max | Top three missed entirely | First 20 missed entirely | Changed actions |
|---|---|---|---|---|---|
| 3×3 {0,4,9} | 3.1 / 43.9 pp | 3.7 / 28.4 pp | 2 of 34 | 2 | 2 of 78 |
| 3×3 {0,5,9} | 2.9 / 28.9 pp | 3.8 / 38.9 pp | 5 of 34 | 4 | 2 of 78 |
| 3×3 {1,4,8} | 1.7 / 14.8 pp | 2.7 / 23.8 pp | 3 of 34 | 2 | 1 of 78 |
| 3×3 {1,5,8} | 1.6 / 14.9 pp | 2.0 / 38.9 pp | 4 of 34 | 3 | 1 of 78 |
| 5×5 {0,2,4,6,8} | 0.8 / 9.0 pp | 0.8 / 15.0 pp | 1 of 34 | 0 | 1 of 78 |
| 5×5 {0,2,4,7,9} | 1.2 / 20.6 pp | 1.7 / 22.0 pp | 2 of 34 | 1 | 2 of 78 |
| 5×5 {0,2,5,7,9} | 1.2 / 14.0 pp | 1.8 / 18.0 pp | 4 of 34 | 1 | 1 of 78 |
| 5×5 {1,3,5,7,9} | 0.7 / 12.7 pp | 1.1 / 10.0 pp | 3 of 34 | 1 | 1 of 78 |

## By business type

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| auto repair | 8 | 0.2 / 2.0 pp | 0 | 0.2 / 2.0 pp | 0 |
| bakery | 8 | 5.4 / 14.8 pp | 0 | 2.2 / 13.0 pp | 0 |
| dentist | 12 | 6.7 / 19.7 pp | 1 | 2.8 / 7.0 pp | 1 |
| florist | 8 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| hotel | 8 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| music retail | 8 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| plumber | 20 | 5.6 / 43.9 pp | 1 | 2.0 / 20.6 pp | 1 |
| restaurant | 6 | 1.0 / 6.1 pp | 0 | 0.2 / 1.0 pp | 0 |

## By strength on the full grid

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| absent | 34 | 0.0 / 0.0 pp | 0 | 0.0 / 0.0 pp | 0 |
| low | 18 | 3.3 / 14.8 pp | 0 | 0.8 / 4.8 pp | 0 |
| strong | 17 | 5.0 / 43.9 pp | 2 | 1.9 / 20.6 pp | 2 |
| weak | 9 | 11.1 / 28.9 pp | 0 | 5.3 / 13.0 pp | 0 |

## By search wording

| Group | Grids | 3×3 mean / max | 3×3 changed actions | 5×5 mean / max | 5×5 changed actions |
|---|---|---|---|---|---|
| "near me" wording | 31 | 3.1 / 19.7 pp | 1 | 1.3 / 13.0 pp | 1 |
| service or category wording | 47 | 3.2 / 43.9 pp | 1 | 1.2 / 20.6 pp | 1 |

## The expansion rule

A 3×3 screen is "mixed" when some but not all points are in the top three, or none is but the business is still found.

| Screen | Grids | Top-three difference mean / max | Changed actions | Top three missed |
|---|---|---|---|---|
| Mixed (expand to 5×5) | 31 | 7.8 / 43.9 pp | 2 | 2 |
| All alike (keep 3×3) | 47 | 0.0 / 1.0 pp | 0 | 0 |

## Limits

- One stored observation period per grid; it says nothing about change over time.
- The sample is small and uneven across business types, so type rows are indications only.
- The product expands at most four searches per report; a fifth mixed search stays at 3×3 and is labelled with its own sample size.
