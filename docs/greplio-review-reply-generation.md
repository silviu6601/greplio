<!--
  MAINTENANCE NOTE:
  Whenever Brand Voice, review reply generation, provider highlights,
  AI fallback, rating-only behavior, published review behavior, or export
  semantics change, this doc must be updated in the same commit.
-->

> Step 25A retention/recovery direction and the Review Reply Intelligence benchmark contract live in [`greplio-review-reply-intelligence.md`](greplio-review-reply-intelligence.md).

# Greplio Review Reply Generation Pipeline

## Overview

Greplio generates AI-first review reply drafts from Google reviews imported by
DataForSEO. Every reply is a **draft** — never published automatically. A human
must review and approve before any Google action.

Key guarantee: **When the AI feature flag is enabled, Greplio attempts the AI
provider first.** Fallback to deterministic/rules-based output is only allowed
when AI is explicitly disabled, the provider fails, output fails validation, a
retry fails, or a safety gate requires fallback.

---

## 1. Generation Flow

### 1.1 Entry Points

| Path | Trigger | Called From | generation_trigger |
|---|---|---|---|
| Manual regenerate | `greplio:regenerate-review-replies --force` | `ReviewReplyDraftService::createDraftForReview()` | `manual_regenerate` |
| Manual single | `greplio:test-ai-reply-draft --review=N` | `ReviewReplyDraftService::createDraftForReview()` | `manual_test` |
| DataForSEO import | cron → Horizon `DataForSeoReviewSyncJob` | `ReviewSyncService::upsertReviews()` → `createDraftForImportedReview()` | `dataforseo_import` |

### 1.2 Core Pipeline (`createOrUpdateDraft`)

```
createOrUpdateDraft(review, analysisResult, riskAlert, force, options)
  │
  ├─ 1. Load brand voice setting
  ├─ 2. Resolve AI reply settings (AiReplySettingsResolver)
  ├─ 3. Determine reply strategy (thank_positive / address_complaint / …)
  ├─ 4. Determine requiresApproval
  ├─ 5. Check for existing draft → return early if not force
  ├─ 6. generateDraft()
  │     ├─ Build ReviewReplyGenerationInput
  │     ├─ aiPreflightFailureReason() → null or reason
  │     ├─ If preflight fails → buildFallbackDraft()
  │     ├─ If preflight passes → provider->generate(input)
  │     │     ├─ Success → sanitize → quality evaluate → save as A
  │     │     └─ Failure → buildFallbackDraft() → save as F
  │     └─ Return {draft_text, result, metadata}
  ├─ 7. Upsert ReviewReplyDraft record
  └─ 8. Create/update ReputationTask if needed
```

### 1.3 AI Enablement Preflight (`aiPreflightFailureReason`)

Returns `null` (pass) or a failure reason:

1. `options['no_ai']` → `provider_disabled_by_option`
2. `! aiReplySettings->globalEnabled` → `provider_disabled`
3. `! aiReplySettings->enabled && ! explicitAi` → `provider_disabled`
4. `! filled(aiReplySettings->model)` → `missing_model`
5. `! openAiConfigured(model)` → `openai_not_configured`

`explicitAi` is true when `options['ai'] === true` (used by regenerate `--force`).

### 1.4 AI Settings Resolution (`AiReplySettingsResolver`)

Three-tier resolution:

1. **Location-level** `AiReplySetting` row → `source = 'location'`
2. **Tenant-level** `AiReplySetting` row (location_id null) → `source = 'tenant'`
3. **Config fallback** (`fromConfig()`) → `source = 'config'` / export label `env`

The config fallback uses `GREPLIO_AI_REPLY_DRAFTS_ENABLED` for `globalEnabled`
and `enabled`. The default provider is `GREPLIO_REPLY_DRAFT_PROVIDER` (defaults
to `rule_based`). When `globalEnabled` is true and no settings row exists,
`enabled` resolves to `true` regardless of the default provider.

---

## 2. Brand Voice

### 2.1 Storage

`BrandVoiceSetting` model, one row per tenant (`tenant_id` unique).

### 2.2 Fields and How Each Is Used

| Field | Type | Used In Prompt | Used In Validation | Notes |
|---|---|---|---|---|
| `tone` | string (BrandVoiceTone enum) | Yes — injected as `Tone guidance:` in system prompt | No | e.g. "calm_warm_casual_professional" |
| `approved_phrases` | JSON array | No (stored in metadata only) | Yes — merged with AiReplySetting approved phrases | Available as `approvedPhrases` in generation input |
| `forbidden_phrases` | JSON array | No (stored in metadata only) | Yes — merged with AiReplySetting forbidden phrases; checked after generation via `blockedPhrases()` | Causes reply rejection if found |
| `compliance_notes` | string | Yes — passed as `complianceNotes` in input metadata | No | Stored in metadata, visible in exports |
| `default_apology_style` | string | Yes — passed as `defaultApologyStyle` in input metadata | No | e.g. "we are sorry", "we apologize" |
| `response_length_preference` | string | No | No | UI-only setting |

