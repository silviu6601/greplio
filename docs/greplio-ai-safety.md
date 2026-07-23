# Greplio AI Safety

## Core Guarantees

1. **No automatic Google publishing.** All AI replies are drafts. A human must review and publish.
2. **No automatic review reporting.** Reportability analysis is diagnostic only.
3. **No fake reviews or review gating.**
4. **No incentives for reviews.**
5. **No AI auto-replies to Google.** Every reply is a suggestion, not a post.

## AI Reply Guards

### Prompt Engineering
- System prompt explicitly forbids: compensation offers, review change requests, invented details, internal jargon
- Third-party perspective guard: neutral phrasing for witness/viral reviews
- Language-specific rules: Romanian diacritics, natural grammar enforcement

### Quality Evaluation (Pre-Upload)
The `ReviewReplyQualityEvaluator` checks every AI output for:
- Empty or useless replies
- Language mismatch with expected language
- Broken diacritics (especially Romanian)
- Unsupported/invented topics
- Near-duplicate templates
- Compensation/discount offers
- Review change requests
- Promotional/SEO keyword stuffing
- Sensitive inferred topics (food, service, etc. without grounding)
- Rating-only reply inventing visit details
- Positive review replies that apologize
- Negative review replies that ignore the complaint

### Fallback Behavior
When AI output fails quality checks:
1. First retry: rewrite with specific fix instructions
2. If still fails: use deterministic RuleBasedReviewReplyGenerator
3. Fallback templates are multilingual and rating-aware
4. Rating-only reviews skip AI entirely and use safe templates

### JSON Robustness (Risk Triage)
- Risk triage no longer uses unsupported `json_object` response format
- Uses `safeDecodeJson` for resilient parsing
- Handles markdown-fenced JSON
- Handles extra text around JSON
- Clean fallback on malformed JSON with preserved reason

## What AI Never Does

| Prohibited | Detection |
|---|---|
| Offer compensation/discounts/gift cards | Blocked phrases + quality check |
| Ask to change/remove review | Pattern matching |
| Invent visit details for rating-only | `rating_only_invented_details` check |
| Use "your wife/anniversary" for third-party reviews | Prompt guard + unsupported topics |
| Mention internal risk scores, AI, or debug wording | Prompt guard |
| Use SEO keyword-stuffed language | Promotional claim check |
| Promise investigation or follow-up | Unsafe follow-up check |
| Use "needs approval" in reply text | Pattern matching |

## Audit Commands

```bash
# Check reply quality across tenant
php artisan greplio:audit-review-reply-quality --tenant=2 --limit=200

# Export for offline analysis
php artisan greplio:export-review-replies --tenant=2 --all --format=jsonl

# Doctor AI reply configuration
php artisan greplio:doctor-ai-reply --tenant=2

# Smoke test AI generation without posting
php artisan greplio:test-ai-reply-draft --tenant=2 --review=123
```

## Fallback Rate Monitoring

## AI-First Rule

**When an AI feature flag is enabled, Greplio must attempt the AI provider first.**

Fallback to deterministic/rules-based output is only allowed when:
- AI is explicitly disabled by effective config/settings (global env or tenant/location override)
- the provider fails (network error, rate limit, HTTP error, invalid response)
- AI output fails quality validation
- a retry fails
- a safety gate requires fallback (e.g., blank response, forbidden phrase)

Greplio must never silently fall back to deterministic output because of:
- missing settings rows (use global env config as default)
- wrong provider defaults (when AI is enabled, provider resolves to the configured AI provider)
- stale config
- import/cron/Horizon context differences from manual commands

### Effective AI Config Resolution

Each AI-capable feature resolves its enabled state as follows:

| Feature | Config Key | Default |
|---|---|---|
| Review Reply Drafts | `GREPLIO_AI_REPLY_DRAFTS_ENABLED` + per-tenant/location `AiReplySetting.enabled` | env `false` |
| Reportable Reviews | `GREPLIO_REVIEW_REPORTABILITY_AI_ENABLED` | env `false` |
| Risk Alert Triage | `GREPLIO_RISK_TRIAGE_AI_ENABLED` | env `false` |
| Location SEO Suggestions | `GREPLIO_LOCATION_SEO_AI_ENABLED` | env `true` |

