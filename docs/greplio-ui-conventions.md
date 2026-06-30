# Greplio UI Conventions

Greplio tenant dashboard UI should reuse Filament and local SaaSykit patterns before adding page-specific styles. SaaSykit public Blade components are useful references for headings, button links, pills, layouts, and reusable sections, but most tenant dashboard screens should remain Filament-native so Livewire forms, tables, validation, actions, and authorization continue to behave consistently.

Maintenance rule: when a Greplio UI change alters navigation, actions, table columns, labels, empty states, modal workflows, safety wording, or permission visibility, update this document and `docs/greplio-technical-reference.md` in the same change set.

## Component Reuse

- Prefer Filament fields, sections, tables, actions, filters, and modals inside the tenant dashboard.
- Reuse local SaaSykit Blade components for public/auth/marketing surfaces, not as a forced replacement for Filament dashboard controls.
- Use `App\Filament\Dashboard\Support\GreplioActionStyle` for Greplio-specific Filament action hierarchy when a page needs explicit primary, secondary, tertiary, or danger styling.
- Do not add one-off CSS when Filament color, action, section, or field APIs can express the same hierarchy.

## Buttons And Actions

- Primary actions are reserved for the main screen action: `Add Location`, `Save Location`, `Create Review Request`, `Save`, `Create`, or a real send/start action.
- Secondary actions support the main workflow: `Save and add another location`, `Download Sample CSV`, `Review Sending Settings`, `Add manually`, `View details`, and `Manage settings`.
- Tertiary actions are low-priority navigation: `Cancel`, `Back`, `Learn more`, and `More actions`.
- Danger actions are destructive only: `Delete`, `Bulk delete`, `Remove`, and destructive archive actions.
- Header utilities should be secondary when the page has a primary form save/create action.
- Avoid multiple dominant primary buttons on one screen unless one action is clearly the main workflow.

## Inputs And Forms

- Use Filament `TextInput`, `Select`, `DateTimePicker`, `Textarea`, `FileUpload`, toggles, and validation styles whenever possible.
- Labels should be short and direct.
- Helper text should be one short sentence.
- Move long explanations into callouts, compact info boxes, or short tooltips.
- Placeholders should be subtle and useful.
- Disabled and readonly fields should look intentionally inactive.
- Search fields can be larger when search is the first required action.
- Textareas should use a consistent row count and not crowd adjacent controls.
- File uploads should keep existing Filament/SaaSykit styling and must not bypass existing import behavior.

## Tooltips

- Use small question-mark or built-in Filament tooltips for optional context.
- Do not hide critical instructions in tooltips.
- Keep tooltip text short.
- Avoid tooltip clutter on every field.

## Destructive And Bulk Actions

- Destructive row actions and bulk actions must use danger styling.
- Destructive actions must require confirmation.
- Bulk delete labels should use `Delete selected records?`, except notifications, which use `Delete selected notifications?`.
- Bulk delete must remain permission-aware and tenant/location-scoped.
- Read-only/member users must not get destructive actions unless explicitly granted by policy.

## Customer-Safe Wording

Use:

- `Google result`
- `Google profile data`
- `Google monitoring`
- `review monitoring`
- `SEO suggestions`
- `Add Location`
- `Save Location`

Avoid in normal customer UI:

- `DataForSEO`
- `provider task`
- `sync run`
- `Place ID`
- `real Place ID`
- `Business Profile Snapshot`
- `Profile Sync`
- `internal payload`
- `provider debug`

Admin/debug-only actions may still use internal wording when hidden from normal tenant users.