### 2.3 Prompt Injection

From `OpenAiReviewReplyGenerator::buildSystemPrompt()`:
- `brandVoiceTone` → `"Tone guidance: {$input->brandVoiceTone}"`
- `brandVoiceStyle` (summary including approved/forbidden phrases, apology style, compliance notes) → passed in `$input` metadata, not directly in system prompt
- `complianceNotes` → stored in input metadata
- `defaultApologyStyle` → stored in input metadata

### 2.4 Post-Generation Validation

The `sanitize()` method runs `blockedPhrases()` which checks both Brand Voice
and AiReplySetting forbidden phrases against the draft text. If a forbidden
phrase is found, the draft is rejected and falls back to deterministic.

### 2.5 Brand Voice Prompt Injection

Brand Voice fields are injected into the prompt **only when filled**:

| Field | Prompt Location | Condition |
|---|---|---|
| `tone` | System prompt end | Always when filled |
| `approved_phrases` | User prompt "Brand voice guidance" | Only when non-empty array |
| `forbidden_phrases` | User prompt "Brand voice guidance" | Only when non-empty array |
| `compliance_notes` | User prompt "Brand voice guidance" | Only when filled |
| `default_apology_style` | System prompt (negative review guidance) + User prompt (negative/complaint strategies only) | Only for negative/complaint strategies when filled |

Empty or missing fields do not create blank sections or fail generation.
Approved phrases are presented as optional examples ("optional examples, not required"),
not mandatory text. Forbidden phrases are shown as "Strictly avoid."
Compliance notes appear as "Compliance rules."
Apology style only appears for negative-review strategies (`address_complaint`,
`deescalate_risk`, `mixed_written`); positive reviews never receive apology guidance.

---

## 3. Review Highlights and Aspects

### 3.1 Where Highlights Come From

`ReviewAspectExtractor::extract()` reads from `review.raw_payload` (DataForSEO
response), scanning these keys in order:
- `review_highlights`
- `review_aspects`
- `review_attributes`
- `aspects`
- `details`

### 3.2 Extracted Aspect Labels

The extractor normalizes 19 Google review aspect labels including:
Atmosphere, Dietary restrictions, Food, Group size, Kid friendliness,
Meal type, Noise level, Parking, Price per person, Recommendation,
Recommended dishes, Service, Seating type, Vegetarian offerings,
Wait time, Wheelchair accessibility.

Meal type values of "other" are excluded.

### 3.3 Safe vs Weak Aspects

**Safe semantic aspects** (can be mentioned without grounding text):
- Food
- Service
- Atmosphere

These are considered safe because they map to Google's structured review aspects
and have multilingual grounding (`ASPECT_GROUNDING` in evaluator).

**Weak metadata** (requires review text grounding):
- Meal type, Price per person, Group size, Wait time, Parking, Noise level,
  Seating type, Dietary restrictions, Kid friendliness, Wheelchair accessibility,
  Vegetarian offerings, Recommendation.

These require explicit mention in the review text to be used in the reply.

**Recommended dishes**: Treated with special nuance — used when grounded but not
amplified as a repetitive pattern.

### 3.4 How Aspects Are Used In Generation

Aspects are passed in the **user prompt** in two separate sections:

**Safe semantic aspects** (Food, Service, Atmosphere) appear as:
```
Safe Google review highlights you may mention when relevant:
Food: 4
Service: 3
Atmosphere: 5
```

**Weak metadata** (Meal type, Price per person, Group size, etc.) appear as:
```
Provider metadata for context only. Do not mention unless also stated in the review text:
Meal type: Brunch
```

Weak metadata is explicitly restricted — the AI is instructed not to mention it
unless the review text independently supports it.
Safe aspects and weak metadata are NOT passed in the system prompt.

### 3.5 Rating-Only Aspect Behavior

For rating-only reviews, the system prompt instructs:
- "You may ONLY mention these safe semantic aspects if they are positive: Food,
  Service, Atmosphere."
- "Never mention meal type, price, group size, wait time, parking, noise, or
  seating."
- "If no safe aspects, stay general."

### 3.6 Review Text Highlights

`extractReviewTextHighlights()` and `supportedReplyDetails()` extract positive
and improvement highlights from the review text itself. These are also passed in
the generation input. The evaluator checks whether the generated reply uses them
(`review_text_highlights_used` in metadata).

---

## 4. Review Text and Translation

### 4.1 Which Text Is Used

