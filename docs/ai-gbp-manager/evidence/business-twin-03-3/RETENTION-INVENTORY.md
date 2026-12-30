# Retention inventory (BUSINESS-TWIN-03.3, read 30 December 2026)

Engineering reading of published terms, not a legal opinion. Nothing below is resolved until the owner (with
legal advice where needed) decides. No real customer data was deleted for this package.

## Sources

| Source | What the published text says | Link |
|---|---|---|
| Google Business Profile APIs | Content may be stored only temporarily, at most 30 calendar days, securely, not "manipulated or aggregated". A client who leaves must be able to disassociate within seven business days. | https://developers.google.com/my-business/content/policies |
| DataForSEO | No limit on how long a client keeps its own copies and no deletion duty at the end of service. Section 7.1 limits how search-engine data may be used. Its own task data is kept 365 days. | https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions |
| bundle.social (updated 28 December 2026) | A disconnected account and tokens are deleted after 48 hours. Imported reviews are kept for the life of the bundle.social account. Backups 30 days, logs 7 days. | https://bundle.social/privacy |
| DeepSeek Open Platform (Chinese policy, effective 11 November 2026) | Unless agreed otherwise in writing, encrypted and de-identified API inputs and outputs may be used to train and improve models. Data is processed in China. No fixed retention period found for API content. | https://cdn.deepseek.com/policies/zh-CN/deepseek-open-platform-privacy-policy.html |
| OpenAI | Not re-read in this package. | - |

## What Greplio holds

| Data | Table | Purpose | Removed when | Open question |
|---|---|---|---|---|
| Connected profile snapshot | `profile_snapshots` | audits, context | expiry, disconnect | none found |
| Facts from providers and public reading | `business_facts` | context | expiry, disconnect | owner answers are kept on purpose |
| Audits, guard scans, assessments, growth plans | `profile_audits`, `profile_guard_scans`, `business_assessments`, `business_growth_plans` | advice | expiry and disconnect redact the content | none found |
| Connected reviews | `business_reviews` | replies | 30 days without being re-read | **not removed on disconnect**; kept up to 30 more days |
| Public reviews | `business_public_reviews` | reputation, replies | location deleted | author names are personal data with no agreed period |
| Business Twin versions | `business_twin_versions` | history, change detection | location deleted | **holds connected-profile content with no 30-day limit** |
| Recommendations | `growth_opportunities` | dashboard | location deleted | derived from connected content |
| AI execution records | `ai_executions` | traceability | content cleared at expiry (30 days) and on disconnect | processor's own copy is outside our control |
| Website reading | `business_facts` (`public_website_evidence`) | candidates | 7-day freshness, then expiry; disconnect | none found |

## Verified behaviour

- Expiry of connected reviews not re-read for 30 days:
  `BusinessIntelligenceAccuracyTest::test_connected_review_content_not_read_for_thirty_days_is_removed` (isolated data).
- Snapshot, fact, audit and execution expiry: `ProfileOptimizationFoundationTest`, `ComprehensiveProfileAuditTest`.
- Disconnect behaviour above is from reading `ProfileRetentionService::purgeDisconnectedLocation`; it has no
  dedicated test.

## Decisions needed from the owner

1. **DeepSeek:** customer review text and business facts go to a processor whose policy allows training on them by
   default. Options: a written opt-out or agreement with DeepSeek, another provider for tasks with review text, or
   accept and disclose it. This blocks a production launch decision.
2. **Business Twin history:** remove connected-profile content from versions older than 30 days, or obtain legal
   advice that it may be kept. Deleting history cannot be undone, so it was not done.
3. **Disconnect:** delete connected reviews at once instead of within 30 days (recommended).
4. **Public reviews:** set a retention period for author names and text.
5. **bundle.social:** ask for deletion of imported reviews when a business leaves, and record a data agreement.

## Closure update (30 December 2026)

This replaces any earlier statement here that Business Twin history keeps connected Google content: versions hold
only public DataForSEO data. Disconnect now removes connected reviews at once. The owner approved the cleanup and
`data-retention:inventory --apply` removed the 32 invented reviews of location 92; 0 connected reviews remain.
Processor terms and open questions: `closure/PROCESSORS-AND-RETENTION.md`.

