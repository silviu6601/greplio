# Greplio Review Management

## Overview

Review Management is the core operating system for Google review monitoring, AI-assisted reply drafting, reportability analysis, and risk alert triage. All features are tenant-scoped and require explicit human approval before any public action.

## Commands

| Command | Purpose |
|---|---|
| `greplio:regenerate-review-replies` | Generate or regenerate reply drafts using AI or deterministic fallback |
| `greplio:export-review-replies` | Export tenant review reply data for quality investigation |
| `greplio:audit-review-reply-quality` | Audit draft quality without modifying data |
| `greplio:doctor-ai-reply` | Diagnose AI reply configuration for a tenant |
| `greplio:test-ai-reply-draft` | Smoke-test AI generation for a specific review |
| `greplio:analyze-reportable-reviews` | Analyze reviews for Google policy reportability |
| `greplio:export-reportable-reviews` | Export reportability analysis data |
| `greplio:regenerate-risk-alert-triage` | Regenerate risk triage with AI-first + deterministic fallback |
| `greplio:export-risk-alert-triage` | Export risk triage data grouped by review |

## Reply Draft Source / Status Semantics

### Generation Sources

| Source | Internal Code | Customer-Facing Label | Meaning |
|---|---|---|---|
| AI | A | A.I. | AI-generated reply that passed quality checks |
| Fallback | F | Fallback (AI failure) or Template (rating-only) | AI failed quality checks, deterministic template used |
| Manual | M | Manual | Human-edited reply |
| Unknown | U | Legacy | Legacy or unknown source |

**Rating-only reviews (no text):** Intentionally use a deterministic "Rating-only template" without calling AI. These are labeled "Template" in the UI, not "Safe fallback." The AI is skipped because there is no review text to ground the reply in.

### Automatic Imported Review Reply Generation

When DataForSEO imports new reviews, Greplio automatically generates reply drafts:

- **generation_trigger** is set to `dataforseo_import`
- AI provider is attempted by default when AI is enabled at the effective config level
- Text reviews and rating-only reviews both attempt AI generation
- Successful AI results save as source `A` (AI)
- Fallback `F` is used only when the provider fails or the output fails quality validation
- **No Google API calls are made** during import reply generation (`google_api_calls=0`)

### Effective AI Enabled Resolution

AI reply generation is controlled by a layered settings system:

1. **Global/Env** (`GREPLIO_AI_REPLY_DRAFTS_ENABLED`): Master switch. When `false`, all AI generation is disabled.
2. **Tenant-level** (`AiReplySetting` with `location_id=null`): Overrides global default for a specific tenant.
3. **Location-level** (`AiReplySetting` with `location_id` set): Most specific override.

The effective `enabled` state is resolved in this order (first match wins):
- Location-specific setting row → uses `enabled` from that row
- Tenant-specific setting row → uses `enabled` from that row
- No setting row → uses global env config (`GREPLIO_AI_REPLY_DRAFTS_ENABLED`)

Each generated draft records diagnostic metadata:
- `generation_trigger`: What triggered generation (`dataforseo_import`, `regenerate`, `manual`)
- `ai_enabled_resolved`: The effective enabled state (true/false)
- `ai_enabled_source`: Where the setting came from (`env`, `tenant`, `location`, `default`)
- `ai_disabled_reason`: Why AI was not attempted (null if AI was attempted)
- `force_used`: Whether AI was force-enabled despite a disabled setting

### provider_disabled Meaning

`fallback_reason=provider_disabled` means the AI provider was not called because:

- **Global AI is off** (`GREPLIO_AI_REPLY_DRAFTS_ENABLED=false`): Correct — enable globally to use AI.
- **Tenant/location explicitly disabled** (`AiReplySetting.enabled=0`): Correct — the tenant admin chose to disable AI.
- **No setting row exists and global provider is not `openai`**: The `fromConfig()` fallback now uses the global enabled flag directly. Ensure `GREPLIO_REPLY_DRAFT_PROVIDER=openai` in env for AI generation.

### Repairing provider_disabled F Rows

To regenerate fallback `F` rows that have `fallback_reason=provider_disabled`:

```bash
# Regenerate only provider_disabled fallback rows for a tenant (dry-run)
php artisan greplio:regenerate-review-replies --tenant=2 --only-provider-disabled --dry-run

# Execute the repair (will attempt AI generation)
php artisan greplio:regenerate-review-replies --tenant=2 --only-provider-disabled --force

# Alternatively, use --only-fallback with --failed-reason filter
php artisan greplio:regenerate-review-replies --tenant=2 --only-fallback --failed-reason=provider_disabled --force
```

This command:
- Only targets fallback rows with `fallback_reason=provider_disabled`
- Does not overwrite good `A` (AI) rows
- Does not touch manually edited drafts (unless `--include-manual` is passed)
- Does not make any Google public write calls
- Published rows (already replied on Google) are skipped

