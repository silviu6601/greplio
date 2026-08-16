# Bundle.social Integration Plan for Greplio

Reviewed sources, 2026-08-16:

- https://info.bundle.social/welcome
- https://info.bundle.social/api-reference/introduction
- https://info.bundle.social/api-reference/connect-social-accounts
- https://bundle.social/google-business-profile-api
- https://bundle.social/social-media-scheduling-api
- https://bundle.social/google-business-profile-api/errors
- https://info.bundle.social/api-reference/rate-limits
- https://info.bundle.social/api-reference/limits
- https://info.bundle.social/llms.txt
- https://github.com/bundleglobal

## 1. Executive summary

Greplio currently reads Google review and Business Profile data through DataForSEO and generates helpful drafts, but it deliberately never publishes to Google. Bundle.social gives Greplio a hosted OAuth/account connection flow and API-based publishing for Google Business posts, profile edits, and Google review owner replies.

This document describes how to add those capabilities safely:

- Bundle.social becomes the only external write/publish provider.
- DataForSEO remains the current read/import and discovery provider unless a future migration is explicitly approved.
- Approval mode is the default for posts and review replies.
- Automatic posting and automatic review replies are separate opt-in capabilities with strong guardrails.
- Every publish attempt is tenant-scoped, location-scoped, approval-logged, and auditable.
- No code, migrations, or production behavior changes are made by this document.

The intended customer outcome is a safe path from "Greplio helps me draft something" to "I approve or configure it, and Greplio publishes through Bundle.social."

## 2. Current Greplio state

### DataForSEO and import

- DataForSEO is used for read-only review sync, Google Business Profile sync/update discovery, and local event discovery.
- Review identity is stored on `reviews.external_review_id` and scoped by `tenant_id + location_id + provider_slug`.
- `ExternalLocationIdentity` stores provider identity data such as `provider_slug`, `place_id`, `cid`, `feature_id`, `maps_url`, and `profile_url`.
- DataForSEO review sync uses task-based `task_post` and `task_get` endpoints and supports pingback callbacks.
- DataForSEO currently does not publish replies. `DataForSeoReviewProvider::supportsReplyPublishing()` returns false.

### Review drafts

- `ReviewReplyDraft` already separates review status from publish status.
- Review statuses include draft, pending review, needs approval, approved, rejected, needs changes, and archived.
- Publish statuses include not ready, ready to publish, publish blocked, published, and failed.
- Greplio already has manual publish preparation and manual local publish marking.
- The current UI communicates that replies are drafts and must be pasted into Google manually.

### Local SEO and event post ideas

- `LocationSeoSuggestion`, `LocationSeoEventOpportunity`, and `LocationSeoEventPostIdea` store AI or rule-based drafts.
- Current actions are copy, view, plan, complete, dismiss, reopen, regenerate, and manual fallback.
- `LocationBusinessPost` currently stores synced/read Google Business posts, not locally authored publish records.
- Greplio already records audit events for several suggestion and reply workflows.

### Manual workflows

- Review replies, Google posts, profile fixes, photos, and event posts are designed to be copied and published manually in Google.
- `ReviewReplyManualPublishService` marks a draft as locally published but does not call an external publishing API.

### No Google write policy

- Existing prompts, UI copy, services, and tests repeatedly state that Greplio does not post to Google automatically.
- Existing provider capability and Google Business Profile readiness services only describe readiness; they do not publish.
- Bundle.social integration must preserve that default and treat any external publish path as a new opt-in capability.

## 3. Desired modes

There are two independent capabilities:

1. Social/Google Business posting.
2. Google review owner replies.

Each capability can run in approval mode or automatic mode.

### Approval mode

Posting:

- A Greplio owner, admin, or permitted manager creates or accepts a draft.
- Greplio routes the draft to the correct staff recipients based on location assignment and notification preferences.
- A staff member reviews the content, platform, channel, schedule, and location.
- The staff member approves, edits, rejects, or schedules the action.
- Greplio calls Bundle.social only after approval.
- Bundle.social receives either an immediate post request or a scheduled post request.

Review replies:

- Greplio generates a draft from the existing AI reply pipeline.
- Risk, reportability, star rating, brand voice, and existing owner reply state are checked.
- A permitted staff member approves, edits, or rejects the reply.
- Greplio calls Bundle.social's Google review reply endpoint only after approval.
- The updated reply state is written back to Greplio.

Who can enable it:

- Tenant owners or users with a new `publishing.approval` permission.
- Location-level settings may allow per-location overrides, but tenant-level defaults should exist first.

Who gets notified:

- Direct location users assigned with `receives_alerts`.
- Team members assigned with `receives_alerts`.
- HQ users for high-risk items according to existing routing rules.
- The original approver and acting user receive status notifications for publish success or failure.

What is automated:

- Finding assigned recipients.
- Creating an approval item and notification.
- Rendering a safe approval page.
- Calling Bundle.social after a valid human approval.
- Recording success or failure.

What still needs approval:

- Final content changes.
- Platform/channel selection when not already locked.
- Scheduled time changes.
- Re-publishing after a failed post.
- Overwriting an existing Google owner reply.

What is logged:

- Who created the draft.
- Who approved, rejected, edited, or scheduled it.
- Which Greplio location and Bundle social account were targeted.
- The exact request reference key and payload version.
- The Bundle response, webhook event, and final status.

### Automatic mode

Posting:

