# Greplio UI/UX System

Step 24F — Product-Wide UI/UX Consistency + Mobile Quality V1

This is the shared **design grammar** for the Greplio customer dashboard. It is
deliberately small. Consistency here means "one predictable way to express the
same kind of thing", not "every page looks identical".

Reference implementation:

- Shared help: `app/Filament/Dashboard/Support/HasPageHelp.php`
- Help trigger: `resources/views/filament/dashboard/support/inline-help-trigger.blade.php`
- Action hierarchy: `app/Filament/Dashboard/Support/GreplioActionStyle.php`
- Theme: `resources/css/filament/dashboard/theme.css` + `resources/css/colors.css`
- Panel color: `Color::Teal` (`app/Providers/Filament/DashboardPanelProvider.php`)

---

## 1. Color tokens

CURRENT_PRIMARY_COLOR_TOKEN: Filament panel color `primary` → `Color::Teal`,
exposed at runtime as `--primary-50 … --primary-950`.

Important implementation rule discovered in this step:

- Filament components (`fi-btn`, `fi-link`, badges) consume `--primary-*` and
  therefore render the **Teal** panel color.
- The Tailwind `@theme` palette in `resources/css/colors.css` defines
  `--color-primary-*` as an older purple ramp. Raw utilities such as
  `text-primary-600` resolve to that purple ramp, which is **not** the panel
  color.
- **Rule:** for non-button text/icons that must use the panel color, use
  Filament's color utilities (`fi-color-primary` + `text-custom-600` /
  `dark:text-custom-400`). Do not use raw `text-primary-*` for brand-colored
  text.

| Semantic | Token | Where |
| --- | --- | --- |
| PRIMARY / BRAND | `fi-color-primary` + `text-custom-600`, `fi-btn-color-primary`, `color('primary')` | CTAs, brand links, active state |
| SECONDARY | `GreplioActionStyle::secondary()` → `color('gray')` | supporting actions |
| TERTIARY | `GreplioActionStyle::tertiary()` → `color('gray')` | utility/navigation actions |
| SUCCESS | Filament `success` (`color('success')`, `->success()`) | active / healthy / complete / published |
| WARNING | Filament `warning` (`color('warning')`) | needs attention, blocked, overdue |
| DANGER / CRITICAL | Filament `danger` (`color('danger')`, `GreplioActionStyle::danger()`) | destructive + critical only |
| INFO | Filament `info` (`color('info')`) | informational / AI-prepared |
| NEUTRAL | `gray` | inactive / historical / not configured |

Rules:

- Never introduce a new hex color in a dashboard view.
- Never make red perform a non-destructive action.
- Never rely on color alone: every status also carries text or an icon.

---

## 2. Page header

PAGE_HEADER_PATTERN: render every product page inside
`<x-filament-panels::page>`. Filament then renders exactly one `<h1>` from
`getTitle()`, the subtitle from `getSubheading()`, and the header actions.

Rules:

- one H1 per page; the H1 matches the navigation label
- `getTitle()` is only overridden to keep the H1 aligned with the nav label
- no page-level custom header styling
- no duplicate page title inside the content body

SUBTITLE_PATTERN: `getSubheading()` returns one sentence that answers
"what can I do here?", in customer language. Never name internal services,
providers or debug concepts.

---

## 3. "How it works?" standard

HOW_IT_WORKS_PATTERN:

```php
use HasPageHelp;

protected string $pageHelpKey = 'reviews';

public function getSubheading(): string|Htmlable|null
{
    return $this->subheadingWithHelp(__('One customer-facing sentence.'));
}
```

Rules:

- one treatment only: inline link after the subtitle, question-mark icon,
  opens the shared `page-help-modal`
- link is styled with the panel color (`fi-color-primary`,
  `text-custom-600`, `dark:text-custom-400`) — no hardcoded blue
- help content lives in the `HasPageHelp` registry, one entry per page key
- do not add help to a page where it adds no value (e.g. simple account lists)
- do not put long explanatory prose at the top of a page

---

## 4. Buttons and action hierarchy

Use `GreplioActionStyle` and Filament native colors.

| Level | Meaning | Implementation |
| --- | --- | --- |
| PRIMARY | the one main positive action of the page | `GreplioActionStyle::primary()` / `CreateAction::make()` |
| SECONDARY | supporting, non-destructive | `GreplioActionStyle::secondary()` |
| TERTIARY | low priority utility/navigation | `GreplioActionStyle::tertiary()` |
| DANGER | destructive only | `GreplioActionStyle::danger()` / `DeleteAction::make()` |

Rules: one strongest CTA per header; no invented CTA colors; no five equally
prominent buttons; bulk/table actions follow Filament conventions.

---

## 5. Sections, cards and manager blocks

SECTION_PATTERN: white card, `rounded-lg`/`rounded-xl`, `border-gray-200
dark:border-gray-800`, `bg-white dark:bg-gray-900`, `p-4`/`p-5`, section heading
`text-base font-semibold text-gray-950 dark:text-white`, supporting copy
`text-sm text-gray-500 dark:text-gray-400`.

Manager/intelligence blocks (Reviews, Google Posts, Dashboard) keep their
existing grammar: status → what Greplio found → what Greplio prepared → what
needs you → what happens next. Only pages that already use this concept should
use it.

---

## 6. Tables

TABLE_PATTERN: native Filament tables only.

- search, filters, bulk actions, pagination: Filament defaults
- status: badge with a semantic color + text
- row actions: `ActionGroup` labelled "Actions"
- empty state: `emptyStateHeading` + `emptyStateDescription` that explains
  WHAT is missing, WHEN it will appear, and the NEXT step
- no custom table CSS unless a documented defect requires it

---

## 7. Empty states

EMPTY_STATE_PATTERN: heading + one sentence of state, and a next step where a
natural action exists. Empty is described as normal when it is normal (e.g.
"No invitations yet"). No decorative artwork, no alarming language.

---

## 8. Forms and configuration

- Filament native fields; no unnecessary custom controls
- one clear column for create/edit forms unless a grid has a real reason
- labels are scoped when similar concepts collide (Workspace role vs Location
  access level)
- help text is short and about the field, not the implementation
- primary save action follows Filament conventions

---

## 9. Mobile and responsive contract

Verified viewports: 1440×900 (desktop), 1280×800 (small laptop), 768×1024
(tablet), 390×844 (mobile), 360×800 (small mobile).

MOBILE_PATTERN:

- no page-level horizontal overflow at any width
- page header: title first, subtitle wraps, help link reachable, primary action
  obvious
- cards stack; importance order preserved
- tables use Filament's responsive/scroll behaviour; individual tables may
  scroll inside their own container, never the page
- row actions remain tappable
- modals/slide-overs keep reachable footers and scrollable content

MEASURED RESULT (Step 24F): 40/40 destinations load at 390×844 with zero
page-level horizontal overflow and zero failed captures.

---

## 10. Accessibility

- buttons are real buttons/links with accessible names
- icon-only controls carry a label or tooltip
- focus states are preserved (Filament defaults; do not remove outlines)
- headings are semantic (one H1 per page)
- color is never the only state signal
- touch targets remain usable at 360px

No WCAG certification is claimed.

---

## 11. KISS rules

No decorative gradients, no oversized hero sections, no animation for its own
sake, no extra cards to fill space, no one-off styles. "State of the art" here
means clear, predictable, fast, responsive, accessible, polished.
