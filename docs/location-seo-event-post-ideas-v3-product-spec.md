# Location SEO Event Post Ideas V3

## 1. Why V1/V2 failed

V1 showed raw event opportunities one per row — a technical dump of DataForSEO results.

V2 generated one AI draft per source page, resulting in 139 repetitive rows with generic text like "Planning a night out around local events..." Each row was nearly identical because many source pages cover the same geographic area. The user saw a wall of redundant drafts with excessive warnings and technical metadata.

Both versions failed because they exposed the data model directly instead of answering the business owner's real question: "What should I post?"

## 2. What the user actually needs

A short, curated list of post ideas that:
- Feels helpful, not overwhelming
- Uses their Brand Voice and business type
- Explains *why* the idea works for their business
- Tells them what to verify before publishing
- Shows which sources inspired the idea
- Lets them copy, regenerate, or dismiss each idea
- Never auto-publishes

## 3. New draft-first aggregated workflow

Instead of one row per source page, aggregate many raw opportunities into a small set of Brand Voice-aware post ideas.

Raw opportunities → theme-based grouping → aggregated post idea generation → curated filtered display.

Default UI shows at most 12 post ideas, with at most 3 per location.

## 4. Difference between raw event sources and user-facing post ideas

Raw event sources are individual DataForSEO results: a specific event page, a seasonal calendar entry, a local directory listing. They are research data.

User-facing post ideas are synthesized marketing copy: a specific angle on why local events matter for this business, written in their brand voice, with source attribution in the detail view.

## 5. Brand Voice rules

- Use tenant's BrandVoiceSetting: tone, approved_phrases, forbidden_phrases, compliance_notes
- Use tenant's IndustryOnboardingSetting: industry (bar_pub, restaurant, salon, etc.)
- Bar/Pub: focus on nightlife, local plans, drinks, concerts, sports, festivals, rooftop/evening context
- Never invent specific event names or dates when based on source pages
- If sources are generic directories, use safe wording: "local events nearby", "plans around the city"

## 6. Source-page-safe post policy

- Source-page drafts do not invent specific event names/dates
- Mark `needs_source_check = true` when based on source pages/directories
- Safe language: "after your evening plans", "before or after local events", "check our hours"
- Unsafe: "Join us for the Jazz Festival on June 15th" unless verified

## 7. Default UI acceptance criteria

- Page title: "Local Event Post Ideas"
- At most 12 visible post ideas
- At most 3 per location
- No raw source-page dump
- Every idea has draft text, why-it-helps, what-to-verify
- Source evidence in detail view
- Brand Voice used
- Bar/Pub: nightlife/local event angle, no back-to-school/children content
- No Google auto-publishing

## 8. Data compatibility

- Existing LocationSeoEventOpportunity rows preserved (not deleted)
- Existing LocationSeoSuggestion rows preserved
- New LocationSeoEventPostIdea model for aggregated ideas
- Old source-page drafts marked `superseded_by_event_post_ideas_v3` in metadata
- Audit export includes both raw sources and aggregated ideas

## 9. No Google auto-publishing safety

- All drafts are internal only
- Human review required
- No Google My Business write/publish/update API calls
- Copy-to-clipboard only, user publishes manually
