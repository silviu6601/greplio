# Greplio marketing automation (platform-owned)

Internal AI marketing system that promotes **Greplio itself**. It is not a
customer-facing tenant feature and it never uses customer tenant data.

## Architecture

| Layer | Owner | Notes |
| --- | --- | --- |
| Content intent (topic, pillar, approval, schedule) | Greplio | `marketing_posts` |
| AI text generation | Greplio `GreplioAiRouter` | tasks `marketing_*`, same providers as the product |
| Claim safety / fact grounding | Greplio | deterministic validator, runs before everything |
| Brand rules and pillars | Greplio | `marketing_settings`, `marketing_content_pillars` |
| Local audit trail | Greplio | `marketing_generation_runs`, `marketing_publish_events` |
| Social OAuth + tokens | bundle.social | Greplio stores only metadata/remote ids |
| Remote scheduling and publishing | bundle.social | `MarketingBundleSocialService` |
| Remote publish status | bundle.social (webhooks) | `POST /webhooks/bundle-social` |
| Blog articles | existing SaaSykit `BlogPost` | no parallel marketing blog table |

Everything is global/platform-owned. There is deliberately no `tenant_id` on
any marketing table.

## Admin location

Super-admin panel only (`/admin`, restricted by `User::canAccessPanel`):

| Page | Route |
| --- | --- |
| Overview | `/admin/marketing/overview` |
| Social posts | `/admin/marketing-posts` |
| Content calendar | `/admin/marketing/content-calendar` |
| Social accounts | `/admin/marketing/social-accounts` |
| Blog automation | `/admin/marketing/blog-automation` |
| Settings | `/admin/marketing/settings` |
| Content pillars / Approved facts / Claim safety | `/admin/marketing-content-pillars`, `/admin/marketing-product-facts`, `/admin/marketing-forbidden-claims` |

Normal business owners and tenant admins cannot see or reach any of these
pages; authorization is enforced server-side by the panel plus `canAccess()`.

## Environment variables

All are listed in `.env.example`. Notes:

* `BUNDLE_SOCIAL_API_KEY`, `BUNDLE_SOCIAL_BASE_URL` — existing Greplio bundle.social configuration.
* `BUNDLE_SOCIAL_TEAM_ID` — the bundle.social **team that owns Greplio's own accounts** (see below).
* `BUNDLE_SOCIAL_WEBHOOK_SECRET` — signing secret for the organization-level webhook (falls back to `BUNDLE_SOCIAL_WEBHOOK_SIGNING_SECRET`).
* `GREPLIO_MARKETING_TEXT_PROVIDER` / `..._MODEL` — blank inherits the shared AI manager provider/model. No model name is hardcoded in domain code.
* `GREPLIO_MARKETING_TEXT_FALLBACK_PROVIDER` / `..._MODEL` — optional marketing-only fallback; blank means a provider failure fails visibly.
* `GREPLIO_MARKETING_IMAGE_*` — image model overrides; the OpenAI account/endpoint is the existing Greplio image configuration (`services.greplio.openai_*`).
* `GREPLIO_MARKETING_TIMEZONE` — scheduling/display timezone (timestamps are stored in UTC).
* `GREPLIO_MARKETING_DAILY_*_LIMIT` — daily safety ceilings.

Secrets stay in `.env`. No marketing table, log line or UI surface stores or
prints an API key, webhook secret or authorization header.

## GreplioAiRouter usage

Marketing adds one bounded task family to the existing router
(`App\Constants\GreplioAiTask`):

`marketing_social`, `marketing_blog`, `marketing_rewrite`,
`marketing_topic_generation`, `marketing_claim_validation`.

`MarketingAiGateway` is the only entry point. It resolves provider/model from
`services.greplio.marketing.text.*`, applies the optional fallback, and records
one `marketing_generation_runs` row per attempt (provider, model, usage,
latency, truthful failure category).

Structured output reuses the shared provider contract: native `json_schema`
where the provider supports it (OpenAI), `json_object` plus schema
instructions and local validation where it does not (DeepSeek), including the
single-envelope unwrapping normalisation.

## Claim safety and fact grounding

Hard rules (see `MarketingClaimValidator`) reject guarantee language, invented
statistics, revenue/savings outcomes, fabricated testimonials, review-gating,
incentivised reviews, "auto-posted" replies and platform claims Greplio does
not support (Facebook/Instagram/TikTok/YouTube/Snapchat customer connections).
Negation-aware matching means copy that explicitly refuses a claim
("Greplio does not guarantee rankings") is allowed.

Approved product facts are seeded only for capabilities verified in the
repository and are editable at *Marketing → Settings → Approved facts*.

## bundle.social setup

