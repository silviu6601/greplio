# GROWTH-05.1.1 — investigation report

## Branch and revision

- Branch: `feature/customer-dashboard`
- Local HEAD: `ecd33d2f2329944ca7accc584bec5d10a4d01168`
- `origin/feature/customer-dashboard`: identical (`0` behind, `0` ahead after fetch)
- DEV is served from this working tree (`APP_ENV=production`, `APP_URL=https://dev.greplio.com`).

## What was inspected

### Live DEV (authenticated QA account, credentials never exposed)

Home, Keyword Research, Competitor Intelligence, Google Maps Rankings, Growth Opportunities,
Services, Categories, Business Profile and Business Twin were opened on location 106
(tenant 1, "Dental Clinic Demo Postify", Iași, Romania).

### Database and retained evidence

Location 106 is Google-connected with a bundle.social team id. Before correction it held two
category questions (`Stomatolog`, `Stomatolog estetician`) and one active service question
(`tratament retragerea gingiilor`), plus many superseded treatment rows that had been collapsed by
the old generic-head clustering.

### Code inspected

`OpportunityCandidates` (including `clusterConfirmations()` and `serviceHead()`), `ServiceIdentity`,
`ServiceAliases`, `SearchInterpretation`, `SearchQuality`, `ServiceInventoryService`,
`GrowthActionBridge`, `BusinessRecommendations`, `OwnerAttention`, `BusinessCategoryResolver`,
`BusinessMarketResolver`, the profile-area pages/views, `ProfileProposalService`,
`ProfileChangePayloadBuilder`, `ProfileChangeExecutionService`, the description drafters and the
bundle.social client.

## Root causes

1. **Generic-head clustering.** `OpportunityCandidates::clusterConfirmations()` used a
   language-specific "service head" (`tratament`, `treatment`, `service`, …) as the identity key.
   That merged commercially distinct treatments into one question and made `waitingOn()` attach a
   different treatment's question to searches such as `tratamentul endodontic`.
2. **Services page duplication.** The Services area rendered both the new Livewire inventory and the
   older Filament profile-lines table/cards, producing a redundant "Search / No results / Nothing to
   list yet" empty state below the real list.
3. **Generic suggestion reason.** `ServiceInventoryService` labelled every questioned service
   "Related search" instead of naming the actual source (catalogue, competitor, website, searches).
4. **Mixed notification counting.** `OwnerAttention` added service and category confirmation
   opportunities to the same "recommendations" count instead of exposing them separately.
5. **Category display.** Categories/Business Profile displayed the provider's English label
   ("Dental clinic") rather than the verified localized Romanian label while retaining the canonical
   `gcid` identity.
6. **Unrestricted category entry.** Primary/additional category edits accepted free text (with a
   provider lookup only at proposal time), rather than a searchable selector backed by the Google
   category catalogue.
7. **Category proposal language.** The category lookup used `en` regardless of the business market.

## Minimum necessary changes

The classification correction removes the generic-head identity entirely and relies on canonical
service identity produced by `SearchInterpretation` (which strips price, place, hours, urgency and
insurance modifiers). A separate deterministic guard treats a generic head followed only by the
business type as broad evidence, so "general dental treatments" never becomes an owner question.
The Services, notification, category and description corrections reuse existing services and do not
introduce a new engine, table, provider or AI route.

## Reusable components

- `SearchInterpretation` already separates service identity from modifiers.
- `ServiceIdentity` already provides the canonical, case/whitespace-insensitive key.
- `ServiceAliases` already stores declined-service equivalent wording.
- `BusinessCategoryResolver` already keeps canonical identity and localized label separate.
- `BundleSocialClient::getGoogleBusinessAvailableCategories()` already provides the verified
  catalogue used by the new selector.
- `ProfileProposalService`, `ProfileChangePayloadBuilder`, `ProfileChangeExecutionService` and
  `GrowthActionBridge` already implement approval, execution and read-back; they were reused.
