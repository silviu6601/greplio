# Current State

Date: 2026-11-30. Reflects the local working tree at
`greplio/original-product-evolution` (`e4e1985d`), which is the most advanced
implementation found and is not pushed to GitHub.

## Repository topology

| Ref | Commit | Notes |
| --- | --- | --- |
| local `greplio/original-product-evolution` | `e4e1985d` | Latest; 556 commits ahead of the refactor base; unpushed |
| `origin/refactor/ai-gbp-manager` | `800d9bf8` | 4 spec docs on top of `51135bfc` |
| `backup/pre-ai-manager-latest-2026-11-29` | `51135bfc` | "Simplify Google Business connection UX" |
| `backup/pre-ai-manager-main-2026-11-29` / `origin/main` | `34e12179` | GitHub default |
| `backup/pre-ai-manager-2026-11-29` | `1c0579ea` | DataForSEO review provider baseline |

Merge-base of local HEAD and the refactor branch is `51135bfc`.

## Application

- Laravel 13.12.0 on PHP 8.5.4; Filament 5, Livewire 4, Tailwind 4, Horizon 5.
- Stack is the SaaSykit Tenancy fork (`upstream = saasykit/saasykit-tenancy`).
- App is heavily customized with 511 Greplio service classes and 121 Greplio
  console commands, spanning review sync/replies, DataForSEO, bundle.social,
  Google Business Profile, local SEO, content, reports, notifications, agency,
  billing, and an autonomous marketing platform.

## Working tree

The working tree is dirty but only under `storage/logs` (deleted and modified
tracked log files plus newer untracked log files). No application source files
have uncommitted changes relevant to this audit.

## Database

- MySQL 8.4.13 at 127.0.0.1:3306.
- `greplio`: 194 tables, 236 applied migrations.
- `greplio_testing_lv`: 130 tables, 171 applied migrations.
- Production-looking tenants/locations/reviews are present (see DATABASE-AUDIT.md).

## Environment

The live `.env` is untracked and contains active provider configuration. See
ENVIRONMENT-AUDIT.md for the sanitized key inventory.
