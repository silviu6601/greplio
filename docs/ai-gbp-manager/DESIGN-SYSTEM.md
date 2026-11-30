# Shared Greplio design system

Date: 2026-11-30. Implements the mandatory rules in
`UI-UX-PRINCIPLES.md`. This is an implementation note, not a competing spec.

## Canonical tokens — revised owner decision (implementation pending)

- Restore original installed SaaSykit public website, authentication and admin colors, logos and gradients using verified pre-recolor source; do not guess original values.
- Only customer dashboard primary buttons and relevant non-semantic icons use turquoise #00C9B5 (dark teal #00302D button text). Keep original SaaSykit typography, backgrounds, navigation, standalone links, inputs, focus styles, neutral secondary actions and semantic status/destructive colors.
- Scope the accent centrally to the dashboard's action components; do not globally override the Filament primary palette if that changes unrelated controls. Use the existing native components and shared stylesheet; no new framework or per-page color patches.
- Maintain existing semantic roles and accessibility checks. Verify the restored surfaces and dashboard accent in light/dark modes.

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
- Use meaningful, restrained native Heroicons with text labels where useful:
  plus for add, link for connect, arrow-path for reconnect, trash for remove,
  user-group for access, check for confirmations and link-slash for disconnect.
  Do not decorate obvious controls or rely on an icon alone for essential
  meaning.
- Customer touch targets are at least 44 CSS px where practical.
- Every visible interactive element must be exercised, including validation,
  navigation/result state and authorization. Provider writes are faked in tests.

## Verification

Update the existing DesignSystemTest to enforce the revised surface-specific palette, protect native SaaSykit colors outside the dashboard, check contrast for dashboard primary buttons/icons, and retain semantic role checks.
The browser audit (`tests/browser-qa/design-consistency-audit.mjs`) verifies
320/390/768/1440, light/dark rendering, hover and focus states, keyboard
reachability, accessible names, contrast, 44px primary touch targets, welcome
copy, add-location validation/submit and connect-screen navigation.

Historical global-turquoise verification (before revised owner decision): 36 page views and 30 real interactions at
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
