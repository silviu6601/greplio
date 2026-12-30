# Development agent independence

Owner rule, 30 December 2026. Greplio must remain fully independent of any specific development
agent or development AI provider. The project must be developable, maintainable, debuggable, testable
and extendable with Claude Code (Claude models or DeepSeek V4 Pro) or Codex (DeepSeek V4 Pro), and the
owner must be able to switch agents at any time without losing progress or changing architecture.

## Decision

1. `AGENTS.md` is the single authoritative project instruction source. `CLAUDE.md` and `CLAUDE.MD` are
   Git-tracked symlinks to `AGENTS.md`, so every coding agent reads the same instructions.
2. `.agents/skills/` is the single canonical skill source. `.claude/skills/` contains only symlinks to
   the matching `.agents/skills/` entries, so Claude Code and Codex see identical, current skills
   (project skills `greplio-*`, `playwright-cli`, and the Laravel/Filament/Tailwind/Socialite/Horizon
   skills).
3. One master implementation plan: `MASTER-ROADMAP.md`. One checkpoint register:
   `RELEASE-CHECKPOINTS.md`. One feature tracker: `FEATURE-ROADMAP.md` (Growth Audit vNext tracker).
4. MCP integrations are declared per agent and expose only the shared Laravel Boost MCP
   (`php artisan boost:mcp`): `.mcp.json` and `.claude/settings.local.json` for Claude Code, and
   `.codex/config.toml` for Codex. Greplio runtime AI settings are never exposed through these files.
5. Development-agent AI configuration (which model Claude Code or Codex runs on) is separate from
   Greplio's runtime AI policy. The application AI Brain uses DeepSeek V4.1 Flash; OpenAI is reserved
   for actual image generation; application model, provider and prompt changes require explicit owner
   approval. Coding agents must never silently change application model routing.
6. Project state lives in the repository, never in a development agent's private conversation history.
   Completed work, open tasks, blockers, test results and the exact next step are recorded in
   `RELEASE-CHECKPOINTS.md`; architectural decisions are recorded here and in `DECISIONS.md`.

## Inspection result (30 December 2026)

- `CLAUDE.md` and `CLAUDE.MD` already resolved to `AGENTS.md` (Git mode 120000 symlinks). Kept as-is.
- Skills were physically duplicated in five locations (`.agents`, `.claude`, `.cursor`, `.junie`,
  `.github/skills`). The duplicated Laravel-family files were byte-identical, but only `.agents/skills`
  carried the project-specific `greplio-*` skills; Claude Code saw only `greplio-real-test`.
  Fixed by making `.claude/skills/` mirror `.agents/skills/` through symlinks. `.cursor`, `.junie` and
  `.github/skills` are retained as legacy duplicates and are not part of the Claude Code/Codex
  interchange contract.
- No Claude Code hooks were present. `.githooks/pre-commit` is the shared secret check and is
  agent-neutral.
- `.claude/settings.local.json` and `.codex/config.toml` only enable the shared Laravel Boost MCP; no
  Greplio runtime AI configuration is duplicated there.
- `AGENTS.md` previously stated a Codex-only development setup and a Codex-specific completion
  workflow. Made agent-neutral.

## Handoff verification

A fresh agent (Claude Code or Codex) can continue from the repository alone:

- `CLAUDE.md` resolves to `AGENTS.md`.
- Every entry under `.claude/skills/` resolves to the matching `.agents/skills/` entry.
- `MASTER-ROADMAP.md`, `RELEASE-CHECKPOINTS.md` and `FEATURE-ROADMAP.md` are plain, committed Markdown
  and do not reference any agent's private session.
- The MCP boundary is shared only through Laravel Boost; no agent-specific runtime AI settings leak
  into the repository.
