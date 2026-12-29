# UI/UX principles — mobile-first, KISS, SaaSykit first
Date: 2026-11-29. Mandatory user-directed product requirement; implementation pending. Companion to TENANCY-NOTIFICATIONS-MOBILE.md and ADMIN-AI-BRAIN.md.

## Reuse first
Before creating any UI, inspect the existing repository's components, panel providers, layouts, themes, forms and tests. Priority: existing SaaSykit UI and Blade components -> native Filament components -> existing Laravel/Livewire/Tailwind patterns -> minimal custom component only where justified by a real UX gap. Reuse working auth, onboarding, tenant switching, invitations, billing, settings and admin patterns where suitable. Do not introduce another UI framework, component library or native app without explicit justification. Use installed versions; verify dependencies and official docs before coding. Do not confuse reuse with retaining every legacy navigation item.

## Customer UX
Done-for-you, not a complex management dashboard. Default view answers: what Greplio accomplished, what improved, what needs my input. One obvious primary action per task. Use plain business language, no SEO/AI technical jargon. Show location context and only authorized locations. One-location customers should not need unnecessary selectors. Multi-location customers get a simple switcher and useful aggregate overview. Keep optional customer navigation shallow: Overview, Locations, Actions, Reports, Settings (proposed). Hide advanced operations and internal AI tools. Reuse existing SaaSykit settings/billing/invite flows rather than rebuilding. Ask only necessary questions; prefill verified facts, never assume unknown facts. Email-first requests/reports and secure mobile action pages; no full dashboard login for routine low-risk actions; enforce authorization and stronger authentication as required. Provide clear loading, empty, success, error, expired-link and permission-denied states, retry safely, preserve input on recoverable error. Use appropriate confirmations for destructive or consequential actions.

## Surfaces — permanent owner rule (29 December 2026)

Every current and future customer dashboard and onboarding screen:

- Page background: light neutral `#F7F7F8`.
- Everything that holds content is white `#FFFFFF`: cards, containers, tables and their phone sort bar, forms, dialogs, empty states and notices about what needs attention.
- One look for a box: subtle border, rounded corners, the same inner spacing. Use a Filament `Section`, `x-greplio.section` or `.greplio-card`. Never a transparent or grey box, and never a page-specific copy of those classes.
- A form is never placed directly on the page. Do not nest a bordered box inside a box; separate with spacing or a divider.
- Teal primary actions. Dark mode uses the shared equivalents (`gray-950` page, `gray-900` surfaces).
- Semantic tints stay only for short success, warning-banner and error messages.

The shared definitions are in `resources/css/greplio-ui.css`. `tests/Feature/SurfaceRuleTest.php` fails on an unfilled box, and `node scripts/qa-surfaces.mjs` checks the computed colours on DEV at 320, 390, 768 and 1440 px. This rule supersedes the earlier direction to keep the original surface palettes, for the dashboard only.

## Layout and typography — permanent owner rule (29 December 2026)

- One column, read top to bottom, on phone and desktop. A section's title sits above its content. Figures may share a compact row, and a table has columns; page content does not.
- Keep it simple: few containers. Related items share one card with dividers (`.greplio-list`), never one box per item. No box inside a box.
- Put what needs the owner first. One primary action per group.
- Easy to read and follow at 320 and 390 px: short lines of text, 44 px touch targets, no sideways scroll.
- Typography is SaaSykit/Filament native: one font family, and only these roles: `.greplio-page-title`, `.greplio-section-title`, `.greplio-item-title`, `.greplio-body`, `.greplio-supporting`. Text contrast meets WCAG AA.
- Prefer SaaSykit and Filament components and their defaults over custom markup.

