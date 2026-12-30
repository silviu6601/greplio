# BUSINESS-TWIN-03.1: AI Brain control centre (30 December 2026)

**Verdict: not complete.** Visual acceptance awaits independent review.

## Defects, reproduced then fixed

| Defect | Before | After |
|---|---|---|
| A suggested services, B phone, C review total, F split recommendations | fixed in commit 20a6dd5f | unchanged; evidence in `../business-twin-03-1/` |
| D admin model choice not effective | only two operations changeable; `business_assessment` stored `route: research`, so admin showed the OpenAI research model while DeepSeek ran | one resolver for admin and runtime; every called task is configurable |
| E hidden instructions | business assessment, review reply, keyword classification, prioritization retry, free-audit replies and audit schedule appended or held text outside the registry | all in `AiTaskGuardrails` or stored prompts, and shown in the preview |

## DEV journey (signed in as a temporary administrator, rights removed afterwards)

| Step | Result | Proof |
|---|---|---|
| 1-2 open task, see provider, model, prompt | done | `task-1440.png` |
| 3-4, 8-9 candidate with `deepseek-v4-pro` and changed wording, new version v3 | done | `change-modal-1440.png`, `draft-1440.png` |
| 5-7, 11 paid test against the version in use, execution history | passed | `tested-1440.png`, `activation-history-and-comparison.txt` |
| 10 preview of a version that is not in use | done (run after the rollback) | `preview-candidate-1440.png` |
| 12 approve and activate | done | `activated-tasks-1440.png` |
| 13-14 real assessment uses it | `deepseek-v4-pro`, prompt v3 | `real-run-new-model.txt`, `execution-new-model-1440.png` |
| 15 unrelated tasks unchanged | judge and review reply versions unchanged | `activation-history-and-comparison.txt` |
| 16-17 roll back, real assessment again | `deepseek-flash`, prompt v2 | `real-run-restored.txt`, `history-final-1440.png` |

The change applied to the DEV-wide task for the minutes between activation and rollback; DEV holds only test businesses.
The real assessments were dispatched by hand, not by the scheduler.

## Requirement status (task sections)

| § | State |
|---|---|
| 4 provider research | Partial: DeepSeek models and limits verified today; OpenAI not verified (configured key returns 401) |
| 5 field matrix | Partial: coverage table and rules in `BUSINESS-TWIN.md`; listed fields still unmapped |
| 6 canonical context | Partial: used by business assessment and reply drafts; other features keep their own inputs |
| 7-9, 11-13 control centre, inventory, resolution, editor, prompts, versions | Done, except fallback policies (none supported) |
| 10 providers | Done |
| 14 experiments | Partial: candidate against active; fact or policy checks only for assessment and reply |
| 15 snapshots | Partial: new executions only; several callers record successes only |
| 16 business understanding | Assessment run on the test clinic; phone and zero services correct |
| 17-18 daily sync and scheduler | Code and tests only; automatic run not yet observed (first due 31 December 05:22 Europe/Bucharest) |
| 19 authorized reviews | Not proven live: the connected business has no reviews |
| 20-22 opportunities, customer UX, Advanced Twin | As delivered in 03.1 |
| 23 retention | Open: provider terms unresolved, launch blocker |
| 24 tests | 1451 passed |
| 25 live verification | Admin and customer screens done; review reply and scheduler proof missing |
| 27 project rule | Added to AGENTS.md |

## External effects

No Google publication, message, charge or new review collection. Paid DeepSeek calls: one task test (candidate,
active and judge) and two real assessments, a few US cents at most. The connection test calls are free.
The temporary account `qa-admin-temp@greplio.test` remains, without administrator rights.
