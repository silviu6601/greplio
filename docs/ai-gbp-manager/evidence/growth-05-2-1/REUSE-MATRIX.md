# GROWTH-06.1 — Posts & Calendar reuse matrix

GROWTH-06.1 objective: one automatic weekly Google Business Profile update per
eligible location, from confirmed facts only, as a private draft in Posts &
Calendar. Public publication stays out of scope.

| Capability | Existing | Missing | Reuse | Minimal modification |
|---|---|---|---|---|
| Business facts | Business Twin + BusinessIntelligenceContext | — | `BusinessTwinService`, `BusinessIntelligenceContext` | none |
| Keyword/competitor evidence | Keyword Research, Competitor Intelligence | — | `ContinuousIntelligenceService`, `OpportunityCandidates` | none |
| Confirmed-service eligibility | GrowthOpportunity lifecycle + service decisions | — | `ContentManagerService::topics()` already filters unconfirmed services | none |
| AI Brain drafting | `ContentDrafter::draftPost()` (task `gbp_post_draft`) | — | AiTaskRegistry/AiTaskResolver/AiTaskGuardrails | none |
| Content records | `BusinessContentItem` (gbp_post, educational_post, offer, event, website_article) | — | model + dedupe_key + status state machine | none |
| Calendar/scheduling | `scheduled_for`, `schedule()` action, schedule filter | — | `ContentManagerService::schedule()` | none |
| Private approval | draft → ready_for_review → awaiting_approval → approved, human review only | — | existing approve/reject/defer/cancel actions | none |
| Weekly automatic draft | — | no weekly job calls `ContentManagerService` for confirmed topics | new job mirroring `DraftWeeklyIntelligence` | one scheduled job |
| Topic selection guard | `ContentPolicyGuard`, content policy | — | existing guard | none |
| Google post publication | provider client has no localPosts write path | bundle.social/Google localPosts create | none in this package | explicitly excluded until authorized |

## GROWTH-06.1 proposal

Add one scheduled job (draft-only) that:

1. Selects eligible connected locations with an active weekly manager.
2. Reads confirmed Business Twin facts and the latest keyword/competitor
   evidence through the existing services.
3. Picks at most one topic whose related service is owner-confirmed.
4. Calls `ContentManagerService` to generate a private `gbp_post` draft via the
   existing AI Brain `gbp_post_draft` task (DeepSeek Flash only).
5. Leaves the item `awaiting_approval`; it is never published automatically.

If no specific offering is confirmed, a truthful general business update may be
drafted from confirmed facts only. No facts are invented to fill the queue.

Draft-only implementation can proceed independently of the live Google
publication blocker under the existing repository rules. Public post
publication remains disabled until a specific authorized external-write gate is
recorded by the owner.
