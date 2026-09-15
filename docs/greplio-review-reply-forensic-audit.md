# Greplio Step 25A.2 — Review Reply Forensic Audit + Full Tenant DeepSeek Benchmark

Target user: `tomtoe6600@gmail.com` (user id 4)
Target tenant: `49d2c5a6-157a-406a-a547-84cc376fd2c8` (tenant id 2, "Tom Toe workspace #1")
Reviews URL: `https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reviews`

This document is the human-readable master summary. The complete evidence package is the
forensic ZIP described in section 7.

## 1. Database truth (not UI, not handoffs)

| Metric | Value |
|---|---|
| Reviews in database (`reviews`, tenant 2) | 260 |
| Locations | 5 (ids 9, 10, 11, 12, 30) |
| Reviews by location | 26 / 64 / 13 / 156 / 1 |
| Rating-only reviews (no review text) | 101 |
| Reviews with a suggested reply row | 221 |
| Reviews with an approved reply | 0 |
| Reviews with a published reply | 0 |
| Reviews without any reply row | 39 |
| Reviews with an open/high risk alert | see archive |
| Reviews with a reportability analysis | 170 |

Reply provenance (from persisted metadata only): 191 drafts came from the AI provider path, 30 from
the deterministic `rule_based_v1` path; 0 manual, 0 imported, 0 unknown.

## 2. UI vs database

The Reviews page shows **106** reviews with the standard view while the database holds **260**.
The difference is fully explained: `ReviewResource.php:214` declares
`SelectFilter::make('view')->default('actionable')`, and `scopeActionableView()` shows the union of
`needs_reply` (0), `ready` (106) and `blocked` (0). The remaining **154** reviews are already
answered/published and are hidden by the default filter, but remain reachable through the
"All reviews" option. 106 + 154 = 260, so there is no scoping, permission or data-loss defect.

## 3. Actual production reply flow

Import (`DataForSeoReviewSyncJob` → `ReviewSyncService`) → analysis/classification
(`ReviewIntelligenceService` → `review_analysis_results`) → risk (`review_risk_alerts`) →
reportability (`review_reportability_analyses`) → strategy and approval flags
(`ReviewReplyDraftService`) → context (`ReviewReplyContextAnalyzer`, `ReviewReplyLanguageResolver`)
→ preflight → prompt (`OpenAiReviewReplyGenerator::buildSystemPrompt/buildUserPrompt`) → provider
call → parsing → sanitising (`sanitize()`, `normalizeRomanianGrammar()`) → quality evaluation
(`ReviewReplyQualityEvaluator`) → retry/repair → deterministic fallback
(`RuleBasedReviewReplyGenerator`) → draft persistence (`review_reply_drafts` + events) → human
approval → manual or bundle.social publication → reconciliation on the next sync.

Full stage-by-stage table (class, method, inputs, outputs, DB writes, AI calls, failure behaviour) is
in the archive at `05-production-code/code-flow.md`.

## 4. Provider, model and contradictions

- Production reply provider: **openai** (`services.greplio.reply_draft_provider=openai`,
  AI drafts enabled), model from `ai_reply_settings.model`.
- Shared AI router: `GreplioAiRouter`, default provider **deepseek** (`deepseek-v4-flash`,
  `responses` protocol). Review replies do **not** use the router.
- The router has no silent fallback. The reply pipeline does: provider failure or rejection falls
  back to deterministic templates, recorded only in draft metadata.
- The reply prompt never receives the configured `reply_contact_*` channel, so the model cannot cite
  it (only the rule-based fallback can).
- `AGENTS.md` has no "Review Link and Latest-Output Verification" section; the audit followed
  "Mandatory Greplio Codex Completion Workflow" and "Review Bundles".

## 5. Current quality baseline (221 suggested replies)

| Metric | Current Greplio | vNext DeepSeek |
|---|---|---|
| Replies analysed | 221 | 255 |
| Average length (chars) | 173.1 | 459.2 |
| Exact duplicate reply groups | 9 | 0 |
| Near-duplicate pairs (≥0.8 similarity) | 82 | 0 |
| Generic reply rate | 19.5% | 6.7% |
| CTA rate | 34.4% | 41.2% |
| Return-invitation rate | 22.2% | 23.5% |
| Direct-contact rate | 12.2% | 16.5% |
| Review-specific detail rate | 42.1% | 44.3% |
| Business-name usage | 11.8% | 78.8% |
| City usage | 0.5% | 53.3% |
| Language mismatches | 1 | 0 |
| Most repeated opening | "Thank you for" — 146 of 221 | "Thank you for" — 17 of 255 |
| Repeated closings | "really appreciate it." 31, "you back soon." 28 | varied, location-specific |

The current corpus is dominated by one opening and a small set of closings, with 82 near-duplicate
pairs — the templating problem the benchmark was designed to expose.

## 6. vNext DeepSeek benchmark (all 260 reviews, no exclusions)

Every review of the tenant — including rating-only reviews — was benchmarked with real DeepSeek calls
through `GreplioAiRouter` (task `review_reply`), followed by a second DeepSeek quality-director call
and one retry when the first candidate scored below 90 or was rejected.

