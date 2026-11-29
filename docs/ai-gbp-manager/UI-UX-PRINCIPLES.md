# UI/UX principles — mobile-first, KISS, SaaSykit first
Date: 2026-11-29. Mandatory user-directed product requirement; implementation pending. Companion to TENANCY-NOTIFICATIONS-MOBILE.md and ADMIN-AI-BRAIN.md.

## Reuse first
Before creating any UI, inspect the existing repository's components, panel providers, layouts, themes, forms and tests. Priority: existing SaaSykit UI and Blade components -> native Filament components -> existing Laravel/Livewire/Tailwind patterns -> minimal custom component only where justified by a real UX gap. Reuse working auth, onboarding, tenant switching, invitations, billing, settings and admin patterns where suitable. Do not introduce another UI framework, component library or native app without explicit justification. Use installed versions; verify dependencies and official docs before coding. Do not confuse reuse with retaining every legacy navigation item.

## Customer UX
Done-for-you, not a complex management dashboard. Default view answers: what Greplio accomplished, what improved, what needs my input. One obvious primary action per task. Use plain business language, no SEO/AI technical jargon. Show location context and only authorized locations. One-location customers should not need unnecessary selectors. Multi-location customers get a simple switcher and useful aggregate overview. Keep optional customer navigation shallow: Overview, Locations, Actions, Reports, Settings (proposed). Hide advanced operations and internal AI tools. Reuse existing SaaSykit settings/billing/invite flows rather than rebuilding. Ask only necessary questions; prefill verified facts, never assume unknown facts. Email-first requests/reports and secure mobile action pages; no full dashboard login for routine low-risk actions; enforce authorization and stronger authentication as required. Provide clear loading, empty, success, error, expired-link and permission-denied states, retry safely, preserve input on recoverable error. Use appropriate confirmations for destructive or consequential actions.

## Visual system and responsive design
Use one restrained brand palette, consistent typography, spacing, hierarchy, native components and semantic status colors. Avoid decorative gradients, excessive cards, icon-only ambiguous controls, unnecessary animations and overly dense metrics. Use one primary button, clear labels and familiar patterns; keep reports readable and actionable. Mobile-first at 320/390 CSS px; verify tablet 768 and desktop 1440. No horizontal overflow except genuinely two-dimensional content with accessible alternatives; responsive tables use native layout options or concise cards where appropriate. Touch-friendly controls, target 44x44 CSS px where practical; WCAG 2.2 AA target including minimum target size with permitted exceptions, keyboard access, visible focus, contrast, semantic labels, text resizing and reflow. Do not convey state by color alone. Optimize loading and avoid unnecessary network calls/polling; use existing assets. Test at browser zoom and with keyboard.

## Platform admin UX
Reuse native Filament resources, forms, tables, widgets, filters, actions, navigation and notifications. Admin may expose detailed AI research, prompt registry, versions, evaluations, costs, provider health and operational evidence; customer must not see internals. Use progressive disclosure (summary then detail), appropriate search/filter/pagination, consistent tenant/location labels, permission checks, no secrets or unredacted sensitive payloads. Keep AI Brain centrally organized by feature. Mobile admin pages remain usable; dense tables may have dedicated responsive representations.

## AI Brain linkage
Register UI/UX and Accessibility Intelligence (or reuse Mobile UX/Onboarding Intelligence). Research official SaaSykit/Filament guidance, WCAG and evidence-backed usability practices on a configurable cadence; evaluate proposed changes with real task tests and customer feedback. All application-owned prompts are versioned and visible in Admin AI Brain. Research does not automatically redesign production UI. Deterministic UI, permissions and accessibility checks do not require AI calls.

## Definition of done
- Inventory candidate existing components and document any custom UI justification.
- Confirm responsive flows on real browser viewports 320, 390, 768 and 1440; verify mobile approval/photo upload, location switch, invitation, report and billing flows as applicable.
- Check keyboard navigation, focus, accessible names, contrast, reflow, touch controls, loading/empty/error/success states, authorization and data isolation.
- Reuse existing test infrastructure; add focused browser and feature tests, with screenshots, test results and verified commit references in sanitized evidence archives.
- Do not claim WCAG compliance from automated tests alone; record manual findings and gaps.
- No feature is accepted solely on attractive screenshots; it must work end to end.

## Official references
- https://saasykit.com/docs/
- https://saasykit.com/docs/components/intro
- https://saasykit.com/docs/admin-panel
- https://saasykit.com/docs/user-dashboard
- https://saasykit.com/docs/themes-and-styles/styling
- https://filamentphp.com/docs/5.x/introduction/overview
- https://filamentphp.com/docs/5.x/forms/overview
- https://filamentphp.com/docs/5.x/tables/overview
- https://filamentphp.com/docs/5.x/actions/overview
- https://www.w3.org/TR/WCAG22/

Phase 0: inventory UI and identify reusable components; Phase 1: minimal responsive foundation and design conventions; subsequent features follow this spec. This documentation commit does not change application UI or verify runtime accessibility.
