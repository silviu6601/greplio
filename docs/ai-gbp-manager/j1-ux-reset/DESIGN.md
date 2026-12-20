# Greplio J1 — public homepage and audit journey UX reset

Owner-directed design proposal (20 Dec 2026). Prototype data is clearly labelled
and is not genuine application output. This document is the implementer's design
record; independent visual and functional acceptance remain separate.

## Problem being fixed

- Generic SaaSykit marketing content and demo revenue figures on the homepage.
- An oversized purple hero and irrelevant SaaS developer testimonials.
- A stacked audit surface: hero search, a separate "Confirm this business" card,
  then a progress/report card appended below the hero.
- No visible four-step progression, no clear asynchronous state, and duplicate
  confirmation/action controls.

## Design principles

1. One primary step on screen at a time; no growing stack of prior forms.
2. One primary action per step. Secondary actions are visually quieter.
3. Greplio purple as a restrained accent on neutral whites and slate surfaces.
4. Real loading/empty/error/partial states driven by backend status, not timers.
5. Normal browser history and scroll; no document-bottom jumps or viewport traps.
6. Long business names wrap; autocomplete results stay inside the viewport.

## Homepage

- Eyebrow: "AI growth manager for Google Business Profile".
- H1: "Find out how to get more local customers from Google."
- Supporting copy explains the free audit discovers visibility gaps, relevant
  search demand, competitor pressure and profile/reputation issues.
- Two actions: primary "Get my free business audit" (opens the audit journey),
  secondary "Connect my Google Business Profile" (direct connected entry).
- Three honest capability sections: "What the free audit discovers", "What the
  AI Manager manages", "How it stays honest" (no invented testimonials, customer
  counts, revenue figures or ranking guarantees).

## Audit steps

| Step | Task | Primary action | Asynchronous behavior |
| --- | --- | --- | --- |
| 1 | Find your business | Continue | Debounced Google Places autocomplete, exact selection, compact identity summary, Change business |
| 2 | Review search focus | Analyze my business | Background keyword/demand discovery; editable recommended keywords and geographic area |
| 3 | Analyze | (auto-continue to report) | Real queued worker with durable audit id; AJAX polling of persisted stage states |
| 4 | View your growth report | Get started with Greplio | Dedicated result route; copy-link + PDF download; concise opening summary |

## Interaction model

- Step 1 search uses debounce, stale-response protection, keyboard navigation,
  loading, empty and recoverable error states. Selection shows name, address and
  category in one compact card. No second confirmation screen.
- Step 2 runs `DiscoverSearchFocusJob`. Livewire polls a persisted draft. Real
  keyword recommendations and dated demand appear as they become available. The
  owner can accept, remove, reorder or add keywords and adjust the locality.
- Step 3 runs the existing authoritative `BuildProspectReportJob` and polls the
  report's persisted `progress` stages. Determinate percentages are not shown
  because stage completion, not a timer, is the honest unit.
- Step 4 opens the existing standalone report route with copy-link and PDF.

## Mobile and accessibility

- 320/390/768/1440 verified; no horizontal overflow.
- Autocomplete dropdown constrained to the input column.
- 44px+ touch targets, visible focus, reduced-motion respected.
- Primary action always visible in the scrollable flow.

