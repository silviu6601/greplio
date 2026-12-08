# Greplio — Current-State Assessment (STEP 00)

Date: 2026-12-08 · Branch `refactor/ai-gbp-manager` · HEAD `d8c4ec82`

This is an evidence-based investigation, not another implementation version. No
product code was changed during this step.

## 1. Executive summary

Greplio is a heavily customized SaaSykit Tenancy fork (Laravel 13.44.1, PHP 8.5.4,
Filament 5, Livewire 4, Tailwind 4, Horizon 5). Two generations of code exist in
the tree's history:

- The current active implementation (this branch) is a clean, deliberately small
  foundation plus the public/connected Growth Audit product (V1 through V14).
- A much larger legacy implementation (review sync/replies, DataForSEO review
  provider, location SEO, content manager, notifications, agency tooling) exists
  only in Git history and a preserved backup, not in the active tree. Its `.env`
  keys still litter the environment files even though no code references them.

The product that actually works today is the free, no-login Google Business
Profile Growth Audit. It is genuinely functional: real Google Places autocomplete,
bounded DataForSEO research with budget accounting, progressive Livewire progress,
a two-column premium HTML report, and a matching PDF, verified at 320/390/768/1440
with zero horizontal overflow. The connected (Google-authorized) variant uses
bundle.social OAuth and works as far as a human Google consent can be tested
without the owner's account.

The paid "done-for-you AI Manager" that is the original product vision is only
foundationally implemented. Its building blocks exist in code with passing tests
(locations, access levels, onboarding, Admin AI Brain, profile audit/optimization,
profile guard, business manager), but the live DEV database holds zero locations,
zero subscriptions, zero plans, and the Stripe test keys plus a $99 plan are
absent. It has therefore never been exercised as a real connected, paying
customer flow in the current environment.

The single most important intelligence-quality finding: the Admin AI Brain is
real and well-architected, but in production Growth Audit runs it has almost
always fallen back to deterministic behaviour. Keyword discovery recorded
`empty_response` for every captured run; prepared work recorded
`deterministic_structural_review`. The readiness score exists for only 5 of 205
completed reports (methodology v3); the other 200 have no score.

## 2. What is fully implemented

- Public Growth Audit journey (search -> select -> generate -> HTML + PDF).
- Local Visibility measurement and geographic heatmap.
- Competitor comparison and country-scoped search demand.
- Prepared work generation with category-aware phrasing and owner-confirmation
  separation from publishable content.
- Signed, expiring, noindex share links and PDF download.
- Connected Growth Audit via bundle.social OAuth with state verification and
  session-bound Livewire actions.
- Admin AI Brain registry/lifecycle (17 features, 59 active prompts).
- SaaSykit foundation (auth, tenancy, teams, billing scaffolding, Filament panels).
- Location access levels and multi-location isolation (tested, no live rows).

## 3. What is partially implemented

- Paid AI Manager onboarding (code + tests; no live locations).
- Profile optimization / comprehensive audit engine (code + tests; read-only,
  no live profile data).
- Profile Guard (code + tests; no live scans).
- Business AI Manager (code + tests; no live assessments).
- Prepared work intelligence (adaptive prompt registered; production runs fall
  back to deterministic review).

## 4. What exists but is unverified

- Stripe checkout (test keys empty, no $99 plan/product/price in DB).
- Live connected Google-consent journey as a customer flow (human OAuth gate).
- Actual provider execution of profile changes (intentionally read-only; no
  authorized write has ever been exercised).
- Visual acceptance of screens (Codex/DeepSeek cannot interpret images; pending
  independent ChatGPT review).

## 5. What is missing

- Customer-editable keyword selection and geographic audit area (only displayed).
- AI visibility observations (Google-first scope; intentionally excluded for now).
- SMS/email/CRM review-request integrations (deferred by product decision).
- Ongoing paid-management surface: review monitoring/replies, monthly keyword
  research, rank tracking, competitor monitoring, reporting, notifications.
- Facebook or other social platforms (explicitly out of scope).

## 6. What is duplicated or obsolete

