# Competitor reference and product UX principles

Date: 2026-12-07. Live reference and scope-control document. Companion to
`UI-UX-PRINCIPLES.md`, `TARGET-ARCHITECTURE.md`, `ADMIN-AI-BRAIN.md` and
`IMPLEMENTATION-ROADMAP.md`.

## Purpose

Paige by Merchynt is an ongoing inspiration for how Greplio presents a
done-for-you local marketing service to non-expert business owners. This
document records what Paige is observed to do, how Greplio responds to each
concept, and the current Greplio implementation status. It is a product and UX
reference, not a copy target. Greplio does not copy Paige's proprietary design,
assets, testimonials, marketing claims or exact feature set.

Observed functionality is grounded in these live pages, read on 2026-12-07:

- https://www.merchynt.com/
- https://www.merchynt.com/pricing
- https://www.merchynt.com/gbp-audit-tool

Statuses mean: **Implemented** (works in the current DEV app), **Partial**
(some of the concept exists), **Proposed** (roadmapped, not yet built), and
**Out of scope** (deliberately not planned).

## Greplio differentiation

- AI first. Greplio discovers business facts automatically wherever reliable
  evidence permits and asks the customer only for what cannot be established
  safely.
- Prepared improvements, not generic advice. Greplio drafts the exact
  description, service, product or attribute value where evidence supports it.
- Authorized execution with read-back. Greplio only writes what the customer
  approves and verifies the result through the provider.
- Honest measurement. No arbitrary SEO scores, invented revenue, fake urgency,
  guaranteed rankings, guaranteed reviews or speculative losses.
- Google Business Profile only. Facebook and other social platforms are not
  implemented and not part of current readiness.
- No fake reviews, review gating, incentives or auto-published AI replies.
  AI review replies are drafts that a human must review and publish.
- Reuse SaaSykit/Filament design. Greplio keeps the existing SaaSykit design
  system rather than adopting a competitor's visual language.

## Concept mapping

| Observed in Paige / Merchynt | Greplio direction | Greplio status |
| --- | --- | --- |
| $99/month per Google Business Profile; free 3-day trial; credit card required. | Premium done-for-you GBP AI manager at $99/month per location. | Proposed product positioning; billing per subscribed location follows existing SaaSykit billing verification. |
| Simple onboarding: connect the Google account that manages the profile, pick the business, no SEO expertise required. | Same low-friction goal; minimal input, provider-first connection, prefill verified facts and ask only for what cannot be discovered. | Implemented. Dashboard onboarding and reconnect flows reuse the existing bundle.social OAuth. |
| Free audit in about 2 minutes; connect Google to get the report. | Free Growth Audit is the primary acquisition experience, with a no-connection public path and a deeper connected path. | Implemented for the public journey; the connected journey is implemented in DEV and awaiting final manual-consent acceptance. |
| 0–100 optimization score with Pass/Fail cards. | Deliberately avoids an arbitrary score; reports actual observed vs proposed values and quality-evaluated coverage instead. | Implemented (no score by design). |
| Monthly market opportunity estimate from local search demand and typical order values. | Not reproduced. Revenue estimates are excluded to avoid unsupported claims. | Out of scope. |
| Top 3 Google Maps competitors with name, address, rating and review count. | Genuine comparable competitors selected with evidence, not treated as proven ranking causes. | Partial. Public audit compares up to three nearby comparators; no customer-dashboard competitor view yet. |
| AI visibility check across ChatGPT, Claude, Gemini, Grok, Llama and Perplexity. | Not planned for the current Google-first scope; reconsider only with validated customer value. | Out of scope for now. |
| Geographic ranking heatmaps from a grid of Maps search points. | Real geographic ranking scans with relevant keywords and a justified grid, presented as sampled observations, not guarantees. | Proposed (Phase 7 visibility intelligence). |
| Prioritized fix list and example findings mapping to what Paige does. | Genuine opportunities with current value, prepared improvement, why it matters, evidence, confirmation need and next step. | Implemented in the public and connected audit intelligence. |
| Individual or grouped approvals; autopilot mode. | Approval-based and appropriately authorized autonomous operation. Individual approval exists; grouped approvals and bounded autopilot are later. | Partial. Individual secure approval links work; grouped approval and autopilot are Proposed. |
| Work completed vs pending decisions. | Customer dashboard must prioritize performance, completed work, work in progress, attention needed and what is planned next. | Partial. Location overview, profile plan and pending requests exist; a full priority dashboard is Proposed. |
| Unified content and activity calendar. | One calendar for content and activity once those execution slices land. | Proposed. |
| Review replies in brand voice; review management. | Review Reply Intelligence pilot exists in the Admin AI Brain; customer-facing review management is a later slice with human review. | Partial. Intelligence foundation exists; customer review workflows are Proposed. |
| Recurring Google posts. | Content and Seasonal Intelligence slice, with human review and no auto-publish. | Proposed. |
| Before-and-after visibility. | Show current vs proposed values and measurable observations after verified read-back. | Partial. Audit reports show current vs proposed; no visual before/after dashboard yet. |
| Monthly reports showing calls, directions and website clicks. | Clear monthly reports with accurate metric definitions and no unsupported attribution. | Proposed. |
| Custom SEO website and hosting; citation software; reviews-only plan; agency white-label. | Not reproduced. Greplio stays focused on Google Business Profile optimization and genuine review acquisition. | Out of scope. |

## Customer dashboard priority

The customer dashboard should answer, in order:

1. Business performance.
2. What Greplio completed.
3. What Greplio is working on.
4. What requires the customer's attention.
5. What is planned next.

Current state: the dashboard is location-centric and already communicates work
in progress and pending requests through the manager message, the Profile
growth plan and Profile Guard. A dedicated performance-first dashboard with
completed-work history and a unified calendar remains Proposed and follows the
agreed roadmap rather than being built in response to a single competitor
screen.

## Scope control

Greplio does not implement every Paige feature. Priority order follows
`IMPLEMENTATION-ROADMAP.md`: Google Business Profile optimization and genuine
review acquisition first, then visibility, competitor and reporting slices.
Additional capabilities are researched and validated for customer value,
provider support, policy compliance and cost before implementation. Each
intelligent feature registers a corresponding module in the central Admin AI
Brain with grounded research, approved knowledge, prompts, evaluations, costs,
versioning and rollback.

This document records observations, direction and status only. It does not
authorize provider calls, profile writes, publishing or the copying of any
competitor asset or claim.