## Visual system and responsive design
Preserve the original installed SaaSykit surface palettes, with a narrowly scoped customer-dashboard teal action accent, consistent typography, spacing, hierarchy, native components and semantic status colors. Avoid decorative gradients, excessive cards, icon-only ambiguous controls, unnecessary animations and overly dense metrics. Use one primary button, clear labels and familiar patterns; keep reports readable and actionable. Mobile-first at 320/390 CSS px; verify tablet 768 and desktop 1440. No horizontal overflow except genuinely two-dimensional content with accessible alternatives; responsive tables use native layout options or concise cards where appropriate. Touch-friendly controls, target 44x44 CSS px where practical; WCAG 2.2 AA target including minimum target size with permitted exceptions, keyboard access, visible focus, contrast, semantic labels, text resizing and reflow. Do not convey state by color alone. Optimize loading and avoid unnecessary network calls/polling; use existing assets. Test at browser zoom and with keyboard.

## Mandatory design consistency — one shared visual system
Every customer and admin screen must use a coherent SaaSykit-first design system. Audit the installed theme and native component defaults first; document the existing canonical tokens and adjust centrally only where needed. Never introduce a competing design system or per-page visual overrides without a demonstrated requirement.

- Typography: use the existing shared font family, a small semantic type scale (page title, section title, body, label, supporting text), consistent weights and line heights. Same semantic role = same styling across pages. Use logical heading structure, readable line lengths, responsive sizing and zoom/reflow support. Prefer readable body text around 16 CSS px where appropriate; do not shrink essential text to fit. Avoid duplicate headings and arbitrary font sizes.
- Colors: retain original installed SaaSykit/Filament surface palettes, assets, backgrounds, typography, navigation, forms and semantic status colors. In the customer dashboard, including onboarding, use teal #00C9B5 for primary action button fills with dark teal #00302D labels/icons, and accessible darker teal shades on light backgrounds (appropriate lighter shades on dark backgrounds) for relevant action icons and actionable/emphasized text. Do not recolor all body text, headings or status icons. Public website, authentication and admin retain native colors. Secondary buttons remain neutral; destructive confirmations retain danger styling. Scope the accent centrally through existing theme/component patterns, not global palette overrides or per-page color patches. Verify WCAG AA contrast and native hover/focus/disabled states. This supersedes earlier conflicting color decisions.
- Sizing and spacing: reuse the existing theme spacing scale, consistent control heights, padding, gaps, margins, container widths, card radii, borders, shadows and icon size roles. Related items should be grouped; avoid both excessive whitespace and crowding. Prefer 44x44 CSS px touch targets where practical; meet applicable WCAG 2.2 AA target-size requirements. Adapt layout rather than inventing unrelated mobile/desktop styles.
- Button typography: every text-bearing button uses consistent bold (font-weight 700) labels across all surfaces, including primary, secondary, tertiary and destructive buttons. Keep existing font family, sizes, line heights, padding and hierarchy; icon-only controls retain accessible names. Use native/shared styling rather than per-button overrides.
- Components: same purpose and state = same native component and visual treatment across features. Use shared styling for forms, cards, tables, badges, notifications, empty states, modals, dropdowns and validation. One dominant primary action per task; neutral secondary, quiet tertiary, danger styling for destructive confirmations. Include loading/disabled/focus/error/success states and prevent duplicate submissions. Never use a custom component when an existing one meets the need.
- Forms and contextual help: persistent descriptive labels, optional realistic placeholders only when useful, visible essential helper text, accessible errors, and selective accessible tooltips for non-obvious controls. Do not depend on hover or placeholder text to convey essential instructions.
- Functional QA: every visible interactive element must be exercised, including negative paths, authorization, resulting state and relevant provider/database effects. Hide unfinished or unauthorized actions. Removal/disconnection require appropriate confirmation and must never delete the public Google profile. Keep concise interaction coverage evidence, not just HTTP 200 screenshots.
- Review: compare new screens against existing screens and shared tokens at 320/390/768/1440 CSS px, supported themes and keyboard/zoom states. Document inconsistencies and fix their shared root cause, not individual CSS patches. Include typography, color/contrast, spacing, sizing, component hierarchy and actual interactions in the feature Definition of Done. UI/UX & Accessibility Intelligence researches evidence-backed improvements using the shared AI Brain; no automatic production redesign.

Exact token values should be derived from the installed SaaSykit/Filament theme and verified for accessibility rather than imposed as a new custom style guide.