- A tenant explicitly enables automatic posting.
- The draft must satisfy all automatic-mode guardrails.
- Greplio creates a Bundle.social post or schedule without a per-item approval step.
- Failed posts are never silently retried forever. They enter a failed state and alert the location recipients.

Review replies:

- A tenant explicitly enables automatic review replies.
- The review must be 4-star or 5-star by default.
- The review must not be flagged as risky or possibly reportable.
- Brand Voice must be configured.
- The generated reply must pass the existing quality evaluator and forbidden-phrase checks.
- Greplio may publish through Bundle.social only when all of these checks pass.

Who can enable it:

- Tenant owner or an explicit high-risk admin permission.
- It must be a separate permission from normal approval-mode management.

Who gets notified:

- Location alert recipients receive publish confirmation.
- HQ users are notified for failures, account disconnects, or unexpected policy blocks.

What is automated:

- Draft generation from Greplio's existing AI pipeline.
- Guardrail evaluation.
- Bundle.social publish/reply call.
- Status reconciliation from webhooks or polling.

What still needs approval:

- 1-star, 2-star, and 3-star review replies.
- Risk and reportable reviews.
- Existing owner reply overwrites.
- Content with missing brand voice or a low-quality evaluation.
- Posts generated from unverified events, offers, services, or source pages.

What is logged:

- Which automatic policy version allowed the action.
- All guardrail inputs and outcomes.
- The full publish/reply request metadata and external reference.

## 4. Product safety rules

Default rules:

- Approval mode is the default for posting.
- Approval mode is the default for review replies.
- Automatic posting is a separate opt-in.
- Automatic review replies is a separate opt-in.
- 1-star, 2-star, and 3-star reviews always require human approval.
- Risk-alert and reportable reviews always require human approval.
- Existing Google owner replies are never overwritten without explicit human confirmation.
- Brand Voice is required before any automatic reply.
- Drafts from unverified events, offers, or source pages cannot auto-post.
- Staff schedules and location access remain authoritative for notification routing.
- Every publish or reply attempt has a tenant, location, actor, approval decision, external reference, status, and audit trail.
- No fake reviews, review incentives, review gating, or automatic review modification.
- Greplio never posts when the connected account is disconnected, reauth-required, or scheduled for deletion.

## 5. Bundle.social facts from docs

### API key auth

- Header: `x-api-key`.
- Missing key returns `401`.
- Invalid key returns `403`.

### Base URL

- `https://api.bundle.social`
- Most documented endpoints are under `/api/v1`.

### Team and organization model

- Organization owns API keys, webhooks, subscription/billing, and org-level limits.
- Team owns social accounts, posts, uploads, bots, invitations, and bio/link-in-bio.
- `teamId` is required by most publishing and account endpoints.
- API keys are shared across teams in one organization.
- Webhooks are configured at the organization level.
- Monthly post caps are organization-level.
- Rate limits and daily posting quotas are per team.

### Hosted connect flow

- Bundle.social recommends the hosted portal for most apps.
- `POST /api/v1/social-account/create-portal-link` creates a link.
- Required fields include `teamId` and `socialAccountTypes`.
- `redirectUrl` is optional in the API contract but recommended for normal app flows.
- `expiresIn` is in minutes, min 5, max 2880, default 10.
- `socialAccountTypes` supports values such as `FACEBOOK`, `INSTAGRAM`, `LINKEDIN`, `YOUTUBE`, and `GOOGLE_BUSINESS`.
- Hosted UI supports `hidePoweredBy`, `hideGoBackButton`, `hideUserLogo`, `hideUserName`, language, and success modal options.

### OAuth and channel selection

- OAuth grants platform access.
- Channel selection chooses the exact Page, channel, organization, location, board, subreddit, or workspace target.
- Facebook and Instagram via Facebook have an important Meta rule: select all managed Pages/Instagram accounts during OAuth, then choose the target channel in Bundle.
- Google Business requires channel selection: select a business location.

### Google Business posting

- Supported post types are `STANDARD`, `EVENT`, `OFFER`, and `ALERT`.
- `ALERT` currently supports `COVID_19`.
- Call to action options include `BOOK`, `ORDER`, `SHOP`, `LEARN_MORE`, `SIGN_UP`, and `CALL`.
- Google Business text limit is 1,500 characters.
- Google Business supports 0 or 1 image, no video.
- Image max size is 5 MB.
- Image min resolution is 250x250.
- Event title and offer coupon code max are 58 characters.
- Offer terms and conditions max are 1,500 characters.

### Google Business review import and reply

Documented endpoints:

- `POST /api/v1/misc/google-business/reviews/import`
- `GET /api/v1/misc/google-business/reviews/import?teamId=...`
- `GET /api/v1/misc/google-business/reviews/import/:importId`
- `GET /api/v1/misc/google-business/reviews?teamId=...&limit=...&offset=...`
- `GET /api/v1/misc/google-business/reviews/:reviewId?teamId=...`
- `PUT /api/v1/misc/google-business/reviews/:reviewId/reply`
- `DELETE /api/v1/misc/google-business/reviews/:reviewId/reply`

Review import behavior:

- Async import.
- `count` range is 1-250 per request.
- One active import per social account; a second active import returns `409`.
- Import statuses include `PENDING`, `FETCHING_REVIEWS`, `COMPLETED`, `FAILED`, and `RATE_LIMITED`.
- Review upsert is based on external review ID.

Review reply behavior:

- `PUT` creates or updates the owner reply.
- `comment` length is 1-4,096 characters.
- Google allows one owner reply per review.
- Sending `PUT` again overwrites the previous reply text.
- `DELETE` removes the owner reply.

