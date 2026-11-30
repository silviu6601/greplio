# Shared Greplio design system

Date: 2026-11-30. Implements the mandatory rules in
`UI-UX-PRINCIPLES.md`. This is an implementation note, not a competing spec.

## Canonical tokens — final owner decision (implemented)

- Preserve original installed SaaSykit/Filament colors and assets on public website, authentication and administration; retain native customer dashboard surfaces, typography, navigation, forms and semantic states.
- Customer dashboard and onboarding: use teal #00C9B5 for primary button fills with dark teal #00302D labels and button icons. Relevant standalone action icons and actionable/emphasized text may use a contrast-safe teal shade (e.g. darker on light backgrounds, lighter on dark backgrounds). Keep normal text, secondary controls and status/destructive colors native. Do not globally recolor the theme.
- All text-bearing buttons across surfaces use consistent bold (font-weight 700) labels. Keep native dimensions and hierarchy. Apply centrally using existing component/theme conventions; no new component system.
- Restore original per-surface assets/tokens from verified source where previous branding changes affected them. Preserve functional improvements, meaningful icons, layout roles and responsive behavior.
- Verify rendered contrast, hover/focus/disabled states, light/dark mode and the intended scope. Do not use bright teal as small text on white if contrast fails.

## Semantic roles

| Role | Purpose |
| --- | --- |
| `.greplio-focused-flow` / `.greplio-flow-actions` | Full-page focused task content and action hierarchy |
| `.greplio-page-stack` | Customer page container |
| `.greplio-display-title` / `.greplio-page-title` / `.greplio-section-title` | Heading hierarchy |
| `.greplio-lead` / `.greplio-body` / `.greplio-supporting` | Body text hierarchy |
| `.greplio-field-label` / `.greplio-field-help` / `.greplio-field-error` | Form semantics |
| `.greplio-form-actions` / `.greplio-inline-actions` / `.greplio-secondary-actions` | Action hierarchy |
| `.greplio-hero-icon` | Hero icon container |
| `.greplio-success-note` | Verified success state |

Use native Filament buttons, badges, sections, inputs, modals, tables and
notifications for everything they already cover. Use the roles above only for
composition/spacing that Filament does not provide. No new UI framework,
component library or page-specific CSS is allowed.

## Component and interaction rules

- One dominant primary action per task; secondary actions use `gray`; destructive
  actions use `danger` and confirmation.
- Persistent labels, accessible errors and essential helper text are visible.
- Icons are decorative unless they carry meaning; icon-only controls need an
  accessible name.
- Use meaningful, restrained native Heroicons with text labels where useful:
  plus for add, link for connect, arrow-path for reconnect, trash for remove,
  user-group for access, check for confirmations and link-slash for disconnect.
  Do not decorate obvious controls or rely on an icon alone for essential
  meaning.
- Customer touch targets are at least 44 CSS px where practical.
- Location rows use standard dashboard width, 18px bold business names,
  normalized provider addresses and a visible full-width mobile
  `Manage location` button with settings and chevron cues. Filament's native
  dropdown flip/shift/teleport behavior handles viewport collisions.
- Connection actions follow state: connect/reconnect appears only where valid;
  disconnect and removal are visually separated destructive menu actions with
  confirmation dialogs.
- Every visible interactive element must be exercised, including validation,
  navigation/result state and authorization. Provider writes are faked in tests.

## Verification

Update DesignSystemTest to enforce native public/auth/admin palettes, scoped customer dashboard teal accents, bold button labels, accessible rendered controls and semantic roles.
The browser audit (`tests/browser-qa/design-consistency-audit.mjs`) verifies
320/390/768/1440, light/dark rendering, hover and focus states, keyboard
reachability, accessible names, contrast, 44px primary touch targets, welcome
copy, add-location validation/submit and connect-screen navigation.

Current verification: 59 page views and 67 real interactions at
320/390/768/1440, including light/dark public, authentication, customer and
admin surfaces. Dashboard primary controls render as `rgb(0, 201, 181)` with
`rgb(0, 48, 45)` text, hover/active to the lighter dashboard palette shade, expose a
2px focus outline and distinguish disabled state with native 0.7 opacity in
light and dark modes. Formatted button labels render at weight 700.
Public/auth/admin surfaces retain the native SaaSykit palette and no custom
teal. There was no horizontal overflow, console/page error, CSP violation or
unnamed control.
See `evidence/design-consistency-audit.json`.
The focused onboarding redesign and its before/after comparison are recorded
in `ONBOARDING-UX-REDESIGN.md`.

## Known gaps

- Automated checks do not prove full WCAG 2.2 AA compliance; manual screen-reader,
  zoom/reflow and dark-mode review remain required for each new flow.
- Dense admin tables and future report/email surfaces still need their own
  focused interaction and accessibility review.