To verify the repair worked, check:
```bash
php artisan greplio:audit-review-reply-quality --tenant=2 --limit=300
php artisan greplio:export-review-replies --tenant=2 --all --format=jsonl
```

Look for: `provider_attempted=true`, `provider_succeeded=true`, `model=gpt-5.6-terra`, `google_api_calls=0`.

### Published Row Behavior (Google owner reply exists)

When a review already has a Google owner reply:
- **customer_facing_suggested_reply** returns "Already replied on Google" (not the local AI draft)
- **customer_facing_status** returns "Published"
- **suggested_reply_hidden_for_published** is true
- Published rows are excluded from the "Ready" count
- The table shows "Already replied on Google" as the Reply Status
- Local draft text is preserved as diagnostic metadata but never exposed to customers
- The **google_owner_reply_text** field contains the actual public Google owner reply

### Reply Language Handling

Greplio correctly handles original-language reviews vs Google-translated previews:

- **original_review_text**: The reviewer's original language text (used for reply generation)
- **review_text**: Google-translated English preview (shown in UI, NOT used for reply)
- **text_used_for_reply**: Always the original language text
- **text_used_for_reply_source**: "original_review_text" when available, otherwise "review_text_inferred"
- **Language badge**: Shows "Reply: [lang] (original)" when original text differs from translated preview

Example: Italian review with English Google translation → reply is in Italian, based on original Italian text.

### Highlight Diagnostics

- **review_text_positive_highlights**: Extracted positive review details
- **review_text_improvement_highlights**: Extracted complaint/improvement details
- **review_text_highlights_used**: Whether the generated draft uses highlight phrases (fuzzy multilingual detection)
- Detection uses accent normalization and word-ratio matching (≥60% of highlight words found)
- Third-party incident phrases (e.g., Yolkis/viral mentions) are excluded from positive highlights

### Third-Party Review Perspective

Reviews describing someone else's experience (third-party witness, viral reference) receive neutral phrasing:
- "the situation described" / "the guests involved" / "the celebration mentioned"
- NOT: "your wife" / "your anniversary" / "your special evening" / "your experience"

## Reportable Reviews

### Report Chance Tiers
- **High** (76-100): Clear policy violation evidence
- **Medium** (51-75): Strong match with some gaps
- **Low** (26-50): Partial match, likely rejected
- **Very low** (1-25): Weak or no policy evidence
- **None**: Not shown to customers

### Google Policy Gate
- Uses cached Google review policy categories (official sources)
- Deterministic category matching before AI analysis
- Categories not matching official Google report menus are rejected
- Rating-only reviews are "insufficient evidence" by default
- Customer disputes (refunds, service complaints) are "not reportable"
- **No Google report API calls are ever made by Greplio**

### Queue Tabs
- **Best candidates**: Likely or possibly reportable
- **Possible**: Needs human review
- **Unlikely**: Not reportable / insufficient evidence
- **Reported manually**: Marked as reported
- **Resolved / dismissed**: Removed or no-action

## Risk Alerts

### Triage
- AI-first analysis with deterministic fallback
- Groups alerts by review
- Each alert includes severity, urgency, recommended next step, and safety flags
- public_reply_allowed is always false in Risk Alerts UI

### Severity vs Urgency
- **Severity**: Brand/business impact (critical/high/medium/low)
- **Urgency**: How quickly manager should act (same-day/24h/3 days/monitor)
- **Confidence**: How reliable the classification is

## Google Public Write Guarantee

- **Greplio never posts replies to Google automatically**
- **Greplio never reports reviews to Google automatically**
- All replies are drafts that require human review and manual publishing
- The "Mark Manually Published" action only updates local state
- No Google write API calls exist in the codebase

## Export Diagnostics

Exports include:
- Source/status labels with customer-facing clarity
- Language resolution diagnostics (source, conflict, translation status)
- Highlight extraction and usage detection
- Published row safety flags (hidden, placeholder)
- Fallback reasons with detailed diagnostics
- Provider attempt/success tracking
- Quality evaluation results



### Rating-only reply behavior (updated)

Rating-only reviews use AI-first generation with strict safety rules:

- **Safe semantic aspects** (Food, Service, Atmosphere): AI may mention only these when positive aspects exist
- **No safe aspects**: AI writes general rating-based reply with no invented facts
- **Never inferred**: meal type, price, group size, wait time, parking, noise, seating
- **Deduplication**: rating-only replies within same tenant/location/language/rating are varied naturally
- **Contact CTA**: Only suggests contacting management when a configured contact method exists
- **Fallback**: Deterministic template only when AI fails or invents details

Source label: successful AI rating-only replies remain **A / A.I.** (not Template/Fallback).

## Risk Alerts — Manager Command Center

### Severity vs Urgency vs Confidence

