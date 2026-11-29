# AI Prompt Inventory

Date: 2026-11-30. 187 files under `app/` match prompt-related terms. The major
generators/intelligence engines and provider plumbing are listed here; this is
not an exhaustive per-line catalog.

## AI provider plumbing

- `app/Services/Greplio/Ai/GreplioAiRouter.php`
- `app/Services/Greplio/Ai/Providers/OpenAiTextProvider.php`
- `app/Services/Greplio/Ai/Providers/DeepSeekTextProvider.php`
- `app/Services/Greplio/Ai/Providers/AbstractOpenAiCompatibleTextProvider.php`
- `app/Services/Greplio/Ai/GreplioAiResult.php`, `GreplioAiException.php`

## Intelligence engines / generators

- Review replies: `ReviewReplyDraftService`, `AiReply*` services, review reply
  critique/selector/blind-judge settings.
- Content / Google posts: `GooglePostTextGenerator`, `GooglePostImageGenerator`,
  `ContentIdeas/ContentOpportunityIntelligenceEngine`.
- Customer issues: `CustomerIssues/CustomerIssueIntelligenceEngine`,
  `CustomerRecoveryResearchService` + research providers.
- Local visibility / SEO: `LocalVisibility/LocalVisibilityIntelligenceEngine`,
  `LocationSeo*` services and generators.
- Profile manager: `GoogleProfileManager*`, `GoogleProfileHealth*`.
- Marketing: autonomous marketing platform generators (social posts, blogs).

## Research workflows already present

- `CustomerIssues/Research/` (curated, DataForSeo SERP, Google policy providers).
- `GreplioRefreshGoogleReviewPolicySourcesCommand`,
  `GreplioGoogleReviewPolicyRefreshCommand`.

These are early, feature-specific research implementations and should be folded
into the shared Admin AI Brain rather than copied.

## Findings vs the mandatory principle

- Prompts are embedded in service classes and console commands; there is no
  central prompt registry, versioning, or admin visibility today.
- Multiple overlapping generators exist (review reply, content, SEO) and should
  be consolidated behind the Business AI Manager + shared prompt registry.
- Research exists only for a subset of features and is not unified.
- No Admin AI Brain feature registry is implemented.

## Clean restart action

Inventory every application-owned prompt, move them into versioned, admin-visible
prompt definitions, and register one intelligence module per customer-facing
feature (see ADMIN-AI-BRAIN.md and TARGET-ARCHITECTURE.md).
