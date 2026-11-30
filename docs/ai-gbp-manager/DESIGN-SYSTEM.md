# Shared Greplio design system

Date: 2026-11-30. Implements the mandatory rules in
`UI-UX-PRINCIPLES.md`. This is an implementation note, not a competing spec.

## Canonical tokens

- Brand primary: `config('app.brand_color')` = `#6f27e5`, mirrored by
  `resources/css/colors.css`. Admin, customer dashboard and public site use this
  same palette (`Color::hex(config('app.brand_color'))` on Filament panels).
- Neutrals and semantic success/warning/danger/info colours come from Filament.
  Feature templates must not use hardcoded hex colours.
- Typography, control sizing, borders, shadows, radii and focus rings come from
  Filament defaults. One shared file, `resources/css/greplio-ui.css`, defines the
  semantic roles below for both panel themes.

## Semantic roles

| Role | Purpose |
| --- | --- |
| `.greplio-onboarding-page` / `.greplio-onboarding-card` | Centered onboarding layout |
| `.greplio-page-stack` / `.greplio-form-card` | Customer page and form containers |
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
- Customer touch targets are at least 44 CSS px where practical.
- Every visible interactive element must be exercised, including validation,
  navigation/result state and authorization. Provider writes are faked in tests.

## Verification

`DesignSystemTest` enforces the shared panel palette, forbids hardcoded hex
colours in Filament views, and protects the semantic roles. The browser audit
(`tests/browser-qa/design-consistency-audit.mjs`) verifies 320/390/768/1440,
keyboard reachability, visible focus, accessible names, contrast, 44px primary
touch targets, welcome copy, add-location validation/submit and connect-screen
navigation.

Latest result: 28 page views, 16 real interactions, 0 overflow, 0 console/page
errors, 0 CSP violations; measured contrast: h1 19.06:1, body 16.97:1, primary
button 6.5:1; primary touch target 44px.

## Known gaps

- Automated checks do not prove full WCAG 2.2 AA compliance; manual screen-reader,
  zoom/reflow and dark-mode review remain required for each new flow.
- Dense admin tables and future report/email surfaces still need their own
  focused interaction and accessibility review.
