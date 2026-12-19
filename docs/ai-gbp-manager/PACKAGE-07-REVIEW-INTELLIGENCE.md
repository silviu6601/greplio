# Package 07 — Review Intelligence and Reputation Manager

Date: 2026-12-19
Branch: `refactor/ai-gbp-manager`
Environment: DEV

## Scope

Package 07 adds the first authorized Review Intelligence and Reputation
Manager while correcting the critical Package 06 content-integration gaps. It
keeps every externally visible mutation disabled unless an authorized
destination is explicitly enabled.

## Critical Package 06 corrections

- `ContentManagerService::topics` now uses `GrowthOpportunityEngine`
  authoritative opportunity type constants instead of literal strings. The
  incorrect `unmeasured_offering` literal was replaced with
  `TYPE_UNMEASURED_OFFERING` (`measurement_needed`).
- Content eligibility is now separated from opportunity lifecycle state. A
  detected commercial opportunity for a verified service can reach content
  planning; an unconfirmed service must be `confirmed`, and an owner-declined
  service is always suppressed.
- Descriptive post text and provider-native call-to-action buttons are modeled
  separately. `cta_type` and `cta_url` were added to `business_content_items`;
  descriptive `call_to_action` text is no longer incorrectly rejected at 50
  characters. Native buttons are validated against the bundle.social enum.
- Approval hashes now cover the full publication-relevant payload (draft,
  title, summary, body, CTA, destination and media request). Editing bumps the
  proposal version and invalidates approval; scheduling re-validates the hash.
- Article validation now checks factual policy claims and instruction-like
  text, not only a minimum character count.

## Provider investigation

Current official bundle.social documentation describes Google Business Profile
post creation and review management:

- `https://info.bundle.social/api-reference/platforms/google-business`
- `https://info.bundle.social/api-reference/platforms/google-business-reviews`
- `https://info.bundle.social/api-reference/client/post/create-post`

`BundleSocialClient` now exposes:

- `createPost` with `topicType` `STANDARD`, `EVENT`, `OFFER`, `ALERT`.
- `startGoogleReviewsImport`, `getGoogleReviewsImportStatus` and
  `listGoogleReviews`.
- `updateGoogleReviewReply` and `deleteGoogleReviewReply`.

Adapter support is documented and implemented. Real external posts and reply
submissions remain disabled and unverified until an explicitly authorized
test or customer destination is provided.

## Review ingestion

- `BusinessReview` persists stable provider identities, review content and
  owner replies in a tenant- and location-scoped table.
- `BusinessReviewImport` tracks the asynchronous bundle.social import status.
- `ReviewIngestionService` supports upsert-by-external-review-id, repeated
  synchronization, rating-only reviews, existing owner replies, edited reviews
  and provider-deleted records. A missing row is never treated as deletion.
- `reviews:sync-pending-imports` polls unfinished imports and is scheduled
  hourly with `withoutOverlapping()` and `onOneServer()`. Automatic sync is
  off by default (`REVIEW_MANAGER_AUTO_SYNC_ENABLED=false`).

## Review and reputation intelligence

- `SensitiveReviewGuard` deterministically flags serious allegations, private
  data, medical information, refund demands, employee allegations and prompt
  injection before a reply draft reaches the owner.
- `ReviewReplyService` drafts, edits, approves, rejects, defers and prepares
  authorized reply submission through the centralized AI Brain. Approval is
  bound to an exact reply hash, and editing invalidates prior approval.
- `ReviewCenterService` keeps the owner view intentionally simple: imported,
  unanswered, awaiting-approval and attention-required counts plus an ordered
  inbox.
- `ReviewThemeService` now reads its theme-extraction instructions from the
  centralized AI Brain `reputation` feature instead of a hardcoded constant.
  Counts, distinct review identities and excerpts remain deterministic.
- `ReviewContentService` turns anonymized review themes into educational
  content topics without exposing reviewers or promoting unconfirmed services.

## AI Brain operations

- Feature: `review_replies`
  - `review_reply_generation` — managed reply prompt, now version 2 with the
    full safety and tone guidance centralized.
- Feature: `reputation`
  - `review_theme_extraction` — managed theme and recommendation prompt.
  - `reputation_summary` — managed first-person owner summary prompt.

Changing an active managed prompt or model changes the actual outgoing
request. Deterministic identity, counts, approval hashes, permissions and
external execution checks remain in code.

## Customer experience

`App\Filament\Dashboard\Pages\ReviewCenter` is the authenticated Review Center
at `locations/{location}/reviews`. It shows the overview, synchronized
reviews, existing owner replies, prepared replies, sensitivity flags and
review-driven content topics. Publishing actions are preview-only by default.

## Validation

New targeted coverage includes opportunity/content integration, descriptive
CTA handling, article policy validation, review ingestion deduplication,
owner-reply preservation, sensitive classification, prompt injection,
approval hashing, edit invalidation, duplicate submission prevention, managed
AI reply drafting and the authenticated Review Center page.

External publication and reply submission remain unverified until an
authorized destination is connected.