| Field | Source | Used for Generation |
|---|---|---|
| `review.original_review_text` | Reviewer's original language | **Yes** — preferred |
| `review.review_text` | Google-translated preview | Only if original is empty |
| `reply_language` | Resolved by `ReviewReplyLanguageResolver` | Sets reply language |

The `text_used_for_reply` field is always the original language text when
available, falling back to the translated preview.

### 4.2 Language Resolution

`ReviewReplyLanguageResolver::resolve()` determines:
- `replyLanguage`: the language to write the reply in
- `replyLanguageSource`: how it was determined (original text, location config, default)
- `languageMetadataConflict`: whether there's a conflict between review language and location language

The reply is written in the **reviewer's original language** (not the Google
translation language), unless the original language is unknown.

### 4.3 Language Quality Rules

The OpenAI prompt includes language-specific quality notes for:
Romanian, Spanish, French, Italian, Portuguese, Turkish, German.

The evaluator checks:
- Language mismatch between expected and detected
- Broken diacritics (especially Romanian)
- Romanian missing auxiliary and broken "ne-" hyphen patterns

---

## 5. Rating-Only Behavior

### 5.1 Definition

A review is rating-only when both `review_text` and `original_review_text` are empty/null.

### 5.2 AI Attempted First

Rating-only reviews **do attempt AI first** when enabled. The AI is given:
- Star rating
- Location name
- Review aspects (from DataForSEO if available)
- Rating-only-specific system prompt instructions

### 5.3 System Prompt Differences

For rating-only, the prompt adds strict constraints:
- "This is a rating-only review with no text."
- Safe aspect mention rules (see §3.5)
- "Do not say 'We are glad you enjoyed' or 'We are sorry the service fell short'"
- "For 5-star: just thank. For 4-star: appreciative. For 3-star: invite feedback.
- "For 5-star: write varied short thanks with multiple alternative patterns. Never chain \"we truly appreciate your support\" into every reply. Specific guidance for Romanian, Spanish, Italian, Portuguese, French, Turkish, and German variations."
- "Never infer enjoyment or dissatisfaction from rating alone."

### 5.4 Fallback

When AI fails or is rejected by the evaluator, `buildFallbackDraft()` generates
a deterministic reply using per-language, per-rating templates with
anti-repetition variation.

The evaluator rejects rating-only replies for:
- `rating_only_invented_details`: Reply mentions visit/experience details not in review
- `invented_topic`: Reply mentions sensitive topics without grounding
- General safety failures (empty, language mismatch, forbidden phrases, etc.)

### 5.5 Expected Source

Successful AI rating-only replies are labeled **A** (AI), not F/Template.
Only fallback templates are labeled F.

---

## 6. Safety and Quality Evaluation

### 6.1 Evaluator (`ReviewReplyQualityEvaluator`)

Called after generation, before saving. Returns `ReviewReplyQualityEvaluation`
with `passed: true/false`.

**Hard failures** (cause rejection and fallback):
- `empty_useless_reply` — blank or no letters/numbers
- `language_mismatch` — reply in wrong language
- `broken_diacritics` — corrupted characters (especially Romanian)
- `unsupported_topics` — mentions topics not in review
- `contains_needs_approval` — reply includes "needs approval" text
- `asks_for_review_change` — suggests editing/removing review
- `offers_compensation` — offers refunds, discounts, gift cards
- `unsafe_promotional_claim` — SEO/marketing language in reply
- `invented_topic` — mentions sensitive topics (food, service, wait time, price)
  without grounding in the review
- `rating_only_invented_details` — rating-only reply invents visit details
- `positive_review_apology` — apologizes in reply to positive review
- `repetitive_template` — near-duplicate of existing reply (score -8, hard fail
  only if `near_duplicate` flag is true)

**Soft warnings** (reduce score but don't cause rejection):
- `negative_generic_reply` — negative review gets generic template reply
- `generic_stale_template` — matches known stale template patterns

**New hard failures (added post-Brand-Voice regeneration audit):**
- `unexpected_script_characters` — reply in a Latin-script language (ro/en/es/fr/it/pt/tr/de) contains characters from unexpected scripts (Georgian, Cyrillic, Arabic, Hebrew, CJK, etc.)
- `invented_topic` now correctly rejects `atmosphere` when the review text does not explicitly mention atmosphere/ambience/vibe/environment ("nice place" alone does not count)

**New soft warnings:**
- `repetitive_phrase_overuse` — reply contains common overused phrases like "share it with the team", "we'll be sure to share", "situation described"

### 6.2 Third-Party / Witness Review Handling

The system prompt instructs:
"If the reviewer describes someone else's experience (e.g. 'my wife/friend/cousin',
'I saw', 'I witnessed'), do not use possessive or first-person-experience wording.
Use neutral phrasing like 'the situation described', 'the guests involved',
'the celebration mentioned'."

