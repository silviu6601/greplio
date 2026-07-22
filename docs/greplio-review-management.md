# Greplio Review Management

## Overview

Review Management is the core operating system for Google review monitoring, AI-assisted reply drafting, reportability analysis, and risk alert triage. All features are tenant-scoped and require explicit human approval before any public action.

## Commands

| Command | Purpose |
|---|---|
| `greplio:regenerate-review-replies` | Generate or regenerate reply drafts using AI or deterministic fallback |
| `greplio:export-review-replies` | Export tenant review reply data for quality investigation |
| `greplio:audit-review-reply-quality` | Audit draft quality without modifying data |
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