### Post statuses

Bundle post statuses documented in the OpenAPI include:

- `DRAFT`
- `SCHEDULED`
- `POSTED`
- `ERROR`
- `DELETED`
- `PROCESSING`
- `REVIEW`
- `RETRYING`

Webhook `post.published` uses `data.status`; `POSTED` means live and `ERROR` means failed permanently.

### Webhooks

- Webhooks are organization-level and must use HTTPS.
- Header `x-signature` contains an HMAC-SHA256 signature.
- Payload shape is `{ "type": "...", "data": { ... } }`.
- Events include `post.published`, `comment.published`, `social-account.created`, `social-account.updated`, `social-account.deleted`, `team.created`, `team.updated`, and `team.deleted`.
- Delivery timeout is 15 seconds.
- Bundle retries 3 times with exponential backoff starting at 30 seconds.
- Endpoint auto-disables after 7 days without a successful delivery.
- Events can be re-sent from the dashboard or API.
- Greplio must be idempotent because events can be delivered more than once.

### Rate limits

- API-level limits are per endpoint and tracked by API key/organization, bearer token/user, or IP fallback.
- Burst: 100 requests per second.
- Short window: 500 requests per 10 seconds.
- Minute window: 2,000 requests per minute.
- Daily external posting limits are per connected social account and per platform tier.
- Google Business daily posting limits: FREE 10, PRO 20, BUSINESS 40.
- Monthly caps are organization-level.
- Monthly Google review/recommendation imports are per social account and tier-dependent.
- A single Google review import request is capped at 250 reviews.

### Google Business content limits

- 0-1 image only.
- Image max 5 MB.
- Image min resolution 250x250.
- Text max 1,500 characters.

### Error and reconnect behavior

- Bundle normalizes transient versus non-transient errors.
- `errorsVerbose` contains platform-specific code, user-facing message, raw message, and `isTransient`.
- Common retryable causes are rate limits, temporary platform errors, and network failures.
- Common non-retryable causes are invalid arguments and expired/revoked auth.
- Bundle checks some connected accounts every 6 hours for remote disconnect.
- `social-account.updated` can include a `socialAction` with `REMOTE_DISCONNECT_DELETION_SCHEDULED`, `REMOTE_DISCONNECT_UNAUTHORIZED_WARNING`, or `REMOTE_DISCONNECT_REAUTH_REQUIRED`.
- Organizations can configure `deleteAccountAfter` to create a reconnect grace window.

### Endpoint details requiring OpenAPI confirmation

- Whether a single Bundle team can hold multiple `GOOGLE_BUSINESS` social accounts at once.
- Exact `social-account.set-channel` payload for Google Business location selection.
- Exact `referenceKey` retrieval behavior and whether all publish actions support it.
- Exact post retry endpoint and expected payload.
- Exact webhook canonical signing string.
- Whether Google Business review import returns the same `externalReviewId` string as DataForSEO.
- Whether review reply success emits a webhook event or only returns the updated review.
- Exact Google Business profile patch field allowlist for every field Greplio might want to use.
- Exact organization/team deletion and copy behavior for tenants that disconnect.

## 6. Enrollment architecture

Recommended high-level flow:

1. Greplio tenant starts publishing setup.
2. Greplio creates or links a Bundle team.
3. User opens Bundle hosted portal link.
4. User connects Google Business, Facebook, Instagram, or another supported platform.
5. Greplio receives a webhook or the user returns to the redirect URL.
6. Greplio refreshes connected account status.
7. User maps the Bundle account/channel/location to a Greplio location.
8. Greplio marks the location publishing-ready.

### Step details

1. **Start publishing setup**
   - Add a Setup Greplio step or Settings page called "Publishing" or "Connected Accounts".
   - Require an existing active Greplio location.

2. **Create or link Bundle team**
   - The Bundle organization is Greplio's platform-level organization.
   - Greplio stores the Bundle `teamId` on the tenant.
   - Use `POST /api/v1/team/` to create a team if no link exists.
   - Use an idempotent lookup before creation to avoid duplicate teams.

3. **Open hosted portal**
   - Greplio calls `POST /api/v1/social-account/create-portal-link`.
   - Set `teamId`.
   - Set `socialAccountTypes`.
   - Set `redirectUrl` to a Greplio connected-accounts page.
   - Use a short expiry, for example 30-60 minutes.
   - Hide Bundle "powered by" wording if allowed by Greplio branding requirements.

4. **Connect accounts**
   - Google Business users must select the correct business location.
   - Facebook and Instagram via Facebook users must follow Bundle's Meta rule and select all managed pages/accounts during OAuth.

5. **Receive callback or webhook**
   - Prefer webhook `social-account.created` or `social-account.updated`.
   - Also handle the redirect URL as a UI refresh trigger.
   - Never trust the redirect URL alone for account readiness.

6. **Refresh account status**
   - Call the team/social-account endpoints or `GET /api/v1/social-account/by-type`.
   - Store display name, platform, channel IDs, external ID, and disconnect deadline.

7. **Map to Greplio location**
   - For Google Business, map the selected Bundle business location/channel to a Greplio `Location`.
   - Reuse `ExternalLocationIdentity`-style data or create a dedicated mapping table.
   - Show the existing Greplio location name, address, place ID, and CID to reduce mapping mistakes.

8. **Mark publishing-ready**
   - Update location setup readiness.
   - Do not mark publishing-ready unless the Bundle account is connected, channel-selected, and mapped.

