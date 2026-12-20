# R3 provider capability matrix

Date: 20 December 2026 · R3 read-only preparation. This matrix maps each R3
execution capability to the official documentation and the actual application
adapter. It does not authorize any live provider operation.

Status vocabulary: `implemented`, `documented`, `externally_unverified`,
`unsupported`, `requires_authorization`, `not_implemented`.

## Providers

| Provider | Role in Greplio | Official reference |
| --- | --- | --- |
| bundle.social | Google Business Profile OAuth, profile reads and (R3) safe field updates | https://info.bundle.social/api-reference/platforms/google-business |
| bundle.social reviews | Review import, existing replies and reply submission | https://info.bundle.social/api-reference/platforms/google-business-reviews |
| bundle.social posts | Google Business Profile local posts | https://info.bundle.social/api-reference/client/post/create-post |
| DataForSEO | Local market intelligence: keyword, ranking, competitor and public-profile observations | https://docs.dataforseo.com/v3/ |
| DeepSeek / OpenAI | Central AI Brain generation, research and evaluation | configured in `services.ai_brain` |

## bundle.social — Google Business Profile

Adapter: `app/Services/GoogleBusiness/BundleSocialClient.php`.

| Capability | Adapter method | Status | Notes |
| --- | --- | --- | --- |
| Read connected account | `getGoogleBusinessAccount` | implemented | Returns the connected account for a team. |
| Read business location | `getGoogleBusinessLocation` | implemented | Includes profile fields requested by the caller. |
| Read available categories | `getGoogleBusinessAvailableCategories` | implemented | Category eligibility source. |
| Read attributes | `getGoogleBusinessAttributes` / `getGoogleBusinessAvailableAttributes` | implemented | Attribute/accessibility definitions. |
| Read service list | `getGoogleBusinessServiceList` | implemented | Authoritative current services. |
| Read food menus | `getGoogleBusinessFoodMenus` | implemented | Read-only; restaurants only. |
| Read media | `getGoogleBusinessMedia` | implemented | Photo/media provenance. |
| Read place-action links | `getGoogleBusinessPlaceActionLinks` | implemented | Appointment/book links. |
| Read search keywords | `getGoogleBusinessSearchKeywords` | implemented | Profile performance keywords (if entitled). |
| Update location fields | `updateGoogleBusinessLocation` | documented, externally_unverified | Supports description/category/name/address/website boundaries; no live write without authorization. |
| Update hours | `updateGoogleBusinessHours` | documented, externally_unverified | Regular and special hours. |
| Update attributes | `updateGoogleBusinessAttributes` | documented, externally_unverified | Boolean attributes. |
| Update service list | `updateGoogleBusinessServiceList` | documented, externally_unverified | R3 service-list execution target. |
| Upload and attach media | `uploadFile` / `createGoogleBusinessMedia` | documented, externally_unverified | Photo features. |
| Create place-action link | `createGoogleBusinessPlaceActionLink` | documented, externally_unverified | Action-link execution. |
| Connect / disconnect OAuth | `connectGoogleBusinessAccount` / `disconnectGoogleBusinessAccount` | implemented | Onboarding only; do not disconnect the QA account. |
| Channel selection | `setGoogleBusinessChannel` / `unsetGoogleBusinessChannel` | implemented | Onboarding state verification. |

## bundle.social — posts and reviews

| Capability | Adapter method | Status | Notes |
| --- | --- | --- | --- |
| Create Google Business Profile post | `createPost` | documented | `topicType` STANDARD/EVENT/OFFER/ALERT; publishing remains disabled and unverified. |
| Start review import | `startGoogleReviewsImport` | documented | Asynchronous import. |
| Poll review import | `getGoogleReviewsImportStatus` | documented | `reviews:sync-pending-imports` polls it. |
| List reviews | `listGoogleReviews` | documented | Review Center inbox source. |
| Update review reply | `updateGoogleReviewReply` | documented | Reply submission stays disabled and unverified. |
| Delete review reply | `deleteGoogleReviewReply` | documented | Disabled and unverified. |

## DataForSEO — market intelligence

Adapter: `app/Services/DataForSeo/DataForSeoClient.php`.

| Capability | Adapter method | Status | Notes |
| --- | --- | --- | --- |
| Public business info | `businessInfoLive` | implemented | `business_data/google/my_business_info/live`. |
| Business listings search | `businessListingsSearchLive` | implemented | Public discovery. |
| Business info by identity | `businessInfoByIdentityLive` | implemented | Stable identity lookup. |
| Google reviews (public) | `googleReviewsLive` / `googleReviewsTaskResult` | implemented | Public review observations; not the managed profile. |
| Google My Business updates | `googleMyBusinessUpdatesLive` | implemented | Public update observations. |
| Maps visibility | `googleMapsLiveAdvanced` / `googleMapsLiveAdvancedBatch` | implemented | Coordinate grid ranking measurement. |
| Keyword ideas | `keywordIdeasLive` | implemented | `dataforseo_labs/google/keyword_ideas/live`. |
| Keyword suggestions | `keywordSuggestionsLive` | implemented | Long-tail discovery. |
| Related keywords | `relatedKeywordsLive` | implemented | Related search clusters. |
| Search volume | `keywordSearchVolumeLive` | implemented | City-level Google Ads demand; labelled separately from Maps impressions. |
| Location-code resolution | `resolveAdsLocationCode` / `resolveLocationCode` / `resolveLabsLocationCode` | implemented | Deterministic scoping helpers. |

## AI Brain providers

| Capability | Where | Status |
| --- | --- | --- |
| Managed generation (drafts, interpretation) | `AiProviderRouter` → DeepSeek Flash default | implemented, real generation observed |
| Managed research and evaluation | `AiBrainFeature` / `PromptRegistryService` | implemented |
| Cost accounting | `BudgetGuard` / `AiCostReservation` | implemented; shared USD 100/day ceiling applies on development tier |

## R3 execution boundary

No live Google Business Profile mutation, post, reply, message or charge is
authorized by this document. R3 execution requires a separately authorized test
or customer destination plus independent provider read-back before any external
success is claimed. The service-list update boundary and content policies remain
the authoritative references:

- https://developers.google.com/my-business/content/services
- https://developers.google.com/my-business/content/policies

## R3 verification status (implementation f920280e)

Status below separates documentation, local implementation, isolated simulation
and real-provider evidence. `verified through independent read-back` is only
claimed after a real provider operation is reconciled; it has not happened yet.

| Capability | Documentation | Adapter | Local tests | Simulation | Real provider read | Independent write read-back |
| --- | --- | --- | --- | --- | --- | --- |
| Service-list read | documented | `getGoogleBusinessServiceList` | tested | exercised | exercised via DEV/public snapshot where available | not applicable to read |
| Service-list update | documented | `updateGoogleBusinessServiceList` | tested | verified in isolated simulation | not performed | unverified |
| Profile read | documented | `getGoogleBusinessLocation` | tested | exercised | DEV NeoQRcode profile page rendered | read only |
| Maps ranking | documented | `googleMapsLiveAdvancedBatch` | tested | not used | two genuine 7x7 DataForSEO scans compared | read only |
| AI generation | configured | AiProviderRouter → DeepSeek Flash | tested | n/a | real `service_description_draft` settled | n/a |

The simulated service-list execution was performed by
`ProfileChangeExecutionService::executeSimulated()` and is recorded as
`SIMULATED CONNECTED PROFILE`; it does not establish a real Google write.