1. In the bundle.social dashboard create/choose the team that will own
   Greplio's own accounts and set `BUNDLE_SOCIAL_TEAM_ID` to that team id.
2. Connect LinkedIn / Facebook / Instagram / X from *Marketing → Social
   accounts* (hosted connect flow — bundle.social owns the OAuth UI and tokens).
3. Register the organization-level webhook URL `https://<host>/webhooks/bundle-social`
   and put its signing secret in `BUNDLE_SOCIAL_WEBHOOK_SECRET`.
   Deliveries are verified with `x-signature` (HMAC-SHA256 over the raw body).
4. Set `BUNDLE_SOCIAL_API_KEY`.

Only platforms with a connected, publishing-enabled account in that team can
ever be a publish target.

## Publishing, retry and cancellation

* Remote posts are created with `teamId`, `title`, `status`, UTC `postDate`,
  `socialAccountTypes`, per-platform `data`, and the stable
  `referenceKey` = `greplio-marketing:<marketing-post-uuid>`.
* A create that times out is reconciled by `referenceKey` before any retry, so
  a slow request can never produce a duplicate public post.
* Webhooks are primary; "Sync remote state" (API lookup) is the recovery path.
* Failed publishing shows the reason + platform and offers *Retry failed
  publish* (bundle.social retry endpoint). AI copy is never regenerated just
  because remote publishing failed.
* Cancelling a scheduled post cancels it remotely first. Published posts are
  never deleted from the platform.
* Publication respects the existing global external-write gate
  (`GREPLIO_EXTERNAL_WRITES_ENABLED`). With the gate closed, submissions are
  marked *Needs attention* with a clear reason instead of silently failing.

## Automation

`MarketingAutomationPlanner` is the single planner. `greplio:marketing:plan`
runs hourly, does only a due check, and dispatches jobs for Horizon. Two
scheduler runs can never produce two posts for the same slot (per-slot cache
locks plus a slot-occupancy check).

Social: choose the next enabled pillar (rotation), inspect recent topics,
generate, validate facts and claims, check anti-repetition, generate
platform-native variants, generate an image when enabled, upload media, then
save a draft or submit a scheduled bundle.social post depending on approval
mode.

Blog: generate a durable article into the existing `BlogPost` model, validate
facts/claims, optionally generate a cover image, publish per approval mode,
and create at most one social promotion per article when *Generate social
promotion* is on.

Approval modes:

* **Draft for review** (recommended): everything lands as a draft, a human
  reviews/edits and schedules or publishes.
* **Auto schedule/publish**: the planner does the whole flow without manual
  approval, still constrained by claim validation and cost ceilings.

*Pause automation* stops new autonomous work for both social and blog.
Already-scheduled remote posts stay scheduled.

## Analytics

`SyncMarketingAnalyticsJob` refreshes a bounded set of recent published posts
(24h / 3d / 7d / 30d windows) and stores per-platform snapshots. Unlike
metrics are never merged into misleading comparisons.

## Cost guards

Daily ceilings are enforced before any provider call: social generations,
blog generations and image generations (`GREPLIO_MARKETING_DAILY_*_LIMIT`).
`greplio:marketing:doctor` prints current usage against each ceiling.

## Operations commands

```bash
php artisan greplio:marketing:doctor          # readiness, no secrets printed
php artisan greplio:marketing:plan            # due check (dispatches jobs)
php artisan greplio:marketing:generate-social --pillar=review_intelligence
php artisan greplio:marketing:generate-blog --publish
php artisan greplio:marketing:sync-social
php artisan greplio:marketing:sync-analytics
php artisan greplio:marketing:test-post --draft   # explicit, non-public smoke test
```

Scheduler entries (in `routes/console.php`): `marketing:plan` hourly,
`marketing:sync-analytics` daily, `marketing:sync-social` every six hours.

## Customer data boundary

Marketing generation inputs are only: approved product facts, content pillars,
Greplio feature descriptions, admin-entered ideas, public Greplio blog content
and explicitly labelled illustrative scenarios. Customer reviews, customer
names/emails, private Customer Issues, tenant reports, private locations and
customer performance data are never used as marketing source material.

## Go autonomous

1. Configure/verify Greplio AI providers (`greplio:marketing:doctor`).
2. Configure bundle.social (API key, team, webhook secret).
3. Connect Greplio's social channels (*Marketing → Social accounts*).
4. Review Greplio approved facts and forbidden claims.
5. Generate several Draft posts; edit and regenerate as needed.
6. Tune brand, tone, pillars and cadence in *Marketing → Settings*.
7. Validate claims and platform variants on real drafts.
8. Enable **Social auto schedule/publish** when the output is consistently good.
9. Enable **Blog auto publish** if wanted (with blog → social promotion).

Do not enable autonomous public publishing until the drafts have been reviewed
by a human.