### Tenant-level versus location-level Bundle team decision

Options:

- One Bundle team per Greplio tenant.
- One Bundle team per Greplio location.

Recommendation:

- Use one Bundle team per Greplio tenant as the primary model.
- Connect one Google Business social account per Greplio location inside that team.
- If Bundle confirms or enforces only one `GOOGLE_BUSINESS` social account per team, fall back to one team per location under the same tenant.
- In either case, Greplio must store the mapping from Bundle `teamId` and social account to Greplio tenant and location.

Risks:

- Multiple same-type accounts in one team may be unsupported or difficult to query by type.
- A per-tenant team can reduce location-level isolation if a bad publish action is not rechecked.
- A per-location team increases team count and requires more mapping and deletion handling.
- Monthly org-level caps are shared either way.

Unknowns:

- Bundle team quotas and any soft limits.
- Whether team name collision is allowed.
- Whether `GET /api/v1/social-account/by-type` reliably supports multiple same-type accounts.

## 7. Identity mapping

The integration should not force a single identity model into the existing `ExternalLocationIdentity` table too early. A dedicated mapping layer is safer because Bundle has its own team, social account, channel, and review IDs.

### Greplio tenant to Bundle team

Proposed model:

`bundle_social_teams`

- `tenant_id`
- `bundle_team_id`
- `bundle_organization_id`
- `name`
- `status`
- `last_synced_at`
- `metadata`

### Greplio location to Bundle social account or channel/location

Proposed model:

`bundle_social_location_mappings`

- `tenant_id`
- `location_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `external_location_id`
- `external_channel_id`
- `mapping_status`
- `confidence`
- `verified_at`
- `metadata`

### Greplio post draft to Bundle post

Proposed model:

`bundle_social_posts`

- `tenant_id`
- `location_id`
- `source_type`
- `source_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `bundle_post_id`
- `reference_key`
- `status`
- `scheduled_at`
- `published_at`
- `error_code`
- `retry_count`
- `payload_snapshot`

### Greplio review to Bundle imported Google review

Proposed model:

`bundle_social_review_mappings`