| Concept | Meaning | Values |
|---|---|---|
| **Severity** | Brand/business impact of the issue | critical, high, medium, low |
| **Urgency** | How quickly a manager should act | immediate, same_day, within_24h, within_3_days, monitor |
| **Confidence** | How reliable the risk classification is | high, medium, low |

### Incident Clustering

Greplio detects patterns across reviews and groups them into incident clusters:
- **Social/viral incident** — Yolkis/Cabrera style social pile-ons
- **Reservation/booking issue** — Overbooking, cancellations, double booking
- **Staff/service complaint** — Rude staff, unprofessional behavior
- **Food/drink quality complaint** — Cold food, poor taste, kitchen issues
- **Refund/billing/payment issue** — Overcharges, scam concerns, payment disputes
- **Event/crowding/wait issue** — July 4 style overcrowding, long waits, weather issues
- **Safety/cleanliness concern** — Unsafe conditions, dirty facilities
- **Discrimination/accessibility concern** — Harassment, discrimination claims

### Manager Playbook

Every risk alert includes:
- **What happened** — plain-English summary
- **Why it matters** — business impact
- **Recommended owner action** — e.g. investigate_with_manager, escalate_to_hq, gather_staff_context
- **Immediate next steps** — 3-5 actionable bullets
- **Evidence to collect** — reservation records, staff schedule, receipts
- **Public reply guidance** — safe reply approach
- **Do not do** — 6 safety warnings (no public arguing, no privacy violations, no compensation promises, etc.)
- **SLA** — same day / 24h / 3 days / monitor
- **Assigned team hint** — Kitchen Manager, General Manager, HQ Reputation Lead, Legal/Compliance

### Commands

```bash
# Regenerate risk triage (deterministic, no AI by default)
php artisan greplio:regenerate-risk-alert-triage --tenant=2 --force

# Export grouped risk alerts
php artisan greplio:export-risk-alert-triage --tenant=2 --format=jsonl

# Export raw (ungrouped) alerts
php artisan greplio:export-risk-alert-triage --tenant=2 --format=jsonl --raw-alerts
```

### Safety Guarantees

- `public_reply_allowed` remains **false** in Risk Alerts
- AI drafts are disabled by default for risk alerts
- Critical severity reviews block public replies entirely
- Do-not-do warnings prevent risky public behavior
- No Google write API calls are ever made for risk triage

## Reportable Reviews — Google Removal Chance Engine

### Purpose

Help managers decide whether a review is worth reporting to Google, using Google's own report categories and policy rules. Greplio **never** reports reviews automatically — it only analyzes and recommends.

### Report Chance Tiers

| Label | Score | Meaning |
|---|---|---|
| High | 76-100 | Clear policy violation with strong evidence |
| Medium | 51-75 | Good match with some evidence gaps |
| Low | 26-50 | Partial match — Google may reject |
| Very low | 1-25 | Weak or no policy evidence |
| None | — | Never shown to customers |

### Reportability Verdict

- **Report candidate** — High/Medium chance with valid Google category and evidence
- **Longshot** — Low chance, worth inspecting but Google likely rejects
- **Insufficient evidence** — Rating-only or no text to evaluate
- **Not reportable** — Normal customer-experience complaint
- **Already handled** — Previously reported or resolved
- **Inspect manually** — Needs human judgment before deciding

### Experience Basis

Greplio classifies each review's experiential basis:
- Direct customer experience, Rating-only, Third-party hearsay, Viral/social pile-on, Competitor comparison, Spam/off-topic, Unclear

### Best Owner Action

For every review: Report review, Inspect manually, Reply publicly, Service recovery, Monitor only, Do not report

### Evidence Pack

Each analysis includes: matche Google category, evidence quote, why it may match, why Google may reject, confidence reason, suggested report note, disclaimer.

### Why Not Reportable

For non-reportable rows, Greplio provides:
- Why this review is not reportable
- Why it's normal customer feedback
- A safer alternative action
- A suggested public reply angle
- Why you should avoid reporting

### Google Policy Category Gates

Greplio validates every category match against Google's actual report categories:
- Low quality information, Profanity, Harmful, Bullying or harassment, Discrimination or hate speech, Personal information, Not helpful

The deterministic gate ensures:
- Normal 1-star complaints are NOT Low quality
- Refund disputes are NOT Profanity
- Customer email in review IS Personal information
- Protected-class attacks ARE Discrimination

### Commands

```bash
# Analyze reviews for reportability (dry-run safe)
php artisan greplio:analyze-reportable-reviews --tenant=2 --all --dry-run --limit=20

# Export reportability analysis
php artisan greplio:export-reportable-reviews --tenant=2 --all --format=jsonl
```

### Safety Guarantees

- **Greplio never reports reviews to Google**
- Google makes the final removal decision
- All report notes are diagnostic only
- No auto-reporting, no auto-flagging
- Policy cache can be live or static fallback
