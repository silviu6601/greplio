# Greplio Instructions

## Permanent implementation-prompt and acceptance-matrix rules (owner, 1 January 2027)

1. Every implementation prompt must assign a unique hierarchical requirement number to every
   feature, correction and acceptance condition.
2. Every numbered leaf requirement must have an individually identifiable test or verification
   procedure.
3. Every delivery must contain a final acceptance matrix with every requirement from the original
   implementation prompt, without omissions, consolidation or silent removal.
4. The acceptance matrix must use these columns:
   `Requirement ID | Requirement | Test ID | Expected result | Actual result | Environment | Status | Evidence | Tested revision`.
5. Allowed acceptance statuses are PASS, FAIL, BLOCKED, NOT RUN and N/A. N/A requires documented
   justification and, where it removes an originally mandatory requirement, owner agreement.
6. Never report PASS for a test that was not executed.
7. Distinguish fixture verification from real provider execution. A passing mocked Google write
   does not prove a successful real Google write.
8. Add a lightweight requirement-coverage check, using the existing delivery tooling where
   possible, to detect missing requirement IDs, duplicate IDs and acceptance rows without evidence.
   Acceptance generators must never assign a default PASS from a requirement's section. Every PASS
   must reference an actual executed test or an individually documented verification procedure;
   anything without such evidence remains NOT RUN. Generic evidence such as "see README,
   manifest.json, walkthrough.json, phpunit log" is not sufficient.
9. These permanent rules apply equally to Codex and Claude Code; both agents must resolve the same
   instructions.
10. Reject any completion claim if any mandatory requirement is FAIL, BLOCKED or NOT RUN.
11. Report progress after each implementation stage: completed requirement IDs, failures,
    discoveries, execution time, changed files and remaining work.

## Development agent independence (owner rule, 30 December 2026)

Greplio is agent-independent: it can be developed, maintained, debugged, tested and extended with
Claude Code (Claude models or DeepSeek V4 Pro) or Codex (DeepSeek V4 Pro) without losing progress
or changing the application architecture.

- One authoritative `AGENTS.md`; `CLAUDE.md` and `CLAUDE.MD` are symlinks to it.
- One master implementation plan: `docs/ai-gbp-manager/MASTER-ROADMAP.md`.
- One checkpoint register: `docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md`.
- One canonical skill source: `.agents/skills/`. `.claude/skills/` symlinks to the same skills so
  both coding agents see identical, current instructions.
- MCP integrations are declared per agent (`.mcp.json`, `.claude/settings.local.json`,
  `.codex/config.toml`). They expose only the shared Laravel Boost MCP and never Greplio runtime AI
  settings.
- Development-agent AI configuration (the model Claude Code or Codex runs on) is separate from
  Greplio's runtime AI policy (DeepSeek V4.1 Flash for application AI).
- Architectural decisions are recorded in `docs/ai-gbp-manager/DECISIONS.md` and
  `docs/ai-gbp-manager/AGENT-INDEPENDENCE.md`. Never store project state in a development agent's
  private conversation history; everything needed to continue is committed in the repository.

## Real test before "complete" (permanent owner rule, 29 December 2026)

Never say work is complete, done, fixed or working until it has passed a real Playwright test,
signed in on https://dev.greplio.com/dashboard. Follow
`.agents/skills/greplio-real-test/SKILL.md`. If the test cannot run or fails, say the work is not
complete and why.

## Cost approvals (permanent owner rule, 31 December 2026)

The owner approved all Greplio provider (DataForSEO, bundle.social) and AI (DeepSeek) costs for
development, testing and DEV operation in advance. Do not stop to ask for cost approval again;
run the authorized work and record the actual spend in the ledger and evidence. Keep the existing
request deduplication, retry safety and per-run ceilings (for example `--max-usd` on
`greplio:authorized-collection`) so a single mistake cannot run away, and keep the shared daily
testing ceiling as an accounting safety guard rather than a reason to ask the owner. Owner-approved
model, prompt and routing changes are still required exactly as described in the AI policy below.

## Release control

**Mandatory feature inventory and executable delivery control:** read
`docs/ai-gbp-manager/FEATURE-DELIVERY-CONTROL.md` before feature work. Do not
start the next customer-feature batch until the baseline inventory and gate
setup have been delivered and reviewed. Freeze mandatory feature IDs and
acceptance checks, prove actual browser outcomes, report missing/partial work
and separate external blockers. Use the existing roadmap and QA tooling; a
passing test or evidence gate is not independent acceptance. Billing changes
remain excluded by the current owner scope decision.

Before Greplio work, read `docs/ai-gbp-manager/MASTER-ROADMAP.md` and
`docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md`. Follow the active release
and maintain the checkpoint register. R1–R7 define delivery order. The
historical package tracker and vNext acceptance contract remain in force.
Treat implementation summaries as unverified claims. Always inspect actual
HTML reports and every evidence link, record failures and missing proof,
and require independent review before advancing. Never self-accept.

Read `docs/ai-gbp-manager/DELIVERY-PROOF.md` before implementation and
handoff. Push real sanitized results and a requirement-to-evidence checklist
to GitHub. Verify remote downloads. A real listing, a browser test and an
observed owner session are distinct. Independent functional clearance governs
feature progression. Reserve the 90/100 quality gate for dedicated quality
review. This delivery rule supersedes older conflicting gate timing only.
Keep all critical safety checks, existing evidence requirements and the
active release decision. Never infer approval from a completion report.

Keep token usage low.

## Business Growth Report is closed

