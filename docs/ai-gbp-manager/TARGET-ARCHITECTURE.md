# Target Architecture

Date: 2026-12-01. Target architecture; the Central Admin AI Brain foundation is
implemented in `PHASE-3-AI-BRAIN.md`. Business AI Manager execution remains
future work.

## Shape

- Done-for-you Google Business Profile manager; $99/location/month.
- Mobile-first, KISS, minimal customer input, maximum practical automation.
- Two complementary intelligence layers sharing one infrastructure.

## Tenancy and access

- Reuse SaaSykit Tenant, membership, permissions, plus `Location` and
  `LocationUserAssignment` where verified.
- One tenant owns many locations; many-to-many user/location assignments.
- Membership required before assignment; authorization checks both tenant and
  location (APIs, jobs, files, reports, action links, provider mappings).
- Roles: owner/all-location admin, location manager, limited staff. Platform admin
  is separate.
- Billing per active subscribed location (not per manager), subject to verification.

## Business AI Manager (per-business, per-location)

- Location identity/connection, facts with provenance, manager plan, typed action
  lifecycle (proposed -> awaiting approval -> authorized -> executing -> verified
  -> failed), scheduler, audit log.
- Decides WHAT to do for a specific business; deterministic code enforces
  permissions and executes writes.

## Central Admin AI Brain (shared, how-to-do-it)

- Feature registry: one intelligence module per customer-facing feature
  (Review Reply, GBP SEO, Local Search, Competitor, Content, Visual,
  Review Growth, Reputation, Policy, Reporting, Onboarding, Notifications,
  Mobile UX/Accessibility, Messaging/CRM-deferred).
- Shared ResearchService + KnowledgeService + PromptRegistry + EvaluationService
  on Laravel scheduler/queue.
- Durable entities: feature registry, research runs/findings, versioned guidance
  and prompts, evaluations, activation/audit events.
- Scheduled daily/weekly research, official-doc/policy monitoring, versioning,
  rollback, cost/performance monitoring. No uncontrolled self-modification; no
  per-feature autonomous agent sprawl; no fine-tuning.

## Notification and action system

- One canonical action request per event/location, many recipient deliveries.
- Email-first, secure mobile-friendly action links (short-lived, revocable,
  no mutations on GET, POST confirmation, re-verification for sensitive actions).
- Deterministic recipient resolution; one completion resolves the request for all
  and cancels reminders. Dedup, quiet hours, delivery tracking, audit history.

## UI

- Reuse SaaSykit -> Filament -> existing Livewire/Tailwind -> minimal custom.
- Customer: Overview, Locations, Actions, Reports, Settings (shallow).
- Admin: Filament resources incl. AI Brain, research, prompt registry,
  evaluations, provider health.
- WCAG 2.2 AA; responsive at 320/390/768/1440.

## Integration foundations

- bundle.social adapter (GBP OAuth/connection, reviews, replies, posts).
- DataForSEO adapter (reviews, business profile, SERP) with validated endpoints.
- SaaSykit billing.

## Guardrails

- AI drafts only; human review/publish required for Google actions.
- No fake reviews, incentives, gating, or auto-posted AI replies.
- Official Google rating/review count from latest profile data, not synced rows.
- No provider/debug wording in customer UI.
