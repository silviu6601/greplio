# Phase 3 verification

Date: 2026-12-01. Branch: `refactor/ai-gbp-manager`.

## Functional interaction matrix

| Interaction | Source | Automated coverage | Actual result | Status |
| --- | --- | --- | --- | --- |
| Platform-admin access | `AiBrain`, `AiBrainModule` | `AiBrainTest`, lifecycle browser audit | Admin registry and module workspace render; normal user receives 403 | PASS |
| Registry and prompt seeding | `AiBrainSeeder` | `AiBrainTest` idempotency | 14 modules, 30 active prompt versions plus superseded pilot history, and one active knowledge version | PASS |
| Manual research | `AiBrainModule::runResearch`, `ResearchService` | `AiBrainResearchLifecycleTest`; queue fake | Queues one run and suppresses duplicate queued runs | PASS |
| Sync duplicate prevention | `RunAiBrainResearch`, `EvaluateAiBrainProposal`, service dispatch flags | execution-only request and completed-evaluation tests | `--sync` creates no queued duplicate; completed evaluations are no-ops | PASS |
| Scheduled research | `ai-brain:dispatch-research`; scheduler | `AiBrainResearchLifecycleTest` | Dispatches only due modules on the `ai` queue | PASS |
| Grounded live research | `AiProviderRouter`, `ResearchService` | `AiProviderRouterTest`; live pilot evidence | OpenAI web search produced structured findings and verified citations | PASS |
| Citation fabrication | `ResearchService::sourceReferences`, `knowledgeSourceReferences` | lifecycle findings/proposed-knowledge evidence tests | Unverified finding or inline knowledge URLs fail research; query variants map only to provider-returned URLs | PASS |
| Failure and retry | `RunAiResearchJob`, `RunAiEvaluationJob` | research job retry test | Non-final failures return to `queued` with cleared terminal error; final failures remain terminal | PASS |
| No-change outcome | `ResearchService` | lifecycle no-change test; live run `aad687bf…` | Completed with `no_change=true`; no proposal created | PASS |
| Budget and overlap controls | `BudgetGuard`, queue/job locks | lifecycle daily/per-run budget and uniqueness tests | New paid over-budget/duplicate runs are blocked before provider calls | PASS |
| Prompt transparency | prompt registry, module page | `AiBrainTest`, `ai-brain-prompt-inventory.json` | Templates, variables, model settings, output schemas, checksums and synthetic previews visible | PASS |
| Immutable versions | prompt/knowledge models | prompt immutability test | Active prompt content cannot be edited | PASS |
| Evaluation | `EvaluationService` | lifecycle evaluation test; live evaluations 2, 4 and 7 | Deterministic checks and AI evidence both recorded; AI is not authoritative | PASS |
| Approval/rejection | `IntelligenceLifecycleService` | lifecycle approve/reject tests | Both create audit events; rejection does not activate | PASS |
| Activation and rollback | `IntelligenceLifecycleService` | lifecycle activation test; live events | v2 activated and rolled back; corrected v3 activated, rolled back and re-activated with one active proposal | PASS |
| Cost tracking | `AiExecution`, feature totals | provider/lifecycle tests; execution evidence | Per-call prompt/knowledge versions, durations, tokens and costs recorded; unavailable DeepSeek rates are not invented | PASS |
| Active proposal re-evaluation | `EvaluationService` | active-proposal evaluation test | Regression evaluation leaves active knowledge, prompt and proposal state unchanged | PASS |
| Customer-data isolation | global schemas/services | schema isolation test | No intelligence table has `tenant_id`; pilot uses synthetic fixtures | PASS |
| Responsive admin UI | `ai-brain-audit.mjs` | browser audit | 8 views, 4 pause/resume interactions, 320/390/768/1440, 0 issues | PASS |

## Live pilot

- Research: `d1e59cf8-e79a-42c8-9128-0480be6c34c6`
- Follow-up no-change research:
  `aad687bf-f4fb-48b5-896d-663645ba5319`,
  `ba29e766-ac25-421a-8ed6-40053cba8ccc`
- Lifecycle evaluation: `2`
- Instrumented regression evaluation: `4` (nine per-call execution rows)
- Final citation-correction evaluation: `7` (nine per-call execution rows)
- Active proposal: `2`
- Active knowledge version: `3`
- Active review-reply prompt version: `2`
- Estimated research cost total: `$0.416448`
- Evaluation provider cost: unavailable because DeepSeek price rates are not configured.
- Source-provenance check: every inline active-knowledge source URL maps to a
  stored provider-returned URL after query-string normalization.

## Regression and build

- PHPUnit: 526 passed, 0 failed, 0 risky, 2,075 assertions, 65.08s.
- Vite production build: passed.
- Composer validation: passed.
- Laravel Pint: passed.
- Admin Chromium: 8 views, 4 interactions, zero overflow, console errors, page
  errors or CSP violations.

Actual verified source families:

- Google Business Profile review-reply guidance.
- Google prohibited and restricted content policy.

No customer review was used, replied to or published.

## Remaining limitations

- Review Reply Intelligence is a pilot and not connected to customer reviews or Google publishing.
- DeepSeek rates are not configured, so its cost remains `unavailable`.
- AI evaluation supports but cannot bypass deterministic checks or human approval.
- Other modules are registered/configured but their product implementations remain planned.
- Retained history includes earlier evaluation failures that exposed a
  deterministic false positive and the sync duplicate path; both are fixed and
  covered by regression tests.
- Phase 4 has not started.