Frozen by owner decision (27 December 2026):
`docs/ai-gbp-manager/BUSINESS-GROWTH-REPORT-SPECIFICATION.md`. Fix only
reproducible defects. Do not redesign it or buy new measurements for existing
reports without owner approval. Current priority is the recurring AI Google
Business Profile Manager.

## Canonical roadmap

Remaining work for the Growth Audit vNext workstream is organized into ten
implementation packages governed by
`docs/ai-gbp-manager/GROWTH-AUDIT-VNEXT-CONTRACT.md` and tracked in the
`docs/ai-gbp-manager/FEATURE-ROADMAP.md` "Growth Audit vNext tracker". The
earlier six-delivery roadmap in that file is retained as the accepted baseline
for already-delivered work. This file (`AGENTS.md`) is the canonical
instruction source; `CLAUDE.md` and `CLAUDE.MD` are symlinks to it.

## Business Twin

Every feature that needs business facts reads them through `BusinessTwinService`; do not fetch the profile
again per feature. Design, limits, official provider documentation and evidence:
`docs/ai-gbp-manager/BUSINESS-TWIN.md`. Daily recurring collection is approved (owner,
BUSINESS-TWIN-03, 30 December 2026): full public listing and newest 10 reviews (20 after a gap) per connected
business per local day, 100 reviews only at first collection. Reply drafts are never published automatically.
AI features that state business facts read `BusinessIntelligenceContext` (BUSINESS-TWIN-03.1): suggested
services are never configured services, a null review total is never zero, and recommendations keep the
owner's decision.

## Every AI operation is controlled from the Admin AI Brain (owner, BUSINESS-TWIN-03.1)

Every implemented AI operation is registered in `AiTaskRegistry`. Its provider and model come only from
`AiTaskResolver`; application-appended text lives only in `AiTaskGuardrails`; no service names a model, appends
hidden instructions or ignores the active admin configuration. Every execution keeps its configuration snapshot.
Intelligence features use `BusinessIntelligenceContext` where relevant. A new AI feature is not complete until
its mapping, prompt, model configuration, evaluation, execution history and admin controls are verified.
See `docs/ai-gbp-manager/ADMIN-AI-BRAIN.md`, "AI task control".

## Onboarding and Business Twin principles (owner direction, 29 December 2026)

1. Onboarding is KISS, mobile first, with the fewest possible customer decisions.
2. Connect Google, choose a location only when there is more than one, then open its Home.
3. Every connected location starts its Business Twin automatically; there is one Twin per location.
4. DataForSEO is the primary public evidence; bundle.social is authorized profile management. Keep them apart.
5. Collect the whole available public profile and the latest 100 reviews, with source provenance and acquisition history.
6. Technical detail stays in Advanced. Future AI features read the shared Twin.
7. Nothing is live-verified because faked provider tests pass.
8. Before the first business there is no feature navigation, only the connect screen and account management.

## Customer dashboard

The permanent sidebar, business selector and acceptance list are in
`docs/ai-gbp-manager/CUSTOMER-DASHBOARD.md` (owner direction, 28 December 2026).
Add a customer feature to that sidebar, scoped to the selected business, and
keep it out of nested dropdowns.

## Product rules
- Greplio is a personal, proactive, done-for-you AI growth manager for Google
  Business Profile, built for multi-location businesses.
- Greplio's primary target market is the United States: American English,
  USD, miles, relevant US local commercial searches, real US benchmark
  businesses and US AI-visibility measurements. Existing international
  capabilities may be preserved where they already work, but no additional
  development time is allocated to other markets without explicit owner
  approval. (Owner decision, recorded 2026-12-08.)
- **Permanent owner rule (30 December 2026): DeepSeek V4.1 Flash is the mandatory standard for all Greplio text and multimodal understanding AI.** Use provider `deepseek`, API model ID `deepseek-flash` (currently served as DeepSeek-V4.1-Flash-1214). This covers all current and future AI tasks, including research, evaluation, judging, review replies, business understanding, recommendations, audits, keywords, competitors, drafts and weekly advice. Existing deterministic operations remain deterministic. OpenAI is reserved exclusively for future Google Business Profile post image generation; use an economical image-only model (initial candidate `gpt-image-2.6-flare`, verify quality and actual cost when implementing that feature). Do not implement or activate image generation as part of this routing decision. No OpenAI text, hidden fallback, automatic provider/model upgrade, or task-specific exception is permitted. On failure, record the failure or blocked state and preserve the last valid result; do not switch providers. Routine tasks should use non-thinking mode and concise, task-specific cached context; use thinking only where demonstrated useful on the same approved model.
- **Owner approval is mandatory for AI configuration changes.** Keep every operation (including research and evaluators) visible in /admin AI Tasks with selectable provider, model and editable versioned prompts, effective request preview, evaluation, history and cost. Alternative providers/models may be proposed in drafts, but no provider/model change or alternative-model execution, including a test or rollback to a nonstandard model, is permitted without explicit approval from the designated owner for that exact change. Active prompt changes also require the owner's recorded approval; retain already approved prompts during this migration. Enforce the policy server-side in the canonical registry/resolver and at the outbound provider boundary, not just in the UI; prevent bypass via jobs, old prompt settings, seeders, environment overrides, CLI or fallbacks. This decision authorizes migration of all runtime text routes to DeepSeek Flash and supersedes the previous preferred-default rule and OpenAI private-task exception. Owner decision of 30 December 2026 ("run all on deepseek"): operations that read review text or private business facts also run on DeepSeek, although no written processor terms are recorded. Keep the `AiTaskRegistry::PRIVATE_DATA` classification and the eligibility check, and keep inputs minimized to what the task needs. Never automatically fall back to OpenAI. Do not pause non-AI collection because an AI step is blocked. Track upstream changes to the alias's reported revision without voluntarily selecting another model; require owner approval of any proposed model-family change. Verify the policy with faked-provider negative tests and signed-in DEV browser evidence.
- Deterministic first. Every audit check, measurement and calculation that can
  reliably be determined from structured evidence must use programming logic,
  not AI. AI is reserved for genuine semantic intelligence (business
  understanding, relevance, interpretation, prioritization, drafting) and must
  never change measured facts, count items, compare numbers or analyze raw
  JSON. Audit rules are versioned, research-backed, safe (no executable rule
  content) and approved through the Admin AI Brain before activation.
  (Owner decision, recorded 2026-12-09.)