Review Replies have a layered settings system (location > tenant > env). Reportability, Risk Triage, and Location SEO use global env config only.

### Standardized Diagnostics

Every AI-capable feature records these diagnostic fields in metadata/logs where applicable:

- `generation_trigger` / `analysis_trigger` / `triage_trigger`: What triggered generation (`dataforseo_import`, `daily_cron`, `manual_regenerate`, `health_check`)
- `ai_enabled_resolved`: The effective enabled state (boolean)
- `ai_enabled_source`: Where the setting came from (`env`, `tenant`, `location`, `default`)
- `ai_disabled_reason`: Why AI was not attempted (null if attempted)
- `provider`: The AI provider used
- `provider_attempted`: Whether the provider was called
- `provider_succeeded`: Whether the provider returned a valid result
- `model`: The AI model used
- `fallback_used`: Whether fallback was used
- `fallback_reason`: Why fallback was used
- `force_used`: Whether AI was force-enabled despite a disabled setting

### Cron / Horizon AI Behavior

Every scheduled or queued job that generates AI analysis:
- Must attempt AI first when the feature flag is enabled
- Must include a trigger identifier in metadata
- Must log when AI is skipped
- Must not silently use fallback because of missing `ai=true`/`force` options

The `DailyMonitoringService` dispatches `DataForSeoReviewSyncJob` (which generates reply drafts), `GenerateLocationSeoSuggestionsJob` (which generates SEO suggestions), and other jobs. Each job path uses the same service and resolver as manual commands.

## Health Checks

```bash
# Full AI-aware health check
php artisan greplio:advanced-monitoring-health --tenant=2

# JSON output for automation
php artisan greplio:advanced-monitoring-health --tenant=2 --json

# Check specific sections
php artisan greplio:advanced-monitoring-watchdog --tenant=2 --section=reviews --section=policy-cache
```

The health command checks:
- AI Reply Drafts config: enabled, provider, model, reasoning effort, max output tokens
- Reportability AI config: enabled, model, reasoning effort
- Risk Alert Triage config: enabled, model, reasoning effort
- Location SEO AI config: model, reasoning effort, max output token warnings
- **AI fallback health**: recent `provider_disabled` rows when AI is enabled, `provider_attempted=false` on imports
- Fallback rate by feature
- Secret/password redaction in all output
- No Google public write/report call tracking

Health statuses: `healthy`, `warning`, `stale`.

Alert conditions that produce WARN or FAIL:
- AI enabled but `provider_disabled` rows exist
- AI enabled but `provider_attempted=false` on eligible imported rows
- Missing AI model while feature is enabled
- Stale review/profile/live-check/policy-cache data

## Repair Commands

### Review Reply provider_disabled rows

```bash
# Dry-run to see affected reviews
php artisan greplio:regenerate-review-replies --tenant=2 --only-provider-disabled --dry-run

# Execute repair (will attempt AI generation)
php artisan greplio:regenerate-review-replies --tenant=2 --only-provider-disabled --force

# Verify
php artisan greplio:audit-review-reply-quality --tenant=2 --limit=300
```

### Risk Alert Triage

```bash
# Regenerate with AI (uses --use-ai flag)
php artisan greplio:regenerate-risk-alert-triage --tenant=2 --use-ai --force
```

### Reportable Reviews

```bash
# Re-analyze with AI (AI-first when enabled in config)
php artisan greplio:analyze-reportable-reviews --tenant=2 --all --force
```

## Known Limitations
The export includes:
- `fallback_reason`: Why AI generation failed
- `provider_attempted` / `provider_succeeded`: Whether AI was called
- `generation_attempt_count`: Number of retries
- `quality_retry_attempted` / `quality_retry_succeeded`: Quality retry stats
- `language_retry_attempted` / `language_retry_succeeded`: Language retry stats

If fallback rate exceeds threshold, audit warns via health check.

## Known Limitations

- AI may produce replies that are technically correct but tonally imperfect
- Detection of third-party perspective is prompt-based, not a separate classifier
- Highlight usage detection uses fuzzy matching; false negatives possible for heavily paraphrased replies
- Risk triage JSON parsing handles common edge cases but exotic malformations may fall back to deterministic