- `tenant_id`
- `location_id`
- `review_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `bundle_review_id`
- `external_review_id`
- `mapping_status`
- `mapping_confidence`
- `verified_at`

### Approval token to post or reply action

Proposed model:

`publishing_approvals`

- UUID.
- `tenant_id`
- `location_id`
- `approvable_type`
- `approvable_id`
- `action`
- `token`
- `status`
- `expires_at`
- `decided_at`
- `decided_by_user_id`
- `edited_text`
- `decision_reason`

### Webhook event to local status update

Proposed model:

`publishing_webhook_events`

- `dedupe_key`
- `event_type`
- `bundle_team_id`
- `bundle_object_id`
- `payload`
- `status`
- `received_at`
- `processed_at`
- `error_message`

## 8. Posting architecture

### Draft creation

- Use Greplio's existing suggestion/draft services as the source of truth for copy.
- Create a Greplio-side `bundle_social_posts` record only when a user chooses to publish or schedule.
- Do not create a Bundle post at AI generation time.
- Include source type such as location SEO suggestion, event post, or manually created post.

### Approval workflow

1. Draft is selected.
2. Greplio resolves the mapped Bundle team and Google Business social account.
3. Greplio creates a `publishing_approvals` row.
4. Notifications route to location alert recipients.
5. User opens the approval page.
6. User approves, edits, rejects, or schedules.
7. On approval, Greplio creates the Bundle post.
8. Greplio stores `reference_key` and `bundle_post_id`.

### Automatic workflow

1. Draft passes automatic-mode guardrails.
2. Greplio creates the Bundle post immediately or at the requested schedule.
3. Greplio stores the external reference.
4. Greplio sends success/failure notifications.
5. Any guardrail failure falls back to approval mode.

### Scheduling

- Use Bundle's `postDate` with `status: SCHEDULED` for future posts.
- Use UTC or Bundle's documented time format after OpenAPI confirmation.
- Keep a local scheduled time copy for user display.
- Do not schedule posts through a queue delay when Bundle supports native scheduling.

### Retry and error status

Local statuses:

- `draft`
- `pending_approval`
- `approved`
- `queued`
- `posting`
- `scheduled`
- `posted`
- `failed`
- `canceled`

Bundle statuses should be reconciled into local status, but the Greplio status vocabulary should remain user-facing.

Retry rules:

- Retry only transient errors.
- Do not retry invalid arguments or disconnected accounts.
- Limit retries and back off exponentially.
- Keep the same `reference_key` when safe.
- Require human confirmation for a permanent failure that affects a high-value post.

### Webhooks

- `post.published` updates local status.
- `data.status = POSTED` marks success.
- `data.status = ERROR` marks failure.
- Account disconnect events update mappings and hide or block publish actions.

### Idempotency and reference key

- Greplio creates a unique reference key per logical publish attempt.
- The reference key should be deterministic for the same draft and destination, for example `greplio-post-{uuid}`.
- Bundle documents `referenceKey` max length 128.
- Before retrying, Greplio should look up by reference key when available.

### Dashboard status

- Show `Connected`, `Reconnect needed`, `Publishing blocked`, `Scheduled`, `Posted`, or `Failed`.
- Surface Bundle's user-facing error message only after sanitization.
- Do not expose API keys, raw tokens, or internal Bundle payloads.

### Manual fallback

- Keep copy-to-clipboard and manual publish actions.
- If Bundle.social is unavailable, show the existing manual Google Business Profile instructions.

## 9. Review reply architecture

### Current AI reply draft

- `ReviewReplyDraft` remains the draft source.
- `ReviewReplyDraftService` remains responsible for status transitions.
- `ReviewReplyPublishPreparationService` continues to enforce safe-publish blockers.
- The new Bundle publisher performs the external call after local approval/readiness.

### Approval mode with magic link

1. Greplio generates or selects a draft.
2. Greplio maps the review to a Bundle Google review.
3. If no high-confidence mapping exists, do not publish.
4. Greplio creates a publishing approval.
5. Staff receives a magic link.
6. Staff approves, edits, or rejects.
7. On approval, Greplio calls `PUT /api/v1/misc/google-business/reviews/:reviewId/reply`.
8. Greplio records the updated review response and external reference.

### Automatic mode

Automatic reply requires:

- Tenant-level automatic review replies enabled.
- Location-level automatic review replies enabled when location overrides exist.
- Review rating 4 or 5.
- Review has no open risk alert.
- Review is not possibly or likely reportable.
- Brand Voice configured.
- Draft passes the quality evaluator.
- No existing owner reply.
- Connected Bundle account is healthy.

### Review mapping with DataForSEO and Bundle

Preferred order:

1. Use exact external review ID if it matches.
2. If not, match tenant + location + normalized reviewer name + rating + normalized review text hash within a narrow time window.
3. Mark the mapping confidence.
4. Require human approval unless confidence is high.
5. Never auto-reply to an unmapped review.

### Safe reply rules

- Do not publish an empty reply.
- Do not publish URLs or AI system wording that the existing quality evaluator rejects.
- Do not publish internal risk scores, provider names, or raw DataForSEO wording.
- Do not promise refunds, guarantees, private details, or unverified fixes.
- Respect forbidden phrases.

### Risk and reportability override

- Risk and reportable reviews force approval mode.
- A user with appropriate permissions may approve after reviewing risk context.
- Automatic mode cannot override this rule.

### Published reply status

- Update `ReviewReplyDraft` publish status to `published`.
- Record `external_publish_reference` with the Bundle review/reply ID.
- Record the Bundle response metadata.
- Update Greplio's displayed review published state only after a successful webhook or API response.

### Update or overwrite risk

- Google allows one owner reply per review.
- `PUT` creates or updates, so it can overwrite.
- If Greplio sees an existing owner reply, require explicit confirmation with the old and new text visible.
- Automatic mode must not overwrite existing owner replies.

### Manual fallback

- Existing manual copy/publish actions stay available.
- If Bundle mapping is unavailable, Greplio can still show the draft and manual instructions.

## 10. Staff approval and magic links

### Who receives approval notifications

- Direct location users with `receives_alerts`.
- Team members assigned to the location with `receives_alerts`.
- HQ users for high-risk reviews or failed publishing events.
- Never send to users without location access.

### Signed URL and token structure

- Use a random one-time token in `publishing_approvals`.
- Use a Laravel signed route or temporary signed URL.
- Include the approval UUID in the path.
- The token must not be the primary tenant or location ID.
- The route should require authentication and then re-verify tenant and location access.

Example:

`/dashboard/{tenant:uuid}/publishing-approvals/{approval:uuid}?expires=...&signature=...`

### Expiry

- Default 24 hours.
- Configurable, with a recommended range of 1-72 hours.
- Expired approvals become invalid and cannot be reused.

### Approve, reject, and edit flow

Approve:

- Show final content, destination, schedule, and safety context.
- Require a confirm action.

Reject:

- Capture optional reason.
- Mark approval rejected and record audit event.

Edit:

- Allow a safe text edit before approval.
- Re-run quality and length checks.
- Record old and new text hash in the audit log.

### Mobile-friendly approval page

- One-column layout.
- Large buttons.
- Full text visible with wrapping.
- No debug or provider-facing wording.

### Audit log

- Record actor, tenant, location, approval UUID, action, timestamp, IP, user agent, old state, new state, and reference key.

### Location access checks

- Approving a location-scoped item requires current tenant membership and access to that location.
- HQ users may approve only if their role explicitly permits it.

### Staff schedule behavior

- Notifications respect existing `StaffWorkingSchedule` rules.
- If a staff member is outside working hours, defer the notification or retain it for their next working window.
- In-app approval queues remain accessible independently of schedule.

## 11. Webhooks and reconciliation

### Webhook endpoint

Proposed route:

`POST /api/greplio/bundle-social/webhook`

- HTTPS required.
- Public route with signature verification.
- Do not call external APIs synchronously in the webhook controller.

### Signature verification

- Read `x-signature`.
- Verify HMAC-SHA256 using the Bundle signing secret.
- Reject unsigned or invalid requests.
- Confirm the exact canonical string from OpenAPI or Bundle SDK before production.

### Event storage

- Persist raw event payload first.
- Store a dedupe key based on event type, object ID, status, and relevant timestamps.
- Process asynchronously.

### Post status sync

- `post.published` with `POSTED` marks local post posted.
- `post.published` with `ERROR` marks local post failed.
- Store `data.error`, `data.errors`, and `data.errorsVerbose` sanitized.

### Account disconnect sync

- `social-account.updated` with disconnect action updates mapping status.
- `social-account.deleted` disables publish actions for affected locations.
- Show reconnect banner and send location alerts.

### Retry rules

- Bundle retries webhook delivery 3 times.
- Greplio must be idempotent for duplicate deliveries.
- Greplio should still run periodic reconciliation jobs because webhooks can be disabled or missed.

### Failed post or reply alerting

- Create a Greplio alert or in-app notification.
- Include location name and safe user-facing error message.
- Do not include secrets, raw tokens, or full provider payload.

## 12. DataForSEO relationship

### What stays with DataForSEO

- Initial Google review sync and historical import.
- Google Business Profile public data import and sync history.
- Local event discovery.
- DataForSEO-specific raw payload retention and diagnostics.
- Read-only provider behavior unless a future explicit migration is approved.

### What moves to Bundle.social

- Google Business post publishing.
- Google review owner reply creation/update/deletion.
- Optional Google review import when a Bundle review ID is required for publishing.
- Optional Google Business profile updates if Greplio later enables profile-write features.

### What is duplicated temporarily

- Review rows may exist in both DataForSEO/Greplio and Bundle import history.
- Review text, reviewer name, rating, and owner reply may overlap.
- This duplication is useful for reconciliation but must not cause duplicate replies.

### Reconciliation strategy

1. Keep DataForSEO as the existing canonical Greplio review source.
2. Start a Bundle review import only for connected locations that need publishing.
3. Map Greplio reviews to Bundle reviews.
4. Mark mapping confidence.
5. Prefer exact external ID matches.
6. Use text-hash/rating/time fallback only for human approval.
7. Re-run reconciliation after DataForSEO sync or Bundle import completion.

### Risk if IDs do not match

- Greplio may publish a reply to the wrong review.
- Greplio may duplicate or overwrite an existing owner reply.
- Mitigation: never publish when mapping confidence is below the required threshold.

## 13. New configuration and settings

### Tenant publishing mode

- `disabled`
- `approval`
- `automatic_posts`
- `automatic_posts_and_replies`

Recommended independent settings:

- `bundle_social.posting_mode`
- `bundle_social.review_reply_mode`

### Location publishing mode

- `inherit_tenant`
- `disabled`
- `approval`
- `automatic`

### Review reply mode

- `disabled`
- `approval`
- `automatic`

### Allowed platforms

- Start with `GOOGLE_BUSINESS` only.
- Add Facebook and Instagram later after compliance review.

### Default approval recipients

- Use existing location alert recipients.
- Allow a tenant-level fallback owner/admin.

### Auto-reply star threshold

- Default: 4-star minimum.
- Configurable only for automatic mode.
- 1/2/3-star remains approval-only.

### Forbidden review categories

- Risk alerts.
- Possibly/likely reportable reviews.
- Reviews with existing owner replies.
- Reviews with missing brand voice.

### Quiet hours and staff schedule

- Use existing `StaffWorkingSchedule`.
- Approval notifications respect schedules.
- Automatic posting can use location timezone and configured posting windows if added later.

### Bundle API settings

- Store API key and signing secret as encrypted or environment-backed secrets.
- Store organization ID, default redirect URL, webhook secret reference, and reconnect grace window.
- Never expose raw values in UI, logs, or reports.

## 14. New database design proposal

This section proposes migrations only. No migrations are created in this documentation task.

### bundle_social_teams

Purpose:

- Link a Greplio tenant to a Bundle team.

Key columns:

- `id`
- `tenant_id`
- `bundle_team_id`
- `bundle_organization_id`
- `name`
- `status`
- `last_synced_at`
- `metadata`
- timestamps

Indexes:

- unique `bundle_team_id`
- index `tenant_id`
- index `status`

Scoping:

- Tenant-owned.

Status:

- `active`, `disabled`, `needs_attention`

Retention/security:

- No API keys or tokens in this table.

### bundle_social_accounts

Purpose:

- Store a connected Bundle social account.

Key columns:

- `id`
- `tenant_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `platform`
- `external_id`
- `selected_channel_id`
- `display_name`
- `status`
- `reconnect_deadline_at`
- `metadata`
- timestamps