### 6.3 High-Risk and Critical-Risk Reviews

AiReplySetting controls:
- `allow_ai_for_high_risk` (default true)
- `allow_ai_for_critical_risk` (default false)

`createOrUpdateDraft()` still generates a draft for high-risk reviews. The
`requires_approval` flag is always true for high/critical risk.
The draft strategy changes to `deescalate_risk` for critical reviews and
`address_complaint` for high-risk.

### 6.4 Blocked Content (Always Rejected)

| Category | Detection |
|---|---|
| Compensation/refunds/discounts | `containsUnsafeCompensation()` |
| Review change requests | `containsReviewChangeRequest()` |
| Internal risk scores / AI / debug wording | System prompt instruction |
| Private customer details | System prompt instruction |
| Promotional / SEO keyword stuffing | `containsPromotionalOrUnsafeClaim()` |
| "needs approval" in reply text | Pattern match |

---

## 7. Repetition Prevention

### 7.1 Near-Duplicate Detection

`textsAreNearDuplicates()` uses `similar_text()` with 92% threshold.
`isNearDuplicateForTenantLanguage()` checks against recent drafts for the same
tenant and language.

### 7.2 Rating-Only Variation

`ratingOnlyDraft()` uses per-location, per-language, per-rating-bucket pools
to cycle through deterministic fallback variants without repeating. Variants
are pre-defined for English, Spanish, French, German, Italian, and Portuguese
at 5-star, 4-star, and 3-star ratings.

### 7.3 Recent Reply History

`recentSuggestedRepliesForAntiRepetition()` fetches the 8 most recent draft
texts for the same tenant/location and passes them in the generation input as
`styleHints.recent_suggested_replies`. The AI can use these to avoid repetition.

### 7.4 Manual Reply Style Hints

`manualReplyStyleHints()` reads the 5 most recent manually-edited drafts for the
same tenant/location/language and passes `preferred_length` and
`example_openings` to the generation input.

---

## 8. Source Labels and Export Semantics

### 8.1 Source Labels

| Source | Internal Code | Customer Label | When |
|---|---|---|---|
| AI | A | A.I. | Provider succeeded, quality passed |
| Fallback | F | Fallback (AI failure) | Provider failed, quality rejected, or AI disabled |
| Manual | M | Manual | Human edited |
| Unknown | U | Legacy | No generation_source in metadata, no edit events |

### 8.2 Published Row Behavior

When a review already has a Google owner reply (`has_owner_answer` / `is_answered`):
- `customerFacingSuggestedReply()` returns null (not the AI draft)
- `customerFacingStatusLabel()` returns "Published"
- `suggested_reply_hidden_for_published` → true
- Published rows are excluded from "Ready" count
- Local draft text is preserved as diagnostic metadata only
- `source_display` never equals "Published"

### 8.3 Export Fields

Review reply exports (JSONL/CSV) include these key fields:
- `source_display`, `generation_source`, `reply_source_label`
- `provider_attempted`, `provider_succeeded`, `model`
- `fallback_reason`, `fallback_used`
- `generation_trigger`, `ai_enabled_resolved`, `ai_enabled_source`
- `ai_disabled_reason`, `force_used`, `google_api_calls`
- `review_aspects_present`, `review_aspects_used_labels`
- `review_text_highlights_used`
- `customer_facing_suggested_reply`, `customer_facing_reply_source`
- `language_source`, `language_conflict_detected`
- Full quality evaluation and safety flags

---

## 9. Google Public-Write Safety

- Greplio **never** posts replies to Google automatically
- All replies are drafts requiring human review and manual approval
- `google_api_calls` is always 0 for draft generation
- The "Mark Manually Published" action only updates local state
- No Google My Business / Business Profile write API calls exist in the codebase
- Review imports from DataForSEO are read-only

---

## 10. Diagnostic Metadata (Per Draft)

Every `ReviewReplyDraft.metadata` JSON includes:

```
generation_trigger     # dataforseo_import | manual_regenerate | manual_test
ai_enabled_resolved    # boolean
ai_enabled_source      # env | tenant | location | default
ai_setting_enabled     # boolean — effective AI setting before force override
ai_setting_source      # env | tenant | location | default — same as ai_enabled_source
ai_attempt_allowed     # boolean — whether AI attempt was actually allowed
ai_attempt_reason      # enabled | forced_manual | disabled | missing_model | provider_not_configured | disabled_by_option
ai_disabled_reason     # null | provider_disabled | missing_model | …
force_used             # boolean
provider_attempted     # boolean
provider_succeeded     # boolean
model                  # gpt-5.6-terra | null
fallback_used          # boolean
fallback_reason        # null | provider_disabled | openai_503 | …
generation_source      # ai | fallback
ai_reply_settings      # {source, seo_mode, approval_mode, …}
generator_context      # {brand_voice, forbidden_phrases, approved_phrases, …}
google_api_calls       # always 0
```

