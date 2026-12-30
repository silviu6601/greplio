# AI-ROUTING-01: DeepSeek V4.1 Flash standard and owner lock (30 December 2026)

Status: implemented on DEV, checked signed in, **awaiting independent review**. Not self-accepted.

## Follow-up, 30 December 2026: owner decision "run all on deepseek"
This replaces the "blocked" statements below and the private-data rows of `MAPPING.md`, which describe the first delivery.
The 14 private-data operations now run on DeepSeek (`deepseek.private_data = true`). No written processor terms are
recorded. Targeted tests: 35 passed; the full suite was not re-run. Signed in on DEV with
`scripts/qa-ai-routing-01-private.mjs`: business assessment (execution 3008) and profile optimization audit (3010)
succeeded on `deepseek-flash`; a website article draft was saved (content item 272, cost reservation 5499, about
USD 0.0004) and stayed after reload, at 1440 and 390, with no console errors or sideways scroll. The script's
"draft after reload: false" is a wrong check: it looked for the English topic, and the saved title is Romanian.
Review reply and weekly advice were not run.

Found, not fixed: a successful article draft writes no AI history row (the post drafter has the same code path), so
last success, tokens and cost on its AI task page stay empty. The call is in the cost ledger.

Screens: `screens/private-task-permitted-*.png`, `screens/private-article-draft-*.png`.

## Read this first
- **14 live operations are blocked on DEV** because they read review text or private business facts and DeepSeek has
  no approved processor terms. They record `blocked`, send nothing and do not fall back. Customers see "This AI step
  is not available yet." Nothing was de-identified automatically. Collection is unaffected.
- Research no longer searches the open web. It reads the module's approved pages only.
- Thinking on/off per task is set but not measured. No model comparison was bought.
- Live review data was not used; AI behaviour was checked with invented input.

## Requirements
| # | Acceptance check | Result | Proof |
|---|---|---|---|
| 1 | All text operations resolve to DeepSeek Flash | Pass (132 of 132; 58 were OpenAI) | `MAPPING.md`, `inventory-*.json` |
| 2 | Requests match what Admin shows | Pass | `AiRoutingPolicyTest`, `runtime-evidence.json` |
| 3 | No legacy OpenAI text bypass | Pass (stored settings, env, config, router boundary) | `AiRoutingPolicyTest`, `AiProviderRouterTest` |
| 4 | Research and evaluation included | Pass | research run 264, judge executions |
| 5 | Every operation visible and configurable | Pass | AI tasks screens |
| 6 | Approved prompts and history preserved | Pass (3 new versions, same wording) | `routing_migration` events |
| 7 | Unauthorized activation rejected | Pass in tests; on DEV only the owner account exists for this check | `AiTaskControlCenterTest`, `AiRoutingPolicyTest` |
| 8 | Unauthorized alternative test and rollback rejected | Pass | DEV `alternative-test-refused`, tests |
| 9 | Failure cannot reach another provider | Pass in tests (one request, then error) | `AiRoutingPolicyTest` |
| 10 | Private data safeguards | Pass (blocked, recorded) | DEV article draft, AI history |
| 11 | Scheduled jobs follow the policy | Pass for the queued research job; the unattended daily run was not observed | run 264 |
| 12 | Image generation planned, inactive | Pass | AI tasks row `planned.gbp_post_image` |

## Tests
Full suite after the change: see `test-results.txt` (1,512 passed). Surface gate: 112 page loads, 0 problems.
Browser: `scripts/qa-ai-routing-01.mjs` (admin, 1440 and 390) and `scripts/qa-ai-routing-01-dashboard.mjs`
(customer, 25 sidebar pages at 1440 and 390, no console errors or sideways scroll).

## Runtime on DEV
Five executions after the change, all DeepSeek, about USD 0.0024 recorded: two task tests, one judge, one research
run and one blocked article draft (not sent).

## Configuration migration
`ai:apply-routing-policy` created new active versions for `profile_optimization_audit`, `weekly_action_advice` and
`profile_assessment_reviews_v2`, which named `openai / gpt-6-luna`. Those OpenAI versions had been approved and
activated earlier the same day during BUSINESS-TWIN-03.3 testing. Old versions are kept as superseded.

## Left on DEV
Two QA drafts on review reply: v3 (proposes OpenAI, not permitted) and v4 (tested, not approved). Neither runs.

## Decision needed from the owner
How to unblock private operations: written DeepSeek processor terms, or a de-identification design per operation.
