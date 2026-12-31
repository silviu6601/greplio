# Independent review — GROWTH-04.1.5 (reviewer agent, not the implementer)

Reviewed SHA: `b6663a7b` on `feature/customer-dashboard`. Working tree inspected read-only; no code
was modified and nothing was pushed.

## Checks run

- `git show b6663a7b` full diff inspected (21 files).
- Targeted suite run sequentially: `tests/Unit/DataForSeoClientTest.php`,
  `tests/Unit/InternationalCategoryResolutionTest.php`,
  `tests/Feature/DataForSeoPurchaseLedgerTest.php`, `tests/Feature/KeywordLifecycleTest.php`:
  **69 tests, 229 assertions, 0 failures**.
- Reproduced the two edge cases below with direct service calls (planner and observation merge).

## Original defects — reproduced and fixed

| Defect | Fixed? | Evidence |
| --- | --- | --- |
| Renamed resume re-buys the same Maps task | Yes | `test_a_renamed_resume_reuses_the_existing_task_instead_of_buying_again`; `PurchaseLedger::key()` no longer includes `provider_period` |
| `50000 Internal Error` Maps task id lost as failed | Yes | `test_a_maps_submission_with_an_internal_error_id_is_kept_as_recoverable`; any task id is kept submitted |
| Absent demand row overwrote valid volume and marked measured | Yes | `test_an_absent_demand_result_is_not_marked_measured`; measured/no_data/missing states |
| Declined keywords re-entering through a historical baseline | Yes | `KeywordRelevanceService::declined` checked before the baseline override; declined applied before `prune()` |
| Market language change causing incompatible ranking refresh | Yes | `DataForSeoEvidenceProvider` mismatch detection and re-baseline with previous scan preserved |
| Pending measurements not progressing across cycles | Partially | `test_a_pending_ranking_measurement_is_recollected_and_cleared_after_completion` passes for an existing keyword; see NEW-1 below |

## New findings

### NEW-1 (P2) — A pending first measurement of a brand-new keyword is never re-planned
`CollectionPlanner::plan()` only re-plans a `pending_measurements` entry when the keyword already
exists in `observation['ranking']`. A `new_ranking` item for a keyword that has never been measured
is therefore dropped after the first submission is still queued, so the observation never attaches
the completed result. Reproduced: a pending `new_ranking` for an absent keyword produced no plan
item. Recommend planning pending `new_ranking` entries with the default 9-point grid and a defined
centre even when the keyword is not yet in `ranking`.

### NEW-2 (P2) — Cleared pending measurements can be resurrected by the merge
`ObservationMerge::overlay()` unions `pending_measurements` from older readings, so a keyword whose
pending intent was cleared after collection is re-added from an older reading on the next merge.
Reproduced with a newer reading (empty pending) and an older reading (one pending): the merge
returned the old entry. This causes a free re-collection of already-recovered results each cycle and
an observed_at refresh, not a duplicate purchase. Recommend making pending intent follow the newest
reading (with a clear-tombstone if union semantics are still needed).

### NEW-3 (P3) — Terminal task errors can be re-read forever
`RecoverDataForSeoTasks` includes `failed` rows with task ids, and `DataForSeoClient::recoverTask()`
returns `pending` on any read error, including `40401 task not found` / `40403 results expired`.
Such rows remain eligible every minute. Recommend marking a row failed when the provider returns a
terminal not-found/expired status, and skipping already-failed rows that are not the recoverable
`50000`-style submissions.

## Verdict

The implementation is functionally sound for the package's stated goals: task identity is separated
from run identity, queued Maps work is recovered by free scheduled reads, failures retain the
provider's numeric status, demand and ranking integrity are corrected, and the international category
edge cases are covered. No critical or P1 defect was found. NEW-1 and NEW-2 should be fixed in a
bounded follow-up before final acceptance; neither causes duplicate purchases or data loss.

## Implementer follow-up (revision `7d46b922`)

All three findings were fixed and re-verified:

- NEW-1: `CollectionPlanner` now keeps a pending `new_ranking` for a keyword not yet in `ranking`
  (`test_a_pending_first_measurement_of_a_new_keyword_stays_planned`).
- NEW-2: `ObservationMerge` keeps the newest reading's pending intent and never resurrects a cleared
  entry from an older reading
  (`test_a_cleared_pending_measurement_is_not_resurrected_by_an_older_reading`).
- NEW-3: `recoverTask()` abandons a task that can no longer be read after the configured threshold,
  so not-found/expired tasks stop being re-read every minute.

Targeted suite after the fixes: 62 tests, 286 assertions, 0 failures. Final full suite recorded in
TEST-RESULTS.md.