- No fake reviews, incentives, review gating, or auto-posted AI replies.
- AI replies are drafts only. A human must review and publish.
- Official Google rating/review count comes from latest Google profile data, not synced review rows.
- Synced review rows are recent activity only.
- Greplio's current social platform scope is Google Business Profile only. Facebook is not implemented, not part of current customer UX, tests, reports, or readiness requirements, and may only be reconsidered if the user explicitly requests it later.
- Greplio V1 bundle.social integration uses explicit provider reconciliation after OAuth and for state verification. Bundle.social webhooks are not required for Google Business connection, mapping, publishing readiness, or review-reply readiness unless explicitly introduced later.

## Permanent product principle: customer outcomes first (24 December 2026)
Every customer-facing Greplio feature must explain the customer problem it
addresses, why it matters and how it can help the business attract, convert or
retain customers. Communicate business outcomes before technical functionality.
Never guarantee new customers, rankings or revenue.

## Communication & brand voice
- Every customer-facing feature must follow
  `docs/ai-gbp-manager/COMMUNICATION-PRINCIPLES.md` as part of its Definition
  of Done. That specification is canonical; do not duplicate its examples here.
- When the Greplio AI manager speaks directly to a customer, use first-person
  singular ("I", "I've", "I'll") and address them as "you"/"your". Be personal,
  professional, proactive, friendly, concise and honest, and make clear Greplio
  is AI.
- Never claim work is complete unless verified. Never guarantee rankings,
  reviews, growth or other outcomes.
- Public Google posts and review replies use the customer's business voice, not
  Greplio's voice. Internal admin diagnostics remain factual.

## UI design consistency
- **Permanent owner rule (29 December 2026): simple, vertical, mobile first.** One column, few containers
  (related items share one card with dividers), no box per item, shared typography roles only, SaaSykit and
  Filament defaults first. Follow "Layout and typography" in `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md`.
- **Permanent owner rule (29 December 2026): white content surfaces.** The page is `#F7F7F8`; every card,
  container, table, form and dialog is white, using a Filament section, `x-greplio.section` or
  `.greplio-card`. No transparent or grey boxes, no form directly on the page, no nested boxes. Follow
  "Surfaces" in `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md` and run `node scripts/qa-surfaces.mjs`.
- Every customer and admin screen must follow
  `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md` as part of its Definition of Done.
  The canonical specification covers typography, colour tokens, sizing,
  spacing, components, responsive behaviour, accessibility and interaction QA.
- Reuse SaaSykit/Filament components and the shared `resources/css/greplio-ui.css`
  semantic roles. Do not add arbitrary colours, font sizes, spacing or
  page-specific CSS without a documented requirement; fix shared roots instead.
- Use meaningful, restrained native Heroicons with clear text labels where they
  improve action or status recognition. Do not decorate obvious controls. Every
  icon-only control needs an accessible name, keyboard access and a suitable
  tooltip where useful.
- Verify 320/390/768/1440 layouts, keyboard/focus, accessible names, contrast,
  empty/loading/error/success states, every visible interactive element, and
  persistent primary-action visibility in scrollable focused flows, including
  short mobile heights and safe areas.

## Mandatory development principles (owner decision)
- Use the original SaaSykit homepage, native styling, typography, colors,
  layouts and components. Do not redesign the homepage or global styling, and
  do not introduce another design system.
- Improve functionality, intelligence and individual customer-facing
  components within the existing SaaSykit visual language.
- Maintain a vertical layout with a maximum of two content columns. Use
  professional icons, readable text and consistent spacing.
- Work on one approved section at a time; preserve previously accepted
  functionality and design. Do not move to the next section without
  independent acceptance.
- Paige is a competitive functionality and customer-experience reference, not
  a replacement design system.
- Every delivery must include actual HTML reports, PDF reports, screenshots,
  AI outputs, test results and GitHub commits.
- Always create a complete evidence ZIP and provide the full, working, signed
  HTTPS download URL on dev.greplio.com. Verify the remote download, archive
  integrity and SHA-256 checksum.
- KISS. Reuse existing functionality. No unauthorized redesigns.

