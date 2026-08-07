# Location SEO Event Opportunities V2

## 1. What the user needs

A bar/pub owner wants Greplio to help them post on Google about local events -- without doing any of the research themselves. They want:

- Automatic internal post drafts that sound like their business.
- Clear indication of which drafts are ready to use and which need source verification.
- Easy copy-paste into Google Business Profile.
- No confusing technical concepts like "event sources," "actionability," "choose_event_first."
- Never, ever auto-publishing to Google.

## 2. Why the old implementation failed

- Default filter showed "Action queue" (ready_to_draft + review_existing_draft). When all drafts were source_draft_needs_verification (tenant 2: 139 drafts), the table appeared empty.
- Exposed raw event-opportunity rows as the main UX instead of draft-review workflow.
- Used technical labels: "Event sources," "Action queue," "choose_event_first."
- Forced users to understand event classification before they could get value.
- Summary widget crashed on undefined variables.

## 3. New default workflow

1. Greplio automatically generates internal drafts for eligible opportunities using Brand Voice.
2. User opens the page and immediately sees drafts organized by review priority.
3. User reviews drafts, copies text, or regenerates.
4. User publishes manually in Google Business Profile.
5. Greplio never auto-publishes.

## 4. Draft-first UX

The main table shows drafts, not raw opportunities. Every visible row has:
- A location name
- A draft excerpt (first 1-2 lines)
- A status badge (Draft ready / Needs source check / Can generate / Hidden)
- What to verify
- Actions: View draft, Copy draft, Regenerate draft, Open source, Mark not relevant

Default view priority:
1. If drafts_ready > 0: show Drafts ready + Needs source check tabs active.
2. If drafts_ready = 0 but needs_source_check > 0: show Needs source check tab active.
3. Never show empty table when useful drafts exist.

## 5. Brand Voice integration

Every draft uses:
- BrandVoiceSetting tone, approved_phrases, forbidden_phrases, compliance_notes.
- IndustryOnboardingSetting business_type for angle selection.
- Location/business category context.
- Source title/domain/date safely (never invents events).

For Bar/Pub:
- Good angles: local events nearby, concerts, nightlife, after-work drinks, pre/post-event visits.
- Avoid: school/children/family-only, unverified events, fake offers, sponsorship claims.

## 6. Source-page-safe draft policy

Source pages are directories/calendars that list multiple events. They are not confirmed single events.

Policy:
- Source-page drafts are allowed but marked needs_source_check = true.
- Drafts use general local-context language, never claim a specific event.
- User must verify source before publishing.
- "This draft was inspired by an event source page, not one confirmed event."

## 7. Review checklist

Every draft view shows:
1. Confirm source details (URL, domain, date).
2. Confirm event/date details if mentioned.
3. Confirm it fits this business.
4. Confirm no forbidden phrases.
5. Publish manually only -- Greplio never auto-publishes.

## 8. What is hidden from user by default

- skip and historical rows (not suitable).
- Technical columns: actionability_score, quality_score, confidence_score, relevance_score, duplicate fields, event_record_type, source_type.
- Raw event classification concepts.

## 9. No Google auto-publishing safety

- All output is draft-only.
- No Google write/publish/update API calls anywhere.
- Human review required before publishing.
- Compliance warnings included in every draft.

## 10. Data migration / compatibility with existing tables

- No schema changes required.
- No deletion of existing rows or suggestions.
- Existing owner_action_v2 values mapped to V2 queue_bucket values.
- Backward compatible with existing models and services.

## 11. V2 acceptance criteria

- [ ] User opens page and immediately sees useful drafts or a clear next action.
- [ ] No empty default table if useful drafts exist.
- [ ] Raw event/source rows are not the main experience.
- [ ] Every visible row has a draft, a reason, and a verification checklist.
- [ ] Brand Voice/business type is used.
- [ ] Source-page drafts never invent a specific event.
- [ ] All drafts are internal and require manual review.
- [ ] Google write check is clean.
