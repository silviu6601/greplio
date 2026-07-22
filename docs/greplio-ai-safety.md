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