## Icon usage — meaningful, consistent, restrained
Use the existing SaaSykit/Filament icon set (prefer native Heroicons) wherever an icon improves recognition of an action or status. Do not introduce another icon library. Use a single familiar leading icon with a clear text label when useful: plus for Add location, link for Connect Google, arrow-path for Reconnect, trash for Remove location, user-group for Manage access, pencil for Edit, check for Confirm/Save where helpful, and ellipsis for contextual actions. Plain text is preferable for obvious actions such as Continue, Cancel or Not now when an icon adds no value. Do not decorate every button, label or heading. Keep icon style, size, spacing, alignment and semantic color consistent with the shared theme. Decorative icons must be hidden from assistive technologies; icon-only controls must have an accessible name, a suitable tooltip where useful, keyboard access and touch-friendly targets. Never rely on an icon or tooltip alone for essential meaning. Include meaningful icon usage in the feature UI/UX Definition of Done.

## Focused onboarding and task flows — full-page, vertical, mobile-first
Use native SaaSykit/Filament page and form components for focused tasks. Prefer a full-page content flow without floating/nested cards, duplicated page headings, unnecessary status badges or competing actions. Keep a single vertical column on mobile and desktop, full available width on mobile with normal gutters, and a readable maximum content width on desktop. Align heading, help, options and actions. Show only the current task and explain why it is needed, what happens next and what the user must select. Use a short step indicator only where useful. Use one dominant primary action, full width on mobile, then lower-emphasis secondary/exit actions; destructive cancellation belongs in a confirmed contextual action rather than a competing red primary button. Keep the primary action persistently visible in scrollable focused flows through a shared bottom action area that respects safe areas and never covers errors or inputs. Do not require scrolling merely to discover the main action. Keep existing color/typography/icon rules; native interaction states first. Use native radio groups for one-of-many choices with visible labels and distinguishing descriptions; use searchable native selection only for long lists, and checkboxes only for genuine multiple selection. Do not force a separate confirmation screen when the selection and explicit final action already communicate the consequence. Show loading, verified success, no-results, permission, retry and cancellation states inline; recovery controls appear only when relevant. Preserve server-side authorization, validated provider identity, pending state, callback security, idempotency and duplicate prevention. Explain external authorization before redirect and reconcile on return. Do not claim active AI management before it is implemented and running. Reuse the same focused flow conventions for reconnecting and other customer tasks. Verify the actual journey with the preserved development account and representative restricted roles, across 320/390/768/1440 viewports, short heights, keyboard-open approximations and supported themes. Research references: https://design-system.service.gov.uk/patterns/question-pages/ ; https://design-system.service.gov.uk/components/radios/ ; https://www.nngroup.com/articles/4-principles-reduce-cognitive-load/ ; https://filamentphp.com/docs/5.x/forms/overview .

## Platform admin UX
Reuse native Filament resources, forms, tables, widgets, filters, actions, navigation and notifications. Admin may expose detailed AI research, prompt registry, versions, evaluations, costs, provider health and operational evidence; customer must not see internals. Use progressive disclosure (summary then detail), appropriate search/filter/pagination, consistent tenant/location labels, permission checks, no secrets or unredacted sensitive payloads. Keep AI Brain centrally organized by feature. Mobile admin pages remain usable; dense tables may have dedicated responsive representations.

## AI Brain linkage
Register UI/UX and Accessibility Intelligence (or reuse Mobile UX/Onboarding Intelligence). Research official SaaSykit/Filament guidance, WCAG and evidence-backed usability practices on a configurable cadence; evaluate proposed changes with real task tests and customer feedback. All application-owned prompts are versioned and visible in Admin AI Brain. Research does not automatically redesign production UI. Deterministic UI, permissions and accessibility checks do not require AI calls.

## Definition of done
- Inventory candidate existing components and document any custom UI justification.
- Confirm responsive flows on real browser viewports 320, 390, 768 and 1440; verify mobile approval/photo upload, location switch, invitation, report and billing flows as applicable.
- Check keyboard navigation, focus, accessible names, contrast, reflow, touch controls, loading/empty/error/success states, authorization and data isolation.
- Verify the primary action remains visible before and after scrolling and with a short mobile viewport; the shared action area must not cover content or validation errors.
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