Indexes:

- unique `bundle_social_account_id`
- index `tenant_id + platform`
- index `bundle_team_id`

Scoping:

- Tenant-owned.

Status:

- `connected`, `reconnect_required`, `disconnected`, `scheduled_for_deletion`

Retention/security:

- Never store access tokens, refresh tokens, or secrets.

### bundle_social_location_mappings

Purpose:

- Map Greplio locations to Bundle team/social account/channel location.

Key columns:

- `id`
- `tenant_id`
- `location_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `external_location_id`
- `external_channel_id`
- `mapping_status`
- `confidence`
- `verified_at`
- `metadata`
- timestamps

Indexes:

- unique `location_id + bundle_social_account_id`
- index `tenant_id`
- index `bundle_team_id`

Scoping:

- Tenant and location.

Status:

- `pending`, `mapped`, `unmapped`, `needs_review`, `archived`

Retention/security:

- Keep only public provider identifiers.

### bundle_social_posts

Purpose:

- Track Greplio post publish attempts and Bundle status.

Key columns:

- `id`
- `tenant_id`
- `location_id`
- `source_type`
- `source_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `bundle_post_id`
- `reference_key`
- `status`
- `approval_mode`
- `scheduled_at`
- `published_at`
- `error_code`
- `error_message`
- `retry_count`
- `payload_snapshot`
- timestamps

Indexes:

- unique `reference_key`
- index `tenant_id + status`
- index `location_id + status`
- index `bundle_post_id`

Scoping:

- Tenant and location.

Status:

- `draft`, `pending_approval`, `approved`, `queued`, `scheduled`, `posting`, `posted`, `failed`, `canceled`

