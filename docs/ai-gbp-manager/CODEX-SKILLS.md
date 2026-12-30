# Greplio Codex skills

Skills live under `.agents/skills/` and are discovered by Codex through the project skill
root. Each skill is concise and references permanent documents instead of duplicating them.
`.claude/skills/` symlinks to the same `.agents/skills/` entries, so Claude Code reads the identical
current skills (see `AGENT-INDEPENDENCE.md`).

| Skill | Activate when | Key references |
| --- | --- | --- |
| greplio-product | Product scope, messaging, owner journey or design decisions | MASTER-ROADMAP, COMMUNICATION-PRINCIPLES, UI-UX-PRINCIPLES |
| greplio-implementation | Editing Laravel/Livewire/Filament code or tests | AGENTS.md, DELIVERY-PROOF.md |
| greplio-browser-qa | Exercising the real app in a browser | playwright.config.ts, tests/e2e |
| greplio-visual-review | Inspecting screenshots and scoring visual quality | VISUAL-ACCEPTANCE.md |
| greplio-business-intelligence | Keyword/ranking/competitor/opportunity logic | DETERMINISTIC-AUDIT-RULE-CATALOGUE |
| greplio-dataforseo | Provider integration, budget and cost control | DATAFORSEO-JSON-FIELD-INVENTORY |
| greplio-provider-verification | OAuth, connection status, profile diff safety | CUSTOM-OAUTH-ONBOARDING |
| greplio-ai-evaluation | AI prompts, models, evaluation and rollback | ADMIN-AI-BRAIN.md |
| greplio-regression | Retained-data regression testing | REGRESSION-LIBRARY.md |
| greplio-evidence | Packaging and validating delivery evidence | DELIVERY-PROOF.md, QA-COMMANDS.md |
| greplio-feature-contract | Frozen feature contracts, registry/coverage matrix, delivery gate, real-business lab | FEATURE-DELIVERY-CONTROL.md, feature-inventory/ |
| playwright-cli | Interactive browser automation with the official CLI | installed by `@playwright/cli` |

## Discovery proof

Run `npm run qa:doctor`. The doctor command lists the discovered skill directories and the
installed tool versions. Skills were invoked during this package by following the
greplio-product, greplio-implementation, greplio-browser-qa, greplio-visual-review and
greplio-evidence responsibilities described above.

## Rules

- Read the full `SKILL.md` before taking task actions when a skill is triggered.
- Do not build unnecessary autonomous agents.
- Do not let a skill override explicit owner decisions in `AGENTS.md`.