---

## 11. AI-First Rule

When `GREPLIO_AI_REPLY_DRAFTS_ENABLED=true`, Greplio must attempt AI first.
Fallback is allowed ONLY when:

1. AI is explicitly disabled by effective config/settings
2. Provider fails (network error, rate limit, HTTP 5xx, invalid JSON)
3. AI output fails quality evaluation
4. Retry fails
5. Safety gate requires fallback (blank response, forbidden phrase)

Never silently fall back because of:
- Missing settings rows (use global env config as default)
- Wrong provider defaults
- Import/cron context differences from manual commands

---

## 12. Fallback Reasons Reference

| Reason | Meaning |
|---|---|
| `provider_disabled` | AI enabled=false in effective settings or global AI off |
| `provider_disabled_by_option` | `--no-provider` or `no_ai` option passed |
| `missing_model` | No AI model configured |
| `openai_not_configured` | API key or endpoint not configured |
| `openai_empty_response` | AI returned blank text |
| `openai_unsafe_response` | AI returned text that fails minimal safety check |
| `openai_503` / `openai_5xx` | Provider HTTP error |
| `openai_429_rate_limit` | Rate limited |
| `openai_timeout` | Request timed out |
| `openai_network_error` | Connection failed |
| `openai_invalid_json` | Response not valid JSON |
| `openai_rating_only_invented_details` | Rating-only reply invented visit details |
| `validation_rejected` | Quality evaluator rejected output |
| `missing_triage_metadata` | (Risk alerts only) Triage never computed |

---

## 13. Current Strengths (Preserve)

- AI-first with deterministic fallback is reliable and well-tested
- Three-tier AI settings resolution (location > tenant > env) is correct
- Rating-only reviews attempt AI with strict safety rules
- Quality evaluator catches invented details, forbidden phrases, language issues
- Near-duplicate detection prevents repetitive replies
- Repetition prevention pools work across languages and ratings
- Published rows are properly hidden from actionable UX
- `google_api_calls=0` guarantee is verified in exports
- Diagnostic metadata is comprehensive and exportable
- Health command monitors fallback rates and provider_disabled rows

---

## 14. Evidence-Backed Risks / Weak Points

1. **Brand Voice `approved_phrases` now injected into prompt** (addressed in 9ea7b891):
   When non-empty, they appear as "Approved phrases (optional examples, not required)"
   in the user prompt. The AI sees them as style guidance, not mandatory text.
   ~~They were only visible in metadata/exports. The AI never saw them.~~

2. **Brand Voice `compliance_notes` now injected into prompt** (addressed in 9ea7b891):
   When non-empty, they appear as "Compliance rules" in the user prompt. The AI sees
   them as guidance. There is still no automated post-generation compliance check;
   human review is required.

