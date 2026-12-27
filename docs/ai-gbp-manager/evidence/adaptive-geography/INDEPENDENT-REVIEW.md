# Independent review (separate agent, 27 December 2026)

A reviewer agent that did not write the code checked commit d18ce221 and the changes on top of it, with its own probe tests. It made no provider calls and no DEV writes. This is not the owner's or ChatGPT's acceptance.

## First pass: not clear to advance, eight blockers

| # | Finding | Fix | Second pass |
|---|---|---|---|
| 1 | Retries were not counted by the caps | One ledger row per attempt | Fixed |
| 2 | A later failure erased a recorded charge | A recorded charge is never lowered | Fixed |
| 3 | A gateway page on submission was bought again | Held as ambiguous | Fixed |
| 4 | An unfinished review or post task was saved as empty | Raised as pending | Partly: a network error while reading still slipped through. Fixed afterwards with a regression test |
| 5 | Pending map points were published | Report job waits and collects them | Fixed |
| 6 | Queued waits could exceed the job timeout | 60 s per grid, then requeue | Fixed (timing inferred) |
| 7 | "100 places" wording left in two places | Counted from the data | Fixed |
| 8 | Weakest search chosen by raw count across grid sizes | Compared as shares | Fixed |

Also fixed after review: reconciliation no longer frees a recent or truncated-history request; keyword batches are no longer cut at 200; the estimate counts closer looks for held grids; the closer-look limit is per report.

## Still open (deferred, none lets a safeguard be bypassed)

- The job's uniqueness lock and 15 attempts assume the provider queue clears within about an hour; slower queues mark the report failed while paid tasks stay on record.
- The 5×5 limit can be exceeded by one where an unfinished grid was discarded.
- The estimate can undercount closer looks after a map radius change.
- See also `BACKLOG.md`, "Provider cost control".

## Final pass on commit 0aa0c303

- All eight blockers closed (the remaining network-error path was read and confirmed).
- **One evidence blocker:** the historical grid comparison counted unavailable points as data, including 27 wholly unavailable grids shown as "absent". Recomputed on the 45 grids that pass the product's 5% rule and corrected in `HISTORICAL-VALIDATION.md`. This correction was made after the reviewer's last pass.
- Claim wording tightened in the closure estimate and paid validation.
- Deferred: the queued-step marker is not cleared after a permanent failure, so a later repurchase of that step has no prospect-budget reservation (ledger caps and the pause still apply); a task the provider permanently refuses to return keeps a report pending.
