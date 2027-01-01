# GROWTH-06.1 architecture reuse matrix

| Need | Existing component reused | New work |
|---|---|---|
| Business facts and language | `BusinessIntelligenceContext`, `BusinessMarketResolver` | Content-specific projection and verified channel list |
| Categories | `BusinessCategoryResolver` and localized Google label cache | No new category model |
| Demand, ranking and competitors | Stored Growth Opportunity evidence | Deterministic topic scoring and evidence snapshot |
| AI configuration and execution | Admin AI Brain `content/gbp_post_draft`, `AiTaskResolver`, `AiProviderRouter` | No model or prompt change; richer supplied evidence and metadata |
| Draft writing | `ContentDrafter` | Provider/duration/request ID/evidence metadata |
| Validation | `ContentPolicyGuard` | Unconfirmed service, professional claim, internal wording and channel checks |
| Draft storage and history | `BusinessContentItem` | Location/week-scoped automatic dedupe key |
| Automatic scheduling | Laravel scheduler and Horizon | Hourly dispatcher, thin job and unique generation row |
| Owner notification | `OwnerAttention` and existing attention bell | Per-draft item linking to the exact record |
| Customer review UI | Posts & Calendar and its Livewire actions | Rationale, intended date and direct review controls |
| Isolation and testability | Existing development-tier guard and QA tenant pattern | Explicit fictional QA fixture and commands |
| Publication boundary | Existing disabled publication/dry-run path | None; remains disabled |
