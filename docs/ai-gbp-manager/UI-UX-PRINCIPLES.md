# UI/UX principles — mobile-first, KISS, SaaSykit first
Date: 2026-11-29. Mandatory user-directed product requirement; implementation pending. Companion to TENANCY-NOTIFICATIONS-MOBILE.md and ADMIN-AI-BRAIN.md.

## Reuse first
Before creating any UI, inspect the existing repository's components, panel providers, layouts, themes, forms and tests. Priority: existing SaaSykit UI and Blade components -> native Filament components -> existing Laravel/Livewire/Tailwind patterns -> minimal custom component only where justified by a real UX gap. Reuse working auth, onboarding, tenant switching, invitations, billing, settings and admin patterns where suitable. Do not introduce another UI framework, component library or native app without explicit justification. Use installed versions; verify dependencies and official docs before coding. Do not confuse reuse with retaining every legacy navigation item.

## Customer UX
Done-for-you, not a complex management dashboard. Default view answers: what Greplio accomplished, what improved, what needs my input. One obvious primary action per task. Use plain business language, no SEO/AI technical jargon. Show location context and only authorized locations. One-location customers should not need unnecessary selectors. Multi-location customers get a simple switcher and useful aggregate overview. Keep optional customer navigation shallow: Overview, Locations, Actions, Reports, Settings (proposed). Hide advanced operations and internal AI tools. Reuse existing SaaSykit settings/billing/invite flows rather than rebuilding. Ask only necessary questions; prefill verified facts, never assume unknown facts. Email-first requests/reports and secure mobile action pages; no full dashboard login for routine low-risk actions; enforce authorization and stronger authentication as required. Provide clear loading, empty, success, error, expired-link and permission-denied states, retry safely, preserve input on recoverable error. Use appropriate confirmations for destructive or consequential actions.

## Visual system and responsive design
Preserve the original SaaSykit surface palettes with a restrained dashboard-only turquoise action accent, consistent typography, spacing, hierarchy, native components and semantic status colors. Avoid decorative gradients, excessive cards, icon-only ambiguous controls, unnecessary animations and overly dense metrics. Use one primary button, clear labels and familiar patterns; keep reports readable and actionable. Mobile-first at 320/390 CSS px; verify tablet 768 and desktop 1440. No horizontal overflow except genuinely two-dimensional content with accessible alternatives; responsive tables use native layout options or concise cards where appropriate. Touch-friendly controls, target 44x44 CSS px where practical; WCAG 2.2 AA target including minimum target size with permitted exceptions, keyboard access, visible focus, contrast, semantic labels, text resizing and reflow. Do not convey state by color alone. Optimize loading and avoid unnecessary network calls/polling; use existing assets. Test at browser zoom and with keyboard.

## Mandatory design consistency — one shared visual system
Every customer and admin screen must use a coherent SaaSykit-first design system. Audit the installed theme and native component defaults first; document the existing canonical tokens and adjust centrally only where needed. Never introduce a competing design system or per-page visual overrides without a demonstrated requirement.

- Typography: use the existing shared font family, a small semantic type scale (page title, section title, body, label, supporting text), consistent weights and line heights. Same semantic role = same styling across pages. Use logical heading structure, readable line lengths, responsive sizing and zoom/reflow support. Prefer readable body text around 16 CSS px where appropriate; do not shrink essential text to fit. Avoid duplicate headings and arbitrary font sizes.
- Colors: preserve the original installed SaaSykit public website, authentication and admin palettes, logos, gradients, navigation, links, focus and form styling. Turquoise #00C9B5 with dark teal #00302D text is reserved for customer dashboard primary buttons and selected meaningful non-semantic icons (including onboarding within the dashboard). Secondary/destructive buttons, status icons, backgrounds, typography, navigation, standalone links, form borders and semantic success/warning/error/info colors retain native SaaSykit styling. Use scoped shared tokens, not global overrides or per-page hardcoded colors. Respect light/dark mode and WCAG 2.2 AA contrast; never rely on color alone. This explicit surface-specific rule supersedes previous global turquoise requirements.
- Sizing and spacing: reuse the existing theme spacing scale, consistent control heights, padding, gaps, margins, container widths, card radii, borders, shadows and icon size roles. Related items should be grouped; avoid both excessive whitespace and crowding. Prefer 44x44 CSS px touch targets where practical; meet applicable WCAG 2.2 AA target-size requirements. Adapt layout rather than inventing unrelated mobile/desktop styles.
- Components: same purpose and state = same native component and visual treatment across features. Use shared styling for forms, cards, tables, badges, notifications, empty states, modals, dropdowns and validation. One dominant primary action per task; neutral secondary, quiet tertiary, danger styling for destructive confirmations. Include loading/disabled/focus/error/success states and prevent duplicate submissions. Never use a custom component when an existing one meets the need.
- Forms and contextual help: persistent descriptive labels, optional realistic placeholders only when useful, visible essential helper text, accessible errors, and selective accessible tooltips for non-obvious controls. Do not depend on hover or placeholder text to convey essential instructions.
- Functional QA: every visible interactive element must be exercised, including negative paths, authorization, resulting state and relevant provider/database effects. Hide unfinished or unauthorized actions. Removal/disconnection require appropriate confirmation and must never delete the public Google profile. Keep concise interaction coverage evidence, not just HTTP 200 screenshots.
- Review: compare new screens against existing screens and shared tokens at 320/390/768/1440 CSS px, supported themes and keyboard/zoom states. Document inconsistencies and fix their shared root cause, not individual CSS patches. Include typography, color/contrast, spacing, sizing, component hierarchy and actual interactions in the feature Definition of Done. UI/UX & Accessibility Intelligence researches evidence-backed improvements using the shared AI Brain; no automatic production redesign.

Exact token values should be derived from the installed SaaSykit/Filament theme and verified for accessibility rather than imposed as a new custom style guide.

## Icon usage — meaningful, consistent, restrained
Use the existing SaaSykit/Filament icon set (prefer native Heroicons) wherever an icon improves recognition of an action or status. Do not introduce another icon library. Use a single familiar leading icon with a clear text label when useful: plus for Add location, link for Connect Google, arrow-path for Reconnect, trash for Remove location, user-group for Manage access, pencil for Edit, check for Confirm/Save where helpful, and ellipsis for contextual actions. Plain text is preferable for obvious actions such as Continue, Cancel or Not now when an icon adds no value. Do not decorate every button, label or heading. Keep icon style, size, spacing, alignment and semantic color consistent with the shared theme. Decorative icons must be hidden from assistive technologies; icon-only controls must have an accessible name, a suitable tooltip where useful, keyboard access and touch-friendly targets. Never rely on an icon or tooltip alone for essential meaning. Include meaningful icon usage in the feature UI/UX Definition of Done.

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