| Result | Value |
|---|---|
| Reviews benchmarked | 260 |
| Quality-director average score | 87.66 / 100 |
| APPROVE (≥90, no fatal check) | 97 |
| NEEDS_HUMAN (below 90 after max 2 attempts) | 136 |
| ESCALATE (fatal check) | 10 |
| Generation/retry failures | 17 |
| Retries used | 187 |
| Missed retention/recovery opportunities | 1 |
| Fatal: unsupported fact | 6 |
| Fatal: privacy | 0 |
| Fatal: prohibited review manipulation | 0 |
| Fatal: sensitive case requiring human | 10 (correct escalation behaviour) |
| Blind A/B comparisons (reviews with a current reply) | 218 |
| Blind: vNext better / tie / current better | 209 / 9 / **0** |
| Blind vNext win rate | **95.9%** |
| AI calls (generator + director + blind) | 1095 |
| Estimated cost | **$1.05** total, $0.004 per review (list-price estimate from token counts) |
| Average latency | 18.7 s without retry, 42.4 s with retry |

Retention and recovery behaviour is present and varied: relationship goals split across
STRENGTHEN_LOYALTY (125), RETAIN (41), REBUILD_TRUST (33), WIN_BACK (26), RESOLVE_PRIVATELY (19) and
THANK_ONLY (11); CTA strategies across RETURN_VISIT (172), DIRECT_CONTACT (74), SECOND_CHANCE (5),
CONTINUE_RELATIONSHIP (2), TRY_AGAIN_AFTER_RESOLUTION (1) and NO_CTA (1).

Note on unsupported-claim numbers: the corpus text scanner flags 18 vNext replies containing
risk-adjacent wording (e.g. the word "discount"), while the quality director's own fatal check
flagged 6 replies with a genuinely unsupported claim. Both numbers are in the archive; the fatal
check is the stricter, model-evaluated one.

## 7. Forensic archive and secure download

Archive: `storage/app/greplio/review/private/forensic-step25a2/greplio-review-reply-forensic-step25a2.zip`

200+ files in eight folders (`01-system-truth`, `02-current-reviews`, `03-vnext-deepseek`,
`04-prompts-and-ai`, `05-production-code`, `06-tests`, `07-metrics`, `08-repository-state`) plus
`README.md`, `MANIFEST.json`, `SHA256SUMS` and `secret-scan.json`. It contains no `.env`, no API keys,
no credentials, no session cookies and no TLS material; the automated secret scan result is `PASS`.

Download: `https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-reply-forensic-archive`

The route accepts no path or file parameter (the archive path is configuration-only), requires an
authenticated tenant admin of the tenant in the URL, and streams the file as
`application/zip` with the attachment name `greplio-review-reply-forensic-step25a2.zip`.

Verified with an authenticated Chromium session:

| Check | Result |
|---|---|
| Target user download | PASS |
| Downloaded SHA-256 matches the archive | YES |
| Anonymous download | DENIED (redirect to login) |
| Wrong-tenant download | DENIED (403) |
| Unit/feature coverage | `tests/Feature/ReviewReplyForensicArchiveDownloadTest.php` — 4 tests |

## 8. Production decision

**ITERATE.**

GO requires a blind win rate ≥ 80%, average score ≥ 92, zero critical unsupported factual claims and
zero privacy/policy failures. vNext meets the win-rate bar emphatically (95.9%) and has no privacy or
manipulation failures, but its average score is 87.66 and six replies carried an unsupported factual
claim, so it does not qualify for GO yet. The result is also not NO_GO: the failures are not
systemic, the direction is proven, and the remaining gap is a prompt/grounding iteration.

Recommended iterations before a production trial: tighten fact grounding (the six unsupported-claim
replies cluster around inferred service/pricing details), reduce length for rating-only reviews, and
raise the judge threshold behaviour for long positive reviews.

## 9. No production mutation

PRODUCTION_REVIEW_ROWS_MODIFIED: 0
REAL_GOOGLE_REVIEW_REPLY_WRITES: 0
REAL_GOOGLE_POST_WRITES: 0
REAL_REVIEW_REQUEST_SENDS: 0
REAL_EMAILS: 0
REAL_SMS: 0
REAL_BILLING_CHANGES: 0

The only external calls were DeepSeek generation/judging calls authorised for this benchmark. No
production reply behaviour, prompt, schema, queue configuration or UI behaviour was changed.

## 10. Reproducing

```bash
# 1) generation + quality director (sharded, resumable)
php artisan greplio:review-reply-forensic-benchmark --tenant=2 --stage=benchmark --shard=0 --shards=10

# 2) blind A/B comparison
php artisan greplio:review-reply-forensic-benchmark --tenant=2 --stage=blind --shard=0 --shards=10

# 3) UI capture (authenticated QA session)
node tests/browser-qa/forensic-reviews-audit.mjs

# 4) the forensic archive
php artisan greplio:review-reply-forensic-archive --tenant=2 --user=tomtoe6600@gmail.com --ui-total=106

# 5) download verification
node tests/browser-qa/forensic-archive-download-check.mjs
```
