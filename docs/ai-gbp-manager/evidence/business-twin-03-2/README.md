# GREPLIO BUSINESS-TWIN-03.2 (30 December 2026): not complete

On DEV. Start revision `3b151478`, branch `feature/customer-dashboard`. No database migration.
Open: the unattended daily run, the live review reply and part of the task evaluations. No independent acceptance yet.

## Fixed, reproduced first (6 tests failed before the change)

| Defect | Now |
|---|---|
| An empty connected value was filled from the public listing | Stays empty; unreadable is `unknown`, expired is `stale` |
| A service the owner declined could still be offered | Removed from drafts, posts and analysis; reported if Google still lists it |
| The context had no stable version | Version 3 with a fingerprint that ignores timestamps |
| Two attempts on one model lost a configuration snapshot | Each attempt has its own id and snapshot; unrecorded failures are saved |
| Re-reading an unchanged profile produced a new content hash | Observation times are left out of the hash |
| The preview fixture used an action the output schema rejects | Uses real actions |
| Live tasks with only drafts looked configured | "Unconfigured: draft only" |
| The audit sent the same coverage ledger three times | Sent once |

## Requirements

Tests: `BusinessFoundationTest` (F), `BusinessTwinTest` (T), `BusinessIntelligenceAccuracyTest` (A), `AiTaskControlCenterTest` (C).

| ID | Requirement | Proof | Status |
|---|---|---|---|
| BT32-01 | Field mapping | `BUSINESS-TWIN-FIELD-MAP.md`, F, DEV | Done |
| BT32-02 | Empty, null, false, zero, unknown | F, A, DEV provenance | Done |
| BT32-03 | Provenance | DEV Business Twin JSON | Done |
| BT32-04 | Owner confirmed and declined persist | F, A | Tests only; no owner answer on DEV |
| BT32-05 | One shared context | F, A | Assessment, drafts, posts, audit facts, replies. Not every AI feature reads it in full (weekly advice, review themes) |
| BT32-06 | Website evidence | F, DEV run | Done; started by hand on DEV. The site is a hosting placeholder, so no services were found |
| BT32-07 | Originals for administrators | T, DEV | Done. The browser check found the listing response hidden behind a reused purchase; fixed and rechecked |
| BT32-08 | Review strategy | A, T | Unchanged and tested; no live reviews |
| BT32-09 | Daily collection and recovery | T, A | Tests only since 03 |
| BT32-10 | Unattended scheduled run | Schedule list | **Pending**: first due 31 December 05:22 Europe/Bucharest |
| BT32-11 | No duplicate paid requests | T | Tests only |
| BT32-12 | OpenAI generation and research | DEV run 263 | Verified |
| BT32-13 | Invoked tasks have traceable configurations | C, catalogue | Partial: tasks with only drafts are flagged, not activated (owner decision) |
| BT32-14 | Per-attempt snapshots | F, DEV executions 2987 and 2988 | Done |
| BT32-15 | Success and failure history | F | Done |
| BT32-16 | Task evaluations | F | **Partial**: general safety checks added; the full case set in the brief and OC-06 are not done |
| BT32-17 | Model or prompt change invalidates | code, T | Done |
| BT32-18 | Reply drafts | none | **Blocked**: the connected business has no reviews |
| BT32-19 | Consistent Home, Opportunities, Locations | DEV screens | Home and Opportunities checked; Locations not captured |
| BT32-20 | Retention and launch blockers | `BUSINESS-TWIN.md` | Documented, not solved |
| BT32-21 | Tenant isolation | DEV 404 and 403, T | Done |
| BT32-22 | Responsive browser check | DEV | Data tab at 1440, 768, 390, 320; other owner screens, AI tasks and one task at 1440 and 390; AI history at 1440 |
| BT32-23 | Existing behaviour preserved | full suite | Done |
| BT32-24 | Ready for Keyword Research | interface in `BUSINESS-TWIN.md` | Documented; Package 04 not started |

## Real provider runs on DEV

| Run | Result | Tokens in / out | Estimated cost |
|---|---|---|---|
| OpenAI research, run 263 (profile module) | completed, 3 web searches, 3 cited sources, proposal left unapproved | 17,924 / 2,966 | $0.2620 |
| DeepSeek profile audit, execution 2988 | completed | 33,410 / 1,251 | $0.0052 |

No DataForSEO purchase. Nothing was published to Google.

## Audit size, same stored evidence

| Execution | Input | Output | Cost | Time |
|---|---|---|---|---|
| 2986 before | 42,315 | 4,431 | $0.0087 | 17.6 s |
| 2988 after | 33,410 | 1,251 | $0.0052 | 6.1 s |

Findings went from 6 to 5: the optional remark that the business name looks like a placeholder is missing. One run
cannot show whether the smaller input or model variation caused it.

## Checks

Full suite: 1463 passed, 8695 assertions. `qa-surfaces`: 112 page loads, 0 problems. Browser:
`node scripts/qa-business-twin-032.mjs`, no console or HTTP errors, no sideways scroll, another workspace 404,
admin URL 403 for the owner. Admin screens were checked with a temporary administrator account, deleted
afterwards. For `admin-originals-*.png` it was briefly a member of the business's workspace. Screens showing
identifiers are left out. "Before" screens: `../business-twin-03-1/`.
