# Previous paid run reconciliation — `growth-04-1-4-fresh`, location 106

Investigated revision: `e3dd93e6`. Reconcile every operation of the interrupted 2026-12-31 run.

## Provider-side source

Free `id_list` reads on `v3/serp/id_list` and `v3/keywords_data/id_list` for 12:30–13:10 UTC,
then per-task free reads on `v3/serp/google/maps/task_get/advanced/{id}`.

## Result

| Category | Count | Provider outcome | Local before | Local after recovery |
| --- | --- | --- | --- | --- |
| Maps `task_post` | 43 | all 43 `20000 Ok` (34 returned `20100` at submit; 9 returned `50000 Internal Error` but completed anyway) | 34 submitted + 9 failed | 43 completed |
| `keywords_for_keywords` | 2 attempts | `50301 3rd Party API Service Unavailable` (Google Ads outage), not charged | 2 failed, cost 0 | unchanged, diagnostics retained |
| `autocomplete` | 2 attempts | completed and charged `0.002` each | 2 failed, cost 0 (wrong) | 2 failed, cost `0.002` each, `charged_unreadable` |
| `keywords_for_site` | 2 attempts | `50301`, not charged | 2 failed, cost 0 | unchanged |

The 9 Maps tasks marked "Internal Error" were never lost: each had a task id and each later returned
`20000 Ok` with results. The new submission logic keeps a task id as submitted/recoverable and the new
`dataforseo:recover-tasks` scheduler recovered all 43 results with free reads.

## Audit classification

- Submitted: 34
- Failed at submission but actually accepted and completed: 9 (now recovered)
- Genuinely failed keyword API requests: 4 (Google Ads third-party outage, uncharged)
- Failed-but-charged autocomplete requests: 2 (live answer cannot be re-read; cost corrected)
- Pending at provider after the run: 0
- Unresolved after reconciliation: 0

No replacement purchase was made. Task identifiers and credentials are omitted from public evidence.