- Legacy `.env` / `.env.example` keys (90 `GREPLIO_*` keys in `.env`, 48 in
  `.env.example`) reference removed subsystems: location SEO, content manager,
  review reply engine, risk triage, review sync, ntfy, customer issues,
  reportability, auto review-reply runs. No code in `app/`, `config/`, `routes/`
  or `database/` references these keys. They are stale configuration surface.
- `app/Constants/` contains two generations of order/status/subscription
  constants (`OrderStatus` vs `OrderStatusConstants`, `SubscriptionStatus` vs
  `SubscriptionConstants`, `InvoiceStatus`) from SaaSykit lineage — candidates
  for consolidation.
- Two OAuth connection layers exist conceptually: the customer dashboard
  onboarding (Location/LocationOnboarding) and the free-audit connection
  (FreeAuditConnection). They share `GoogleBusinessConnectionService` /
  `BundleSocialClient` but are otherwise separate flows — acceptable separation
  but worth documenting as duplicated provider entry points.

## 7. Critical defects (P0)

None confirmed in the active flows. No evidence of unauthorized writes,
publication, or customer messaging. The read-only execution posture held.

## 8. Security risks (see SECURITY-REVIEW.md)

- P1: Payment webhooks (Stripe/Paddle/LemonSqueezy/Creem/Polar) are exposed with
  no signature verification in the route layer (handlers verify internally, but
  the surface is broad and untested with real keys).
- P1: Free-audit Google OAuth state is stored in session; reuse/CSRF on the
  callback is mitigated by one-time state consumption and session binding, but the
  flow depends on session fixation hardening (session regeneration occurs on the
  access-code path only).
- P2: Public report tokens are opaque and hashed at rest, but there is no
  per-report rate limit on `show` beyond the global `throttle:60,1`; token
  revocation exists but is not exposed in admin UI.
- P2: Legacy `.env` secrets (many unused) enlarge the secret surface; unused keys
  should be removed.

## 9. Intelligence quality concerns

- Adaptive keyword discovery has never produced a successful AI result in a
  recorded production report (5/5 recorded `fallback` / `empty_response`).
- Prepared work passes a deterministic structural review, not a semantic AI
  evaluation, in production runs.
- Readiness score is not backfilled: 200/205 completed reports have no score.
- Some businesses are mis-categorized (e.g. Roto-Rooter recorded as
  "Manufacturer" instead of a plumbing/HVAC category), indicating the provider
  primary category is accepted without business-type correction.
- Opportunities can be empty (`[]`) even for completed reports.

## 10. Customer experience concerns

- The report is polished and mobile-first with zero overflow at all tested
  viewports, but the activation path dead-ends at `plan.start` because no $99
  plan and no Stripe test keys exist in DEV.
- Keyword and geographic-area recommendations are shown but not editable, which
  falls short of the Paige parity the product targets.
- Visual acceptance is not yet independently confirmed.

## 11. Commercial readiness

Not commercially ready. The acquisition funnel (public/connected audit) is
strong and nearly complete; the conversion and retention funnel (paid manager)
is foundation-only and has no configured plan, payment keys, or live customer.

## 12. Remaining external dependencies

- Owner Google authorization (always last; not requested in this investigation).
- Stripe test keys and a $99 plan/product/price in DEV.
- Confirmed provider data-use rights for public redistribution (currently
  `rights_confirmed=false`, `public_enabled=false`, budgets 0).

## 13. Recommended implementation sequence

See IMPLEMENTATION-ROADMAP.md. Summary:

1. P1: Close intelligence gaps — make keyword discovery and prepared work produce
   real, grounded AI output with a verified fallback; backfill readiness scores.
2. P1: Complete conversion — configure $99 plan + Stripe test checkout and
   exercise the authenticated activation path.
3. P1: Expose customer-editable keywords and geographic area (Paige parity).
4. P2: Exercise the paid manager (onboarding -> profile optimization approval)
   with a connected test location and verify the read-only approval flow.
5. P2: Remove obsolete `.env` keys and consolidate duplicate constants.
6. P3: Independent ChatGPT visual acceptance of the full journey.

Priorities: P0 = security/auth/data-integrity/fully broken critical flow;
P1 = essential product functionality; P2 = quality/usability; P3 = optional.
