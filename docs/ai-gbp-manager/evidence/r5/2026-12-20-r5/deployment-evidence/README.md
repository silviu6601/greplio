# Deployment evidence

Shared DEV deployment could not be established in this environment.

- `dev.greplio.com` resolves to Cloudflare; there is no SSH origin, deployer
  inventory entry, or authorized key available to the local workspace.
- No authoritative served backend revision endpoint is reachable, so no
  deployed SHA is claimed.
- Local `greplio_clean` database was used as functional QA only. The R4.1
  migrations (`2026_12_20_000001` through `000005`) are applied forward-only
  locally.

This remains an external launch gate and is recorded in BACKLOG.md.