Retention/security:

- Store sanitized payload snapshots only.

### bundle_social_review_mappings

Purpose:

- Map Greplio reviews to Bundle imported Google reviews.

Key columns:

- `id`
- `tenant_id`
- `location_id`
- `review_id`
- `bundle_team_id`
- `bundle_social_account_id`
- `bundle_review_id`
- `external_review_id`
- `mapping_status`
- `mapping_confidence`
- `verified_at`
- `metadata`
- timestamps

Indexes:

- unique `review_id + bundle_social_account_id`
- index `bundle_review_id`
- index `tenant_id + mapping_status`

Scoping:

- Tenant, location, and review.

Status:

- `unmapped`, `pending`, `high_confidence`, `needs_review`, `archived`

Retention/security:

- Do not store reviewer profile photo unless explicitly needed and approved.

### publishing_approvals

Purpose:

- Store a single post or reply approval action and magic-link token.

Key columns:

- `id` UUID
- `tenant_id`
- `location_id`
- `user_id`
- `approvable_type`
- `approvable_id`
- `action`
- `token`
- `status`
- `expires_at`
- `decided_at`
- `decided_by_user_id`
- `edited_text`
- `decision_reason`
- `metadata`
- timestamps

Indexes:

- unique `token`
- index `tenant_id + status`
- index `location_id + status`

Scoping:

- Tenant and location.

Status:

- `pending`, `approved`, `rejected`, `expired`, `revoked`

Retention/security:

- Hash the token at rest if possible.

### publishing_webhook_events

Purpose:

- Store raw and processed Bundle webhook events.

Key columns:

- `id`
- `dedupe_key`
- `event_type`
- `bundle_team_id`
- `bundle_object_id`
- `payload`
- `status`
- `received_at`
- `processed_at`
- `error_message`
- timestamps

Indexes:

- unique `dedupe_key`
- index `bundle_team_id`
- index `status`

Scoping:

- Team-derived tenant scope after payload resolution.

Status:

- `received`, `processing`, `processed`, `failed`

Retention/security:

- Do not log signatures or secrets.

### publishing_audit_logs

Purpose:

- Store a complete human and system action trail.

Key columns:

- `id`
- `tenant_id`
- `actor_type`
- `actor_id`
- `event`
- `target_type`
- `target_id`
- `old_state`
- `new_state`
- `ip_address`
- `user_agent`
- `metadata`
- timestamps

Indexes:

- index `tenant_id + created_at`
- index `target_type + target_id`

Scoping:

- Tenant-owned audit trail.

Status:

- Immutable after create.

Retention/security:

- No secrets.

## 15. Service and job design

### BundleSocialClient

Responsibilities:

- Authenticate with `x-api-key`.
- Wrap Bundle endpoints.
- Normalize responses.
- Throw typed exceptions.
- Never expose credentials.

### BundleSocialTeamService

Responsibilities:

- Get or create a Bundle team for a Greplio tenant.
- Look up teams.
- Sync team metadata.
- Handle idempotency.

### BundleSocialConnectionService

Responsibilities:

- Create hosted portal links.
- Handle redirect/callback refresh.
- Fetch connected social accounts.
- Map Bundle account/channel to Greplio location.
- Mark disconnect states.

### BundleSocialPostPublisher

Responsibilities:

- Validate local post.
- Resolve team and social account.
- Build Bundle payload.
- Call Bundle post create or schedule.
- Store external post ID and reference key.

### BundleSocialReviewReplyPublisher

Responsibilities:

- Resolve review mapping.
- Validate reply.
- Call Bundle review reply endpoint.
- Update local review and draft status.

### PublishingApprovalService

Responsibilities:

- Create approval records.
- Create magic links.
- Route notifications.
- Approve, reject, edit, expire, and revoke.
- Enforce tenant and location access.

### PublishingWebhookController

Responsibilities:

- Verify signature.
- Persist event.
- Return fast 200.
- Dispatch processing job.

### PublishingStatusReconciler

Responsibilities:

- Poll Bundle for posts and accounts.
- Reconcile missing webhook events.
- Detect stale statuses.
- Mark disconnected accounts.

### Jobs

Proposed jobs:

- `PublishBundleSocialPostJob`
- `PublishBundleSocialReplyJob`
- `RefreshBundleSocialAccountsJob`
- `ReconcileBundleSocialPostsJob`
- `ReconcileBundleSocialReviewsJob`
- `ProcessBundleSocialWebhookJob`
- `SendPublishingApprovalNotificationsJob`
- `ExpirePublishingApprovalsJob`

### Commands

Proposed commands:

- `greplio:bundle-social:sync-teams`
- `greplio:bundle-social:refresh-accounts`
- `greplio:bundle-social:reconcile-posts`
- `greplio:bundle-social:reconcile-reviews`
- `greplio:bundle-social:audit`

## 16. UI design

### Setup Greplio publishing step

- Add a "Connect publishing" step.
- Show a clear subtitle and "How it works?" help.
- Link to the Bundle hosted portal.
- Do not expose Bundle API credentials or DataForSEO wording.

### Connected Accounts page or section

- List connected Google Business accounts.
- Show selected location/channel.
- Show reconnect deadline.
- Provide Connect, Refresh, Disconnect, and Manage actions.

### Location publishing readiness

- Show on the location view page.
- States:
  - Not connected
  - Connected but not mapped
  - Mapped
  - Reconnect needed
  - Publishing blocked

### Post approval queue

