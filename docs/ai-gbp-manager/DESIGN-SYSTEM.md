# Shared Greplio design system

Date: 2026-11-30. Implements the mandatory rules in
`UI-UX-PRINCIPLES.md`. This is an implementation note, not a competing spec.

## Canonical tokens

- Brand primary: `#00C9B5` turquoise. The exact 50–950 palette lives in
  `config('app.brand_palette')` and is mirrored by `resources/css/colors.css`.
  Admin, customer dashboard and public site consume the same values, so Filament
  does not regenerate a different shade from the base colour.
- Primary buttons use `#00C9B5` with dark `primary-950` text in both light and
  dark modes. Hover uses `primary-400`; the rendered button contrast is 6.86:1.
- Primary links use `primary-700` on light surfaces and `primary-300` on dark
  surfaces. The light-surface link contrast is 5.11:1.
- Selected navigation, focus rings, icons and active controls use the same
  turquoise ramp. The old purple palette and purple logo artwork are removed.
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

`DesignSystemTest` enforces the exact shared panel and CSS palette, checks AA
contrast for primary buttons and links, requires dark primary-button text in
both theme modes, removes legacy purple tokens, and protects the semantic roles.
The browser audit (`tests/browser-qa/design-consistency-audit.mjs`) verifies
320/390/768/1440, light/dark rendering, hover and focus states, keyboard
reachability, accessible names, contrast, 44px primary touch targets, welcome
copy, add-location validation/submit and connect-screen navigation.

Latest turquoise-brand result: 36 page views and 30 real interactions at
320/390/768/1440, including 390/1440 dark-mode welcome and admin views.
Primary controls render as `rgb(0, 201, 181)` with `rgb(0, 48, 45)` text at
6.86:1; keyboard focus renders a 2px solid `primary-950` outline. There was no
horizontal overflow, console/page error, CSP violation or unnamed control.
See `evidence/design-consistency-audit.json`.

## Known gaps

- Automated checks do not prove full WCAG 2.2 AA compliance; manual screen-reader,
  zoom/reflow and dark-mode review remain required for each new flow.
- Dense admin tables and future report/email surfaces still need their own
  focused interaction and accessibility review.