3. **`default_apology_style` now injected into prompt** (addressed in 9ea7b891):
   When non-empty and the review is negative/complaint, it appears in both the
   system prompt ("When apologizing, …") and user prompt ("Apology style for
   negative reviews"). Positive reviews never receive apology guidance.
   ~~The AI previously could use any apology style.~~

4. **Risk triage has no AI-first for cron**: The `--use-ai` flag must be explicitly
   passed. The scheduled command (`greplio:process-review-risk-alerts`) does not
   compute triage. Triage regeneration is manual-only currently.

5. **Reportability export does not expose AI diagnostics**: The new
   `ai_enabled_resolved`/`provider_attempted` fields in `ReviewReportabilityAnalysis`
   metadata are stored but the export command (`GreplioExportReportableReviewsCommand`)
   doesn't extract them yet.

6. **Rating-only AI replies may still produce `invented_topic`**: When the AI
   receives positive aspects (Food/Service/Atmosphere) but no review text, it
   sometimes invents general visit details like "your dining experience" or
   "the atmosphere was welcoming." The evaluator catches most of these but edge
   cases exist (see audit warning for review_id=88).

7. **No Brand Voice `ai_draft_rules` field**: The model has no dedicated field for
   AI-specific generation rules beyond tone. Custom instructions must go through
   `compliance_notes` (not enforced) or `forbidden_phrases` (only blocks, doesn't guide).

---

## 15. Do Not Break These Behaviors

1. **AI-first rule**: When `GREPLIO_AI_REPLY_DRAFTS_ENABLED=true`, AI must be attempted.
2. **Google public-write guarantee**: `google_api_calls` must stay 0.
3. **Published row semantics**: Published rows are non-actionable; local drafts are
   preserved as diagnostics only; `source_display` never equals "Published".
4. **Rating-only AI attempt**: Rating-only reviews must attempt AI first.
5. **Reviewer's original language**: Replies are in the reviewer's language,
   not Google's translation language.
6. **Three-tier AI settings**: Location > tenant > env resolution must be preserved.
7. **Deterministic fallback**: When AI fails, fallback must produce a safe reply.
8. **Quality evaluator**: Must run before saving any AI-generated draft.
9. **Anti-repetition**: Per-location/language/rating variant cycling must not be removed.
10. **No fake reviews, no incentives, no review gating, no auto-posting.**
11. **Safe/weak aspect split**: Food/Service/Atmosphere are safe usable highlights.
    Meal type, price, group size, wait time, parking, noise, seating, and other
    weak metadata must appear as restricted context-only ("Do not mention unless
    also stated in the review text").
12. **Brand Voice prompt injection**: approved_phrases, forbidden_phrases,
    compliance_notes, and default_apology_style are injected into prompts only
    when filled. Empty fields must not create blank sections or fail generation.
    Apology style only appears for negative/complaint strategies.

---

---

## 15a. Post-Brand-Voice Safety Improvements

### AI Diagnostics Clarity

Four new metadata fields were added to remove ambiguity when `--force` overrides
disabled AI settings:
- `ai_setting_enabled` — effective setting before any force override
- `ai_attempt_allowed` — whether the AI attempt was actually allowed
- `ai_attempt_reason` — `enabled` | `forced_manual` | `disabled` | `missing_model` | `provider_not_configured`
- `ai_setting_source` — same as `ai_enabled_source` (env/tenant/location/default)

Existing fields `ai_enabled_resolved`, `ai_enabled_source`, `force_used` are preserved.

### Foreign Script Detection

Replies in Latin-script languages (ro, en, es, fr, it, pt, tr, de) are now rejected
if they contain characters from unexpected scripts: Georgian, Cyrillic, Arabic,
Hebrew, CJK, Devanagari, Thai, or Greek. This catches AI corruption like Georgian
characters mixed into Romanian text. Valid Romanian diacritics (ă, â, î, ș, ț)
pass through. The evaluator produces `unexpected_script_characters` hard failure.

### Rating-Only Weak Metadata Exclusion

For rating-only reviews, weak metadata aspects (Price per person, Noise level,
Group size, Meal type, etc.) are no longer sent to the AI at all. Safe aspects
(Food, Service, Atmosphere) are still sent when present. This prevents the AI
from being influenced by metadata it should not use for rating-only replies.

### Atmosphere Grounding

The evaluator now requires explicit review text support for "atmosphere" when no
Atmosphere aspect exists. "nice place" alone does not support "atmosphere."
Explicit words like atmosphere, ambience, vibe, environment, or ambient count.

### Highlight-Used Diagnostics

More multilingual equivalent terms added to `aspectNaturalLanguageTerms`:
- Romanian: porții, porție, gustos, gustoasă, gustoase, serviciul, ospătar,
  ospătari, chelner, chelneri, preț, prețuri, valoare, calitate-preț, raport

### Reviewer Name Hygiene

Low-quality reviewer names are now filtered before reaching the AI prompt:
- Duplicated names (e.g. "stein stein")
- Blank/placeholder names (anonymous, unknown, guest, digits-only, punctuation-only)

### Repetition Audit Warning

A lightweight soft warning `repetitive_phrase_overuse` has been added to the
evaluator. It detects overused phrases like "share it with the team", "we will
be sure to share", "situation described" without causing hard failure. This is
a diagnostic signal for human review, not an automatic rewrite.

---

---

## 15c. Multi-Attempt AI Repair Loop

As of the multi-attempt repair loop change, the pipeline attempts up to **3 AI
generation calls** before falling back to deterministic output.

### Flow

1. **Attempt 1**: Normal provider generation.
2. Draft is sanitized and minimal-safety checked.
3. Full quality evaluation runs with grounding diagnostics.
4. If passed (and no exact duplicate actionable A): saved as A with `accepted_attempt_number=1`.
5. **Exact duplicate check**: Before saving as A, the pipeline checks for *exact*
   duplicate reply text among existing actionable A drafts for the same tenant.
   If found, the draft is treated as a quality failure and retried.
6. **Attempt 2 (targeted repair)**: If attempt 1 fails evaluation, the rewrite
   instruction is injected into the user prompt with:
   - The original review text excerpt
   - Allowed facts from the review
   - Safe aspects that may be mentioned
   - Exact terms/phrases that caused rejection and must be removed
   - Specific guidance to vary phrasing for repetitive_template failures
   If passed: saved as A with `accepted_attempt_number=2`.
7. **Attempt 3 (safe AI rewrite)**: If attempt 2 fails, a highly constrained
   prompt is used:
   - "FINAL ATTEMPT" instruction
   - 1-3 sentence limit
   - Only facts explicitly in the review text
   - Explicitly forbidden terms from the evaluation
   - Anti-template guidance ("do NOT use generic closings")
   - Sentiment-aware tone guidance
   If passed: saved as A with `accepted_attempt_number=3`.
8. **Deterministic fallback**: Only after all 3 AI attempts fail. Sentiment-aware:
   - Positive reviews with NO complaint words → "wonderful feedback" fallback
   - Positive reviews that contain complaint words → mixed-aware fallback acknowledging both
   - Mixed → balanced acknowledgment
   - Negative → sincere concern acknowledgment

### Failure classification

| Category | Meaning |
|---|---|
| `none` | Saved as A successfully |
| `true_safety` | Hard safety failure (forbidden phrases, compensation, etc.) |
| `provider_error` | Provider network/API error |
| `unresolved_quality` | All 3 AI attempts failed quality evaluation |
| `provider_disabled` | AI was not configured or disabled |

### New diagnostic fields
- `ai_generation_attempt_count` — total AI calls made (1-3)
- `ai_generation_repair_attempt_count` — repair attempts (1-2)
- `accepted_attempt_number` — which attempt succeeded (1-3, 0 if fallback)
- `rejected_attempt_count` — total failed attempts
- `rejected_attempt_reasons` — array of per-attempt failure reasons
- `final_failure_category` — none / true_safety / provider_error / unresolved_quality / provider_disabled
- `provider_call_succeeded` — true if OpenAI returned text (even if rejected by evaluator)
- `provider_output_accepted` — true if evaluator passed
- `attempted_provider_name` — provider that was actually called
- `attempted_model` — model that was actually used
- `evaluator_passed` — boolean
- `evaluator_score` — numeric score
- `evaluator_hard_failures` — array of hard failure reasons
- `evaluator_warnings` — array of soft warnings

## 16. Files Reference
---

## 16. Export Diagnostic Fields

All diagnostic fields are surfaced in JSONL/CSV exports. Healthy A rows show:

| Field | Expected (A row) |
|---|---|
| `provider_call_succeeded` | true |
| `provider_output_accepted` | true |
| `evaluator_passed` | true |
| `final_failure_category` | null |
| `fallback_provider_name` | null |
| `attempted_provider_name` | openai |
| `attempted_model` | gpt-5.6-terra |
| `final_provider_name` | openai |
| `ai_generation_attempt_count` | 1-3 |
| `accepted_attempt_number` | 1-3 |
| `rejected_attempt_count` | 0 (or >0 if retried) |
| `rejected_attempt_reasons` | [] (or per-attempt reasons if retried) |

## 16.5. Style Audit Warnings (Non-Blocking)

These are soft warnings added by the evaluator during quality checks. They do
NOT cause rejection or fallback. They are surfaced in audits for human review.

| Warning | Trigger |
|---|---|
| `overused_share_with_team` | Reply mentions "share with team" on positive or rating-only review |
| `positive_rating_only_too_long` | Rating-only reply exceeds 25 words |
| `third_party_assumes_personal_experience` | Third-party/hearsay review uses "your experience/visit" language |
| `generic_closing_for_rich_positive_review` | Rich positive review gets a 12-word generic closing |
| `repetitive_phrase_overuse` | Overused phrases like "share it with the team" |
| `generic_rating_only_template` | Rating-only reply matches common template pattern (e.g. "Thank you for the N-star rating…we truly appreciate your support") |

### Premium Style Guidance (System Prompt)

- For positive reviews: close warmly without mentioning internal review.
  Reserve "share with the team" for negative operational feedback.
- For rating-only: never mention sharing with the team or internal review.
  Use varied short thanks. 5-star examples: "Thank you for the rating!", "We appreciate your support!"
- For third-party/hearsay: avoid "your visit", "your experience", "you enjoyed".
  Use "the concerns raised", "what was described", "the situation mentioned".
- Vary closings naturally. Do not end every reply the same way.

## 17. Files Reference

| File | Role |
|---|---|
| `app/Services/Greplio/ReviewReplyDraftService.php` | Core orchestration |
| `app/Services/Greplio/ReviewReplies/OpenAiReviewReplyGenerator.php` | OpenAI prompt + API calls |
| `app/Services/Greplio/ReviewReplies/RuleBasedReviewReplyGenerator.php` | Deterministic fallback |
| `app/Services/Greplio/ReviewReplies/ReviewReplyGeneratorResolver.php` | Resolves which generator to use |
| `app/Services/Greplio/ReviewReplyQualityEvaluator.php` | Post-generation quality checks |
| `app/Services/Greplio/ReviewAspectExtractor.php` | Extracts Google review aspects from raw_payload |
| `app/Services/Greplio/ReviewReplyLanguageResolver.php` | Language detection and resolution |
| `app/Services/Greplio/AiReplySettingsResolver.php` | Three-tier AI settings resolution |
| `app/Services/Greplio/BrandVoiceSettingsService.php` | Brand voice loading |
| `app/Services/Greplio/ReviewReplyContextAnalyzer.php` | SEO + trust context analysis |
| `app/Services/Greplio/ReviewReplySeoContextService.php` | Location SEO context |
| `app/Models/BrandVoiceSetting.php` | Brand voice model |
| `app/Models/AiReplySetting.php` | Per-tenant/location AI settings |
| `app/Models/ReviewReplyDraft.php` | Draft model with source label logic |
| `app/Console/Commands/GreplioRegenerateReviewRepliesCommand.php` | Manual regenerate |
| `app/Jobs/Greplio/DataForSeoReviewSyncJob.php` | Cron/Horizon import job |
| `app/Services/Greplio/ReviewSyncService.php` | Import pipeline entry |

---

## 17. Prompt Tracing / Debug Diagnostics

Use `greplio:inspect-review-reply-prompt` to trace the full generation pipeline
for a single review. This command is **diagnostic only** — it never writes to the
database or publishes to Google.

```bash
# Full trace including final prompts and AI result
php artisan greplio:inspect-review-reply-prompt --tenant=2 --review=144

# Skip AI call, show what would be sent to AI only
php artisan greplio:inspect-review-reply-prompt --tenant=2 --review=144 --no-ai
```

### Output Sections

**A. Review Input** — review_id, rating, review text, original text,
text_used_for_reply, language, rating-only detection.

**B. Brand Voice Input** — tone, approved_phrases, forbidden_phrases,
compliance_notes, default_apology_style. Empty/missing fields show as
`present: no` and do not fail generation.

**C. AI Settings Input** — ai_enabled_resolved, ai_enabled_source, model,
reasoning_effort, max_output_tokens, force_used, generation_trigger.

**D. Highlights / Aspects Input** — raw provider aspects, safe aspects
(Food/Service/Atmosphere), weak metadata aspects, trusted review highlights,
review text positive/improvement highlights. Shows exactly what is passed
to the AI prompt.

**E. Anti-Repetition / Style Input** — recent suggested replies (count +
values), manual style example openings, strategy, risk level.

**F. Final Prompts Sent to AI** — the exact system prompt and user prompt
that would be sent to the AI provider. This is the most important section
for understanding generation behavior.

**G. AI Result** — provider_attempted, provider_succeeded, model, error
diagnostics, sanitized draft text.

**H. Evaluator Result** — fallback_used, fallback_reason, unsupported_terms,
grounding_warnings.

**I. Final Result** — generation_source, source_display (A/F/M/U),
google_api_calls (always 0).

### Safety

- Full prompts are only shown through this explicit manual command.
- Normal cron/Horizon production logs only include summary fields
  (review_id, trigger, provider_attempted, provider_succeeded, model,
  source, fallback_reason, ai_enabled_resolved, google_api_calls).
- No secrets, API keys, or auth headers are ever output.
- `google_api_calls` is always 0.
- No database writes. No Google publishes.

---

## 18. KISS Baseline (2026-07-25)

### Active Architecture

```
AI generate (single call) → hard safety evaluator → one safety repair retry → save A
Fallback only for: provider failure | truly unrepairable hard safety failure
```

No critique loop. No LLM scoring. No multi-agent. No phrase banks. No language-specific prompt sections.

### Prompt

Simple transparent Brand Voice prompt. Review context in user prompt. Reply in original review language. "Write one owner reply to this review... Return only the reply text."

### Safety Rules

| Hard safety (blocks) | Quality warning (never blocks) |
|---|---|
| compensation/refund/discount/free/remedy offers | repetitive_template |
| invented details (rating-only or ungrounded) | generic_stale_template |
| review change requests | negative_generic_reply |
| unsafe promotional claims | ignores_negative_complaint |
| wrong language / script corruption | overused phrases |
| contains "needs approval" text | generic closings |
| empty/useless reply | |
| written-review exact duplicate | |

### Low-Information Rating-Only Reviews

- `isLowInformationRatingOnly()`: rating exists AND all three text fields empty
- Aspects/highlights excluded from AI prompt
- Exact duplicates are soft warnings (not hard-blocked)
- Short safe replies based on rating + Brand Voice only

### Diagnostics

- `prompt_included_safe_review_aspects` → false for low-info rating-only
- `prompt_included_review_aspects` → false for low-info rating-only
- Audit labels: `soft_duplicate_low_info_rating_only` vs `exact_duplicate_actionable_reply`

### Proven Baseline

- 129 A / 0 F
- google_api_calls: 0
- published rows: 70 (non-actionable)
- force_used: true
- provider_succeeded: true on all rows
- evaluator_passed: true on all rows
- em dash count: 0