## Coding rules
- Preserve tenant scoping and permissions.
- Do not expose provider/debug wording such as DataForSEO in normal customer UI.
- Do not expose secrets, API keys, tokens, credentials, or raw `.env` values.
- No external provider calls in tests.
- Prefer focused tests over full suite unless the change is broad.
- Known unrelated baseline (verified 2026-12-19): `MetricServiceTest::test_average_revenue_per_user` is order-dependent. In the full suite it can fail with `Failed asserting that 10.0 matches expected 0.51` at the same `assertEquals($result, 10.00)` assertion. In isolation it passes. The failure is pre-existing, unrelated to Growth Audit work, and billing calculations must not be changed merely to force a green suite.
### SaaSykit upstream rules
- For SaaSykit-owned or SaaSykit-derived flows — auth, login, registration, invitations, tenants/workspaces, teams, billing, subscriptions, orders, payments — inspect SaaSykit docs (https://saasykit.com/docs) and GitHub/upstream code (https://github.com/saasykit) before changing behavior.
- Do not guess SaaSykit route names, lifecycle hooks, or auth redirect semantics from memory.
- Tests must cover the real route/page path, not only helper methods.
- Browser-visible SaaSykit branding in Greplio is a UI bug unless intentionally deferred.



## UI consistency rules
- Greplio dashboard pages should have a clear subtitle and inline "How it works?" help when user-facing.
- Main create/edit forms should default to one clear column unless there is a specific usability reason.
- Avoid duplicated/confusing labels. If two fields use similar concepts (e.g., role), name them by scope: "Workspace role" vs "Location access level".
- Browser-visible UX issues override source-only "tests pass" claims.

## Output rules
- Do not paste huge logs, full diffs, or long test output.
- Summarize failures only.
- If command output is over 80 lines, summarize the important part.
- Output only the requested handoff.
- Always include the full, clickable HTTPS URL for every delivered report,
  screenshot, evidence file, ZIP and checksum. Never hand off a bare local
  path or filename as the only reference.
- Permanent owner rule (24 December 2026): always display every link in full,
  including `https://`, as visible text. Never hide a URL behind a text label.

## Development environment and visual acceptance rules
- Greplio can be developed with either Claude Code or Codex, using DeepSeek V4 Pro as the
  development model. The two agents are interchangeable; see
  `docs/ai-gbp-manager/AGENT-INDEPENDENCE.md`.
- When the development model cannot visually inspect a screenshot in this environment, do not
  treat missing visual inspection as an implementation blocker and do not repeatedly request
  the competitor screenshots.
- ChatGPT performs visual analysis, competitive evaluation and independent UI/UX acceptance.
  The coding agent is responsible for implementation, functional testing and evidence generation.
- Use `docs/ai-gbp-manager/COMPETITOR-REFERENCE.md`,
  `docs/ai-gbp-manager/COMPETITIVE-MATRIX.md` and the detailed textual
  specifications supplied by ChatGPT as the competitive reference.
- The complete Paige customer journey remains the reference: business
  selection; intelligent keyword discovery; recommended keywords with optional
  editing; geographic audit area; progressive AJAX processing; business
  performance report; profile evaluation cards; market and search
  opportunities; competitor intelligence; geographic visibility; AI visibility
  where supported; actual prepared improvements; subscription activation and
  checkout.
- Greplio must improve this experience through better intelligence, fewer
  customer decisions, accurate evidence and premium SaaSykit presentation.
- Mark visual acceptance as awaiting independent ChatGPT review and continue
  all other implementation, functional and evidence work. Never claim visual
  acceptance based only on programmatic checks or screenshots that no model
  has inspected.
- Google OAuth remains the final human-dependent acceptance gate. Use other
  real public businesses and secure test fixtures until then.

---

# Agents.md

This file provides guidance to AI agents working on the SaaSykit project, including an overview of the project, development commands, architecture, coding standards, and environment setup.

## Project Overview

SaaSykit Tenancy is a  multi-tenant Laravel-based SaaS starter kit built with the TALL stack (Tailwind CSS, Alpine.js, Laravel, Livewire). It provides a complete SaaS boilerplate with subscription management, payment processing, admin panels, and user dashboards powered by Filament.

SaaSykit Tenancy is a SaaS starter kit (boilerplate) that comes packed with all components required to run a modern SaaS software.

SaaSykit Tenancy is built with the TALL stack (Tailwind CSS, Alpine.js, Laravel, Livewire), and offers an intuitive Filament admin panel that houses all the pre-built components like product, plans, discounts, payment providers, email providers, transactions, blog, user & role management, and much more.

### Features in a nutshell

* Multi-tenancy (SaaSykit Tenancy): Build multi-tenancy applications, seat-based subscriptions with a seamless checkout experience.
* Customize Styles: Customize the styles & colors, error page of your application to fit your brand.
* Product, Plans & Pricing: Create and manage your products, plans, and pricing from a beautiful and easy-to-use admin panel.
* Beautiful checkout process: Your customers can subscribe to your plans from a beautiful checkout process.
* Huge list of ready-to-use components: Plans & Pricing, hero section, features section, testimonials, FAQ, Call to action, tab slider, and much more.
* User authentication: Comes with user authentication out of the box, whether classic email/password or social login (Google, Facebook, Twitter, Github, LinkedIn, and more).
* Discounts: Create and manage your discounts and reward your customers.
* SaaS metric stats: View your MRR, Churn rates, ARPU, and other SaaS metrics.
* Multiple payment providers: Stripe, Paddle, Lemon Squeezy and Offline (manual) payments support out of the box.
* Multiple email providers: Mailgun, Postmark, Amazon SES, and more coming soon.
* Blog: Create and manage your blog posts.
* User & Role Management: Create and manage your users and roles, and assign permissions to your users.
* Fully translatable: Translate your application to any language you want.
* Sitemap & SEO: Sitemap and SEO optimization out of the box.
* Admin Panel: Manage your SaaS application from a beautiful admin panel powered by Filament.
* User Dashboard: Your customers can manage their subscriptions, change payment method, upgrade plan, cancel subscription, and more from a beautiful user dashboard powered by Filament.
* User Onboarding: Guide your users through the onboarding process with a beautiful onboarding wizard.
* Two-factor authentication: Secure your users' accounts with two-factor authentication.
* ReCaptcha: Protect your application from spam and abuse with Google reCAPTCHA.
* Roadmap: Let your users suggest features and vote on them and keep them updated on what's coming next.
* Automated Tests: Comes with automated tests for critical components of the application.
* One-line deployment: Provision your server and deploy your application easily with integrated Deployer support.
* Developer-friendly: Built with developers in mind, uses best coding practices.
*

## Development Commands

### Frontend Development
- `npm run dev` - Start Vite development server for asset compilation
- `npm run build` - Build assets for production

### Backend Development
- `php artisan serve` - Start Laravel development server
- `php artisan migrate` - Run database migrations
- `php artisan migrate:fresh --seed` - Fresh migration with seeders
- `php artisan queue:work` - Start queue worker
- `php artisan horizon` - Start Laravel Horizon for queue monitoring

### Testing & Quality
- `vendor/bin/phpunit` - Run PHPUnit tests
- `vendor/bin/phpunit --filter=TestName` - Run specific test
- `vendor/bin/pint` - Run Laravel Pint code formatter

### Deployment
- `php dep deploy` - Deploy using Deployer (configured in deploy.php)

## Architecture & Structure

### Core Directories
- `app/Filament/Admin/` - Admin panel resources and pages (Filament 4)
- `app/Filament/Dashboard/` - User dashboard resources (Filament 4)
- `app/Services/` - Business logic services (service layer pattern)
    - `PaymentProviders/` - Payment gateway implementations (Stripe, Paddle, Lemon Squeezy, Offline)
    - `VerificationProviders/` - User verification integrations
- `app/Models/` - Eloquent models with relationships
- `app/Livewire/` - Livewire components
    - `Auth/` - Authentication components
    - `Checkout/` - Checkout flow components
    - `Roadmap/` - Feature voting components
- `app/Http/` - Controllers and middleware
- `app/Notifications/` - Email/notification classes
- `app/Events/` - Domain events (Order, Subscription, User)
- `app/Listeners/` - Event listeners
- `app/Mail/` - Mailable classes (organized by domain)
- `app/Dto/` - Data Transfer Objects
- `app/Mapper/` - Data mappers
- `app/Constants/` - Application constants
- `app/Policies/` - Authorization policies
- `app/Validator/` - Custom validation rules
- `app/Console/Commands/` - Artisan commands
- `database/migrations/` - Database schema migrations
- `database/seeders/` - Database seeders
- `resources/views/` - Blade templates
- `resources/views/livewire/` - Livewire component views
- `tests/` - Automated tests (PHPUnit)

### Key Technologies
- **Backend**: Laravel 12 with PHP 8.2+
- **Frontend**: Livewire 3 + Alpine.js + Tailwind CSS 4 + DaisyUI 5
- **Admin Interface**: Filament 4 with Spatie Media Library plugin
- **Asset Compilation**: Vite 7
- **Payments**: Stripe, Paddle, Lemon Squeezy, Offline (manual)
- **Queue System**: Laravel Horizon (Redis-based)
- **Authentication**:
    - Laravel Sanctum (API tokens)
    - Filament Breezy (auth UI)
    - Social login via Laravel Socialite (Google, Facebook, Twitter, GitHub, LinkedIn)
    - One-time passwords (Spatie)
    - Two-factor authentication (Laragear)
- **Email**: Supports Mailgun, Postmark, Amazon SES, Resend
- **SMS**: Twilio integration
- **Media**: Spatie Media Library + Intervention Image
- **Permissions**: Spatie Permission package (roles & permissions)
- **Testing**: PHPUnit
- **Code Quality**: Laravel Pint (PSR-12 formatting)
- **Debugging**: Laravel Telescope (dev), Laravel Debugbar (dev)
- **Deployment**: Deployer (automated deployment)

### Core Domain Models
Key models representing the business domain:
- **Tenant** - Tenants (for multi-tenancy)
- **User** - Users with roles, permissions, subscriptions
- **Product** - Products (subscription-based SaaS offerings)
- **Plan** - Subscription plans with pricing tiers
- **PlanPrice** - Pricing for plans (per interval/currency)
- **PlanMeter** - Usage-based billing meters
- **Subscription** - User subscriptions to plans
- **SubscriptionUsage** - Usage tracking for metered billing
- **OneTimeProduct** - One-time purchasable products
- **OneTimeProductPrice** - One-time product pricing
- **Order** - One-time product orders
- **Invoice** - Generated invoices (subscription/one-time)
- **Transaction** - Payment transactions
- **Discount** - Discount rules
- **DiscountCode** - Discount codes with redemption tracking
- **BlogPost** - Blog posts with categories
- **RoadmapItem** - Feature requests with user voting
- **Announcement** - User announcements
- **PaymentProvider** - Payment gateway configurations
- **EmailProvider** - Email service configurations
- **Currency** - Supported currencies
- **Address** - User/order addresses
- **Config** - Dynamic application configuration

### Service Layer
The application uses a service layer pattern. Key services:
- `TenantService` - Tenant management
- `TenantSubscriptionService` - Tenant subscription handling
- `TenantPermissionService` - Tenant roles/permissions
- `TenantCreationService` - Tenant onboarding
- `SubscriptionService` - Subscription lifecycle management
- `OrderService` - Order processing
- `CheckoutService` - Checkout flow logic
- `PlanService` - Plan management
- `DiscountService` - Discount application
- `InvoiceService` - Invoice generation
- `MetricsService` - SaaS metrics calculation (MRR, ARPU, churn)
- `TransactionService` - Transaction handling
- `UserService` - User management
- `LoginService` - Authentication logic
- `OneTimePasswordService` - OTP handling
- `BlogService` - Blog post management
- `RoadmapService` - Feature voting
- `CurrencyService` - Currency operations
- `ConfigService` - Dynamic configuration

### Payment Provider Architecture
Payment providers are abstracted via contracts in `app/Services/PaymentProviders/`:
- Each provider implements common interfaces
- Supports Stripe, Paddle, Lemon Squeezy, and Offline payments
- Provider-specific data stored in `*PaymentProviderData` models
- Webhooks handle provider callbacks

### Event-Driven Architecture
The application uses Laravel events for domain actions:
- **Order Events**: Order created, completed, failed
- **Subscription Events**: Created, updated, cancelled, renewed, trial started/ended
- **User Events**: Registered, verified, etc.
- Listeners handle side effects (emails, notifications, metrics)

## Coding Standards

### SaaSykit-Specific Conventions
- Services should be stateless and injected via dependency injection
- Use DTOs for complex data structures passed between layers
- Event/Listener pattern for side effects
- Filament for admin UI (avoid custom controllers when possible)
- Livewire for interactive frontend components
- Payment provider logic should be isolated in provider-specific classes
- All monetary amounts use the `Money` package
- Translations via `__()` function
- Use Spatie Permissions for authorization
- Queue long-running tasks (emails, webhooks, metrics)

### Database Conventions
- Use migrations for all schema changes
- Foreign keys with cascade/set null as appropriate
- Use proper indexes for performance
- Version history via `mpociot/versionable` where needed

### Testing Guidelines
- Feature tests for critical flows (subscription, checkout, payment)
- Unit tests for services with complex logic
- Use factories for test data
- Mock external services (payment providers, email)
- Run tests before committing: `vendor/bin/phpunit`

## Environment Setup

### First-Time Setup
```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
npm run dev
```

### Development Tools
- **Horizon Dashboard**: `/horizon` (queue monitoring)
- **Telescope Dashboard**: `/telescope` (debugging, dev only)
- **Admin Panel**: `/admin`
- **User Dashboard**: `/dashboard`

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.5
- filament/filament (FILAMENT) - v5
- laravel/framework (LARAVEL) - v13
- laravel/horizon (HORIZON) - v5
- laravel/prompts (PROMPTS) - v0
- laravel/sanctum (SANCTUM) - v4
- laravel/socialite (SOCIALITE) - v5
- livewire/livewire (LIVEWIRE) - v4
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- laravel/telescope (TELESCOPE) - v5
- phpunit/phpunit (PHPUNIT) - v11
- alpinejs (ALPINEJS) - v3
- tailwindcss (TAILWINDCSS) - v4

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allow to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

=== filament/filament rules ===

## Filament

- Filament is a Laravel UI framework built on Livewire, Alpine.js, and Tailwind CSS. UIs are defined in PHP via fluent, chainable components. Follow existing conventions in this app.
- Use the `search-docs` tool for official documentation on Artisan commands, code examples, testing, relationships, and idiomatic practices. If `search-docs` is unavailable, refer to https://filamentphp.com/docs.

### Artisan

- Always use Filament-specific Artisan commands to create files. Find available commands with the `list-artisan-commands` tool, or run `php artisan --help`.
- Inspect required options before running, and always pass `--no-interaction`.

### Patterns

Always use static `make()` methods to initialize components. Most configuration methods accept a `Closure` for dynamic values.

Use `Get $get` to read other form field values for conditional logic:

<code-snippet name="Conditional form field visibility" lang="php">
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

Select::make('type')
    ->options(CompanyType::class)
    ->required()
    ->live(),

TextInput::make('company_name')
    ->required()
    ->visible(fn (Get $get): bool => $get('type') === 'business'),

</code-snippet>

Use `Set $set` inside `->afterStateUpdated()` on a `->live()` field to mutate another field reactively. Prefer `->live(onBlur: true)` on text inputs to avoid per-keystroke updates:

<code-snippet name="Reactive field update" lang="php">
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

TextInput::make('title')
    ->required()
    ->live(onBlur: true)
    ->afterStateUpdated(fn (Set $set, ?string $state) => $set(
        'slug',
        Str::slug($state ?? ''),
    )),

TextInput::make('slug')
    ->required(),

</code-snippet>

Compose layout by nesting `Section` and `Grid`. Children need explicit `->columnSpan()` or `->columnSpanFull()`:

<code-snippet name="Section and Grid layout" lang="php">
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;

Section::make('Details')
    ->schema([
        Grid::make(2)->schema([
            TextInput::make('first_name')
                ->columnSpan(1),
            TextInput::make('last_name')
                ->columnSpan(1),
            TextInput::make('bio')
                ->columnSpanFull(),
        ]),
    ]),

</code-snippet>

Use `Repeater` for inline `HasMany` management. `->relationship()` with no args binds to the relationship matching the field name:

<code-snippet name="Repeater for HasMany" lang="php">
use Filament\Forms\Components\Repeater;

Repeater::make('qualifications')
    ->relationship()
    ->schema([
        TextInput::make('institution')
            ->required(),
        TextInput::make('qualification')
            ->required(),
    ])
    ->columns(2),

</code-snippet>

Use `state()` with a `Closure` to compute derived column values:

<code-snippet name="Computed table column value" lang="php">
use Filament\Tables\Columns\TextColumn;

TextColumn::make('full_name')
    ->state(fn (User $record): string => "{$record->first_name} {$record->last_name}"),

</code-snippet>

Use `SelectFilter` for enum or relationship filters, and `Filter` with a `->query()` closure for custom logic:

<code-snippet name="Table filters" lang="php">
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

SelectFilter::make('status')
    ->options(UserStatus::class),

SelectFilter::make('author')
    ->relationship('author', 'name'),

Filter::make('verified')
    ->query(fn (Builder $query) => $query->whereNotNull('email_verified_at')),

</code-snippet>

Actions are buttons that encapsulate optional modal forms and behavior:

<code-snippet name="Action with modal form" lang="php">
use Filament\Actions\Action;

Action::make('updateEmail')
    ->schema([
        TextInput::make('email')
            ->email()
            ->required(),
    ])
    ->action(fn (array $data, User $record) => $record->update($data)),

</code-snippet>

### Testing

Testing setup (requires `pestphp/pest-plugin-livewire` in `composer.json`):

- Always call `$this->actingAs(User::factory()->create())` before testing panel functionality.
- For edit pages, pass `['record' => $user->id]`, use `->call('save')` (not `->call('create')`), and do not assert `->assertRedirect()` (edit pages do not redirect after save).

<code-snippet name="Table test" lang="php">
use function Pest\Livewire\livewire;

livewire(ListUsers::class)
    ->assertCanSeeTableRecords($users)
    ->searchTable($users->first()->name)
    ->assertCanSeeTableRecords($users->take(1))
    ->assertCanNotSeeTableRecords($users->skip(1));

</code-snippet>

<code-snippet name="Create resource test" lang="php">
use function Pest\Laravel\assertDatabaseHas;

livewire(CreateUser::class)
    ->fillForm([
        'name' => 'Test',
        'email' => 'test@example.com',
    ])
    ->call('create')
    ->assertNotified()
    ->assertHasNoFormErrors()
    ->assertRedirect();

assertDatabaseHas(User::class, [
    'name' => 'Test',
    'email' => 'test@example.com',
]);

</code-snippet>

<code-snippet name="Edit resource test" lang="php">
livewire(EditUser::class, ['record' => $user->id])
    ->fillForm(['name' => 'Updated'])
    ->call('save')
    ->assertNotified()
    ->assertHasNoFormErrors();

assertDatabaseHas(User::class, [
    'id' => $user->id,
    'name' => 'Updated',
]);

</code-snippet>

<code-snippet name="Testing validation" lang="php">
livewire(CreateUser::class)
    ->fillForm([
        'name' => null,
        'email' => 'invalid-email',
    ])
    ->call('create')
    ->assertHasFormErrors([
        'name' => 'required',
        'email' => 'email',
    ])
    ->assertNotNotified();

</code-snippet>

Use `->callAction(DeleteAction::class)` for page actions, or `->callAction(TestAction::make('name')->table($record))` for table actions:

<code-snippet name="Calling actions" lang="php">
use Filament\Actions\Testing\TestAction;

livewire(ListUsers::class)
    ->callAction(TestAction::make('promote')->table($user), [
        'role' => 'admin',
    ])
    ->assertNotified();

</code-snippet>

### Correct Namespaces

- Form fields (`TextInput`, `Select`, `Repeater`, etc.): `Filament\Forms\Components\`
- Infolist entries (`TextEntry`, `IconEntry`, etc.): `Filament\Infolists\Components\`
- Layout components (`Grid`, `Section`, `Fieldset`, `Tabs`, `Wizard`, etc.): `Filament\Schemas\Components\`
- Schema utilities (`Get`, `Set`, etc.): `Filament\Schemas\Components\Utilities\`
- Table columns (`TextColumn`, `IconColumn`, etc.): `Filament\Tables\Columns\`
- Table filters (`SelectFilter`, `Filter`, etc.): `Filament\Tables\Filters\`
- Actions (`DeleteAction`, `CreateAction`, etc.): `Filament\Actions\`. Never use `Filament\Tables\Actions\`, `Filament\Forms\Actions\`, or any other sub-namespace for actions.
- Icons: `Filament\Support\Icons\Heroicon` enum (e.g., `Heroicon::PencilSquare`)

### Common Mistakes

- **Never assume public file visibility.** File visibility is `private` by default. Always use `->visibility('public')` when public access is needed.
- **Never assume full-width layout.** `Grid`, `Section`, `Fieldset`, and `Repeater` do not span all columns by default.
- **Use `Select::make('author_id')->relationship('author', 'name')` for BelongsTo fields.** `BelongsToSelect` does not exist in v4.
- **`Repeater` uses `->schema()`, not `->fields()`.**
- **Never add `->dehydrated(false)` to fields that need to be saved.** It strips the value from form state before `->action()` or the save handler runs. Only use it for helper/UI-only fields.
- **Use correct property types when overriding `Page`, `Resource`, and `Widget` properties.** These properties have union types or changed modifiers that must be preserved:
  - `$navigationIcon`: `protected static string | BackedEnum | null` (not `?string`)
  - `$navigationGroup`: `protected static string | UnitEnum | null` (not `?string`)
  - `$view`: `protected string` (not `protected static string`) on `Page` and `Widget` classes

</laravel-boost-guidelines>

## Change Safety / Regression Prevention

Before modifying existing functionality:

1. Inspect the actual implementation, tests, git history, and relevant migrations.
2. Make the smallest change necessary to satisfy the current task.
3. Do not refactor or modify already-green behavior unless required by a failing test or demonstrated defect.
4. Never modify a migration that has already been applied to any persistent environment. Use a new forward migration.
5. Do not claim behavior is verified unless an automated test or explicit validation proves it.
6. Required scope may not be silently deferred. If a required item cannot be completed, report the task as incomplete.
7. Before commit, inspect git diff and verify that no unrelated files or behavior changed.
8. During focused fixes, run targeted/affected tests. Run the full regression suite at the final integration gate unless the task specifically requires otherwise.
9. Preserve existing APIs, invariants, configuration, and architecture unless changing them is necessary for the task.
10. Once all acceptance criteria are green, STOP. Do not perform optional cleanup or improvements in the same task.

Horizon deployment rule: connected audits, reports and intelligence jobs run on
long-lived Horizon queue workers (`greplio-horizon.service`). After deploying a
code change that affects any queued job, restart Horizon
(`systemctl restart greplio-horizon.service`) so workers reload the new code.
A queued job processed by a stale worker is a real production defect, not a
cache-only issue. Verify the restart with `php artisan horizon:status`.

Applied migrations are immutable.
Previously-green code is presumed correct until evidence shows otherwise.
Prefer a small safe patch over a broad "better" implementation.

When reviewing findings, classify them as:

- BLOCKER: correctness, data integrity, security, required functionality, reproducibility.
- DEFER: worthwhile improvement but safe to leave for a later epic.
- IGNORE FOR NOW: stylistic or architectural preference with no demonstrated product risk.

Only BLOCKER items should delay integration.


## Mandatory Greplio completion workflow

For every completed Greplio development task, the coding agent (Claude Code or Codex) must
automatically create a latest review report. This is mandatory even when the user does not repeat
the instruction.

The canonical delivery and independent-review requirements are defined in
`docs/DELIVERY.md` and apply to every stage.

Phase 1 removed the legacy review-bundle commands. The coding agent must:
1. Include task result, tests, build, cache clear, external-write safety,
   commit hash and remaining issues in the task handoff.
2. Keep sanitized evidence under `docs/ai-gbp-manager/` and reference it from
   `docs/ai-gbp-manager/REVIEW-INDEX.md`.
3. Never include credentials, database dumps or customer data in evidence
   archives.

Never use a generic temp file such as `/tmp/codex-final-report.md`. Use project-specific unique
temp files only.

If a prompt includes a "FINAL TERMINAL REPORT + latest.txt CONTRACT", follow that exact format. Otherwise use the default format: what changed, files changed, tests, build, cache, Google write, commit hash, remaining issues, next step.


## Review Evidence

Use the task-specific report contract from the prompt. If none is supplied,
report what changed, files changed, tests, build, cache, external-write safety,
commit hash, remaining issues and next step. Keep the verification archive and
its index under `docs/ai-gbp-manager/`.

## Permanent Greplio QA workflow

Future implementation packages must run the browser/evidence pipeline before
requesting independent review. See `docs/ai-gbp-manager/QA-INFRASTRUCTURE.md`,
`docs/ai-gbp-manager/QA-COMMANDS.md`, `docs/ai-gbp-manager/VISUAL-ACCEPTANCE.md`
and the skills under `.agents/skills/`.

1. Read the active release and requirements.
2. Establish acceptance scenarios before implementation.
3. Inspect existing functionality.
4. Implement the assigned change.
5. Run deterministic tests.
6. Exercise actual browser workflows.
7. Capture screenshots and persisted state.
8. Inspect visual results.
9. Run a separate visual quality review.
10. Detect evidence inconsistencies with `npm run qa:verify`.
11. Correct confirmed critical defects.
12. Rerun affected checks.
13. Commit implementation and sanitized evidence.
14. Deliver verified GitHub links and a checked ZIP with SHA-256.

Use a maximum of two automatic correction passes before reporting unresolved
critical issues. Record minor nonblocking findings in
`docs/ai-gbp-manager/BACKLOG.md`. Do not award independent acceptance to your
own work; independent ChatGPT verification remains mandatory.

## Real customer workflow proof on DEV

Every handoff must state whether real DEV testing was performed. For each
customer-facing change, test the affected journey with genuine business
data on https://dev.greplio.com. For authenticated steps use the permanent
owner-designated DEV QA account through /login and normal dashboard navigation.
Verify the deployed revision, expected user, tenant and authorized location
before changing state. Keep account identifiers and credentials in private
configuration. Never commit secrets, session state or unsanitized private data.

Capture the actual UI before, after and after reload at 1440 and 390 px,
inspect the rendered screenshots and application HTML, and reconcile with
persisted state. Include sanitized direct evidence links and data provenance.
Separate fresh provider data, retained data, simulated connections, live
provider readback and genuine owner participation. Automated use of a real
account does not establish human usability. If blocked, record DEV BLOCKED
with the exact dependency and continue safe local checks. Never substitute
local success for DEV verification. For inapplicable steps give a reason.

Use isolated reversible QA changes only. Preserve existing customer records.
No live publishing, external messages, charges or production changes without
specific authorization. Respect the shared USD 100/day development ceiling.

## Specific implementation requirements

For every package, before coding, put a short implementation table in the
existing coverage matrix or package notes. Give each behavior a stable ID.
Inspect the current branch and name the actual files, methods, routes,
UI controls and tests affected. Identify the existing source of truth and
reuse it. Document any necessary schema change, migration and rollback.
Do not invent repository paths or create parallel implementations.

For each ID specify the actor, tenant and location, starting data, trigger,
business rule, exact state transition, allowed writes and forbidden side effects.
Describe what appears, disappears or becomes disabled on each affected screen,
including relevant loading, empty, error, retry and reload behavior. Define
how duplicate requests, stale data and authorization failures are handled
where relevant. Give a concrete input and expected output, a negative case
and a measurable pass condition. Label illustrative data separately from
observed results.

Implement and run the plan in the same assignment. Link each ID to the changed
code, named regression test, expected and observed result, and applicable DEV
proof above. A passing test count alone cannot close a requirement. Mark missing
proof as unverified. Keep scope bounded to the requested behavior, fix critical
blockers and defer polish. No extra planning approval is required.

## Business facts and AI attempts (BUSINESS-TWIN-03.2)

Never fill an explicitly empty or unreadable connected value from the public listing, and never offer a service the
owner declined. A new provider field is added to `ProviderFieldMap` (then regenerate
`docs/ai-gbp-manager/BUSINESS-TWIN-FIELD-MAP.md`). Website findings are candidates, never confirmed facts.
