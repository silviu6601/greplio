# Greplio — AI Intelligence Inventory

The Admin AI Brain is the mandated central intelligence mechanism. It is real:
17 registered features, 59 active versioned prompts, a research/knowledge/
evaluation/activation lifecycle, a budget guard, and a provider router that
supports OpenAI (Responses protocol, web-search grounding) and DeepSeek
(Responses and chat-completions). Evidence tables: `ai_brain_features`,
`ai_brain_prompts`, `ai_knowledge_versions` (17), `ai_research_runs` (157),
`ai_evaluations` (1), `ai_executions` (552), `ai_improvement_proposals` (13),
`ai_activation_events` (69).

## Feature registry (implementation status)

| Feature | Implementation | Research | Evaluation |
| --- | --- | --- | --- |
| business_manager | foundation | idle | not_evaluated |
| review_replies | pilot | idle | passed |
| profile_optimisation | foundation | failed | not_evaluated |
| scoring_intelligence | implemented | idle | passed |
| prospect_intelligence | pilot | idle | passed |
| local_search | planned | idle | not_evaluated |
| competitors | planned | idle | not_evaluated |
| content | planned | idle | not_evaluated |
| visuals | planned | idle | not_evaluated |
| review_growth | planned | idle | not_evaluated |
| reputation | planned | idle | not_evaluated |
| policy_guard | foundation | idle | not_evaluated |
| reporting | planned | idle | not_evaluated |
| onboarding | active | idle | not_evaluated |
| communication_engagement | active | idle | not_evaluated |
| ui_ux_accessibility | active | idle | not_evaluated |
| messaging | deferred (disabled) | idle | not_evaluated |

## Active prompts (59, selected production-relevant)

- local_search / keyword_discovery v1 — adaptive commercial keyword discovery.
- profile_optimisation / prepared_work_generation v1 — adaptive prepared work.
- prospect_intelligence / report_synthesis v1 — public report synthesis.
- prospect_intelligence / opportunity_prioritization v1 — opportunity ranking.
- prospect_intelligence / outreach_draft v1 — admin outreach draft.
- scoring_intelligence / research v1 — readiness scoring methodology.
- business_manager / business_assessment v1 — business assessment.
- review_replies / review_reply_generation + review_reply_evaluation v1.
- Each feature has shared research / knowledge_synthesis prompts.

See `ai-outputs/ai-brain-features.json` and `ai-outputs/ai-brain-prompts.json`.

## Intelligence architecture

- `AiProviderRouter` — uniform request layer, JSON-schema validation, citation
  extraction from web-search grounding, token/cost estimation.
- `ResearchService` — grounded web research with verified citations and knowledge
  versioning.
- `EvaluationService` — blind evaluation of generated outputs against
  `EvaluationSpecRegistry`.
- `IntelligenceLifecycleService` — draft -> evaluate -> approve -> activate ->
  rollback.
- `BudgetGuard` — per-run/daily/monthly cost limits.
- `AiPricing` — provider price tables (OpenAI configured estimate; DeepSeek
  verified published peak).

## Genuinely adaptive vs hardcoded

The infrastructure is genuinely adaptive (versioned prompts, research,
evaluation, activation, rollback). The Growth Audit's production output is
mostly deterministic in practice:

- `search_intelligence` recorded `mode=fallback, reason=empty_response` for all 5
  reports that have the field. The AI keyword path has not produced a successful
  result in a recorded production run.
- `prepared_work` records `mode=adaptive` with
  `evaluation_type=deterministic_structural_review` and `publication_ready=false`
  for the 3 reports that have the field. The adaptive prompt runs, but the
  safety review is deterministic, not semantic.
- `readiness_score` exists only for 5 reports (methodology v3); 200 completed
  reports have null score.

## Quality concerns

- Generic fallback templates masquerade as premium AI when the provider returns
  empty. The fallback is correctly labeled in metadata, but the customer-facing
  report does not disclose that the intelligence fell back.
- Weak business understanding: provider primary category is trusted verbatim
  (Roto-Rooter -> "Manufacturer").
- Owner-facing instructions are correctly separated from publishable content in
  `prepared_work`, but the structural reviewer only checks shape, not semantic
  quality.
- No deterministic fallback evaluation exists for keyword discovery; the
  fallback is the category dictionary.

## Cost controls

- AI reservations: 416 rows, 364 settled, 52 failed. Reserved (worst case)
  $128.89; estimated $42.12; provider-confirmed $0.
- Prospect AI uses the internal benchmark budget, not public spend.
- `AI_BRAIN_DAILY_COST_LIMIT` / `AI_BRAIN_MONTHLY_COST_LIMIT` and per-run
  `AI_BRAIN_RUN_COST_LIMIT` are configured in `config/services.php`.

## Evaluation methodology

- `EvaluationService` supports blind judging with criteria, pass threshold, and
  typed verdicts. Only `review_replies`, `scoring_intelligence`, and
  `prospect_intelligence` have recorded passed evaluations.
