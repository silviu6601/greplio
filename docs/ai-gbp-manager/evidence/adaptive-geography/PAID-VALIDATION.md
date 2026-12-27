# Paid validation: queued against live, and nested expansion (27 December 2026, DEV)

Authorised ceiling $0.10. **Actual charge $0.0650** (the estimate was $0.065). Balance 49.9942 → 49.9292 USD. One commercially relevant search, "emergency dentist", for one Chicago dental practice, 1.9 miles (3,000 m) each way. The emergency spending pause stayed on for every other process.

| Run | Points | Newly bought | Charged | Wall time | Unavailable | Top three at | Found at |
|---|---|---|---|---|---|---|---|
| Queued 3×3 | 9 | 9 | $0.0054 | 17.6 s | 0 | 1 | 1 |
| Queued 5×5 (expansion) | 25 | **16** | $0.0096 | 20.6 s | 0 | 1 | 2 |
| Live 5×5 | 25 | 25 | $0.0500 | 30.6 s | 0 | 0 | 2 |
| Queued 5×5 asked again | 25 | **0** | $0.0000 | 0.2 s | 0 | 1 | 2 |

## Queued against live (same 25 coordinates, minutes apart)

- 24 of 25 points returned the identical position or the identical "not found".
- The business was found at the same two points by both. Position differed at one of them by 4 places, which moved it in or out of the top three there.
- Competitors: the four leading listings and their order matched; top-three counts were identical for three and differed by one point for the fourth; 9 of the 10 leading names were shared.
- Time from submission to answer: queued 16–21 s (median 18 s), live 2–13 s (median 4 s).
- Unit price: queued $0.0006, live $0.0020.

## Nested expansion

All 9 coordinates of the 3×3 are among the 25 of the 5×5 and carried the same answers; only 16 points were bought.

## Ledger and reconciliation

50 purchases, 50 completed, 50 task identifiers, 1 attempt each, $0.0650. The provider's own task list, filtered to the `greplio:dev:` tag, showed 37 tasks ($0.039) right after the run and all 50 ($0.065) a few minutes later (the first reading was seen on screen and not saved; the final one is in the evidence): **the list lags behind the charge**. Reconciliation therefore no longer treats a missing task as uncharged until six hours have passed.

## Decision

Queued mode is the default for report building. Live stays available for interactive screens, with no automatic fallback from queued to live.

## Limits

One search, one business, one time of day. It shows the two modes can agree closely; it does not measure how often they differ. A one-point difference in nine or twenty-five samples is visible in a percentage, so the report states counts of locations, not precise percentages.
