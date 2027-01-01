# GROWTH-06.1 investigation

Date: 1 January 2027
Starting implementation: `b8cdaede`; starting evidence: `9c90e5f0`
Final tested implementation: `271fe7b5`

## Signed-in DEV starting state

Location 106 was inspected through the authenticated dashboard at 1440 and 390 px.

- Business: Dental Clinic Demo Postify.
- Google connection: connected; matched by place ID.
- Research market: Iași, Romania; business language `RO`; localized category
  `Clinică de stomatologie`.
- Confirmed services: none. Six candidates still require the owner's decision.
- Google-listed services: none.
- Reviews: total unknown; no connected or public review rows held at inspection.
- Website: hosting placeholder, not reliable business evidence.
- Posts & Calendar: empty. It correctly refused to choose a topic until an offering is
  confirmed.
- Home and Growth Opportunities showed nine actions requiring owner input.

The signed-in inspection covered Home, Posts & Calendar, Business Twin, Services,
Keyword Research, Competitor Intelligence and Growth Opportunities. Dashboard language
was English while the research language was Romanian, independently.

A second final browser pass used an explicitly fictional isolated DEV tenant for real draft
workflow testing. Location 106 remained without a generated post because its evidence was
insufficient; no owner decision was fabricated.

## Existing implementation and gaps

Existing reusable pieces:

- `BusinessIntelligenceContext` and `BusinessMarketResolver` for canonical business facts,
  localized categories, market language and owner decisions.
- Growth Opportunity rows for stored keyword and competitor evidence.
- `ContentManagerService`, `ContentDrafter`, `ContentPolicyGuard`,
  `BusinessContentItem`, and the existing Posts & Calendar Filament page.
- The registered `content/gbp_post_draft` AI Brain task and `AiTaskResolver`, which routes
  it through the approved `deepseek/deepseek-flash` task configuration.
- Laravel scheduler and Horizon queue workers.
- `OwnerAttention` for the existing header/Home notification list.

Missing or unsafe behavior before implementation:

- No automatic weekly generation command or job.
- No durable location/week claim or retry state.
- Topic selection still depended mainly on legacy opportunity wording.
- Business content language was reduced to a country comparison.
- Contact and professional claims were not checked against verified capability.
- Concurrent weeks for one location could select the same topic.
- Edit, decline and postpone were hidden beneath a secondary action menu.

## Policy research

- Google Business Profile Help, **Create & manage posts on your Business Profile**:
  https://support.google.com/business/answer/7342169?hl=en
- Google Business Profile Help, **Business Profile photos, videos & posts content
  policy**: https://support.google.com/business/answer/7213077?hl=en
- bundle.social, **Google Business Profile Local Posts API**:
  https://bundle.social/google-business-profile-posts-api

The provider documentation supports standard, event, offer and alert post types and
provider-side scheduling. This package creates private standard-post drafts only. The
existing publication-disabled boundary remains in place; no real Google post was sent.

## Real execution findings and corrections

The real scheduler and Horizon workers were used for four explicitly fictional businesses
and two consecutive weeks. Errors were corrected rather than hidden:

1. A fixture UUID was missing. It was added and provisioning was rerun idempotently.
2. Different weeks for the same location raced. A per-location lock was added before claim
   and AI invocation.
3. Both weekly posts initially reused the same question angle. Angle selection now rotates
   from the location's existing post count.
4. Drafts inferred professional roles, internal confirmation wording, call channels and
   treatment frequency not present in the fixture. Deterministic guards now reject them,
   and failed topics are excluded from retries.
5. An independent reviewer found inferred daily specials, an estimate process and an
   unconfirmed combination of offerings. Guards were corrected and the three affected
   drafts were regenerated through DeepSeek Flash.

Every corrected output is retained as superseded evidence. The provider execution history
therefore includes the cost of rejected attempts.