- Filament list page with filters for status, location, platform, and scheduled date.
- One-column edit modal for content.
- Approve, Reject, Edit, Schedule, and Manual fallback actions.

### Review reply approval queue

- Reuse the existing review reply draft table or add a publishing status filter.
- Show review text, risk, reportability, draft reply, and existing owner reply.
- Approve, Reject, Edit, and Manual fallback actions.

### Magic-link approval page

- Mobile-first single-column page.
- Shows only the relevant item.
- Requires login if the user is not already authenticated.
- Re-checks tenant and location access.

### Publishing status badges

- Connected
- Reconnect needed
- Scheduled
- Posting
- Posted
- Failed
- Approval required

### Error and reconnect banners

- Display on dashboard, location, connected accounts, and approval queues.
- Use safe user-facing Bundle error messages.
- Link to reconnect when appropriate.

## 17. Testing strategy

### Connection setup

- Team is created idempotently.
- Hosted portal link includes correct team and redirect.
- Account webhook updates local account state.
- Redirect alone does not mark readiness.

### Mapping

- Google Business channel maps to the correct location.
- Wrong tenant or location mapping is rejected.
- Low-confidence mapping cannot publish.

### Approval mode

- Approval is required before any publish call.
- Rejected approval does not call Bundle.
- Edited approval re-runs safety checks.
- Expired approval cannot publish.

### Automatic mode

- Eligible post can publish.
- Ineligible post falls back to approval.
- Ineligible review reply never auto-publishes.

### Review reply guardrails

- Empty reply is blocked.
- Existing owner reply requires confirmation.
- 1/2/3-star reply requires approval.
- Risk review requires approval.
- Reportable review requires approval.

### Staff and location scoping

- User without location access cannot approve.
- Tenant B user cannot act on Tenant A approval.
- Notification routing respects location assignments.

### Tenant isolation

- Bundle team IDs are tenant-scoped in all queries.
- Webhook team ID cannot update another tenant.

### Magic link expiry

- Expired token is rejected.
- Reused token is rejected.
- Tampered signature is rejected.

### Idempotency

- Same webhook event processed once.
- Same reference key cannot create duplicate external post.
- Reconcile job does not duplicate posted state.

### Webhook handling

- Invalid signature rejected.
- Valid event persisted before processing.
- 200 returned quickly.
- Duplicate event deduplicated.

### No external APIs in tests

- Use a fake `BundleSocialClient`.
- Use `Http::fake()` for Laravel HTTP if testing the HTTP wrapper.
- Never call real Bundle.social or Google APIs.

### No real emails in tests

- Use `Mail::fake()` or `Notification::fake()`.
- No real email delivery.

## 18. Rollout phases

### Phase A: Discovery and spec only

- Confirm exact Bundle OpenAPI shapes.
- Confirm team-per-location or multi-account behavior.
- Confirm review ID reconciliation.
- Confirm webhook signing.
- Confirm cost and limits.

### Phase B: Bundle team/account connection, no publishing

- Add mappings and connection UI.
- Add fake client and tests.
- No publish/reply calls.

### Phase C: Posting approval mode with mocked API

- Implement local approval queue.
- Fake Bundle publisher.
- No production publishing.

### Phase D: Real DEV-only posting test with explicit user confirmation

- Use a real connected DEV Google Business location.
- Explicit user confirmation before each publish.
- Audit and rollback/delete plan.

### Phase E: Review reply approval mode with mocked API

- Implement mapping and approval flow.
- Fake reply publisher.

### Phase F: Real DEV-only review reply test with explicit user confirmation

- Use a real DEV Google Business review.
- Explicit user confirmation before reply.
- Confirm update/overwrite behavior.

### Phase G: Automatic mode with guardrails

- Enable only after approval mode is stable.
- Start with 4/5-star non-risk reviews.
- Add kill switch and observability.

### Phase H: Production rollout checklist

- HTTPS webhook endpoint.
- Webhook signing secret rotation plan.
- Rate limit monitoring.
- Reconnect alerting.
- Audit log retention.
- Support runbook.
- Customer-facing safety copy.
- Rollback plan.

## 19. Open questions

To confirm before coding:

- Does one Bundle team support multiple `GOOGLE_BUSINESS` social accounts?
- Is one team per tenant or one team per location the correct long-term model?
- What is the exact Google Business location/channel selection payload?
- What is the exact review reply payload and response?
- Does Bundle return the same external review ID as DataForSEO?
- Can Bundle import all reviews needed for a location, including older reviews?
- Is the webhook signing canonical string documented in OpenAPI or SDK?
- Does the reply endpoint emit a webhook event?
- What are the exact retry endpoints and semantics?
- Are there platform, team, or organization soft limits not shown in the rate-limit docs?
- What is the cost impact for high-volume tenants?
- What is the approved production automatic-mode policy?
- Which profile fields are safe for future Bundle-based profile updates?
- How should Greplio handle a Bundle team deletion or social account copy?

## 20. Recommended first implementation step

Do not start with posting or reply publishing.

The safest first coding step after this plan is:

- Add a `BundleSocialClient` contract and a `FakeBundleSocialClient`.
- Add `bundle_social_teams` and `bundle_social_location_mappings` only after OpenAPI questions are confirmed.
- Implement read-only team and connected-account synchronization behind a feature flag.
- Add tests proving tenant scoping, mapping validation, and no external calls.
- Do not enable any publish action until Phase C.

This establishes the integration shell without changing Greplio's existing no-auto-publish behavior.
