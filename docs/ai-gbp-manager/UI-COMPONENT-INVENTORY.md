# UI Component Inventory

Date: 2026-11-30.

## Reuse-first inventory (per UI-UX-PRINCIPLES.md)

1. SaaSykit components: Blade layout/plans/pricing/checkout/blog/roadmap and
   Filament admin/dashboard panels are present from the upstream fork.
2. Native Filament: 411 files under `app/Filament` (Admin resources and
   Dashboard resources/pages/widgets).
3. Laravel/Livewire/Tailwind patterns: 391 Blade templates, 64 Blade components,
   55 Livewire views, 50 Livewire classes.
4. Custom only when necessary (no new framework or design system should be added).

## Current customer surface (legacy)

The legacy dashboard exposes ~40 destinations across Reputation, Growth,
Get More Reviews, Reports, Team, Activity, Settings, Account, and Help. The
existing `docs/greplio-simplified-product-blueprint.md` proposes collapsing these
to a ~26-destination, job-based navigation. The clean restart supersedes this
with a shallow, mobile-first customer surface: Overview, Locations, Actions,
Reports, Settings (plus billing and invitations reused from SaaSykit).

## Component highlights

- Blade: `resources/views/components/` (64 files) — plans, marketing, layout parts.
- Filament Admin: full SaaSykit resources (Tenants, Users, Roles, Plans, Products,
  Subscriptions, Transactions, Orders, Discounts, Blog, Roadmap, Announcements,
  Payment/Email/Verification providers, OAuth providers) plus Greplio resources
  (MarketingPosts, LocationSeoEventPostIdeas, etc.).
- Filament Dashboard: Locations, GooglePosts, Reviews, CustomerIssues,
  GoogleProfileHealth, Subscriptions/Orders/Transactions, Invitations, Teams.
- Livewire: auth, checkout, roadmap, plus Filament-bound settings classes.

## Findings

- Rich legacy UI exists, but it is over-destinated and not mobile-first; it will
  not be carried forward wholesale.
- No custom design system needs to be introduced; reuse Filament and existing
  Blade/Tailwind patterns.
- Browser QA helper exists: `bin/greplio-browser-qa` with Playwright, plus
  `tests/browser-qa/` scripts for legacy flows.

## Clean restart action

Build the minimal responsive shell from existing SaaSykit/Filament pieces,
verify at 320/390/768/1440 widths, and follow WCAG 2.2 AA. No new UI framework.
