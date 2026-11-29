# Backup Verification

Date: 2026-11-30.

## Artifacts

Backup root (outside Git): `/root/backups/greplio-phase0-2026-11-29/`

- `archive/greplio-all-refs.gitbundle` — git bundle of all 311 refs (52 MB).
- `archive/database-full.sql` — consistent MySQL dump of `greplio` +
  `greplio_testing_lv` (228 MB, 324 tables).
- `archive/env.live` — live `.env` copy (mode 600).
- `archive/browser-qa/` — QA browser auth state (mode 700).
- `archive/storage-app/` — uploads/private storage (1.4 GB).
- `archive/config/`, `archive/deploy/` — config, deployment, docker, scripts, routes.
- `archive/working-tree-diff.patch`, `archive/git-status.txt`, `archive/head-commit.txt`.
- `sha256sums.txt` — per-file SHA-256 (14,158 files).
- `greplio-phase0-2026-11-29.tar.gz.gpg` — AES-256 GPG-encrypted archive
  (1.62 GB), SHA-256 `59cecb8e...` recorded in `archive.sha256`.
- `.passphrase` — decryption key (mode 600), kept outside the archive and Git.

## Verification performed

1. `git bundle verify` — "The bundle records a complete history"; bundle hash sha1.
2. Cloned the bundle into an isolated directory; HEAD matched `e4e1985d` and
   `git fsck --no-dangling` reported no errors.
3. Decrypted the archive into an isolated directory; all key artifacts present.
4. Restored `database-full.sql` into scratch schemas
   `phase0_greplio` / `phase0_greplio_testing_lv`; table counts matched source
   (194 + 130) and row counts matched (tenants 58, users 21, locations 64,
   reviews 442, social connections 14). Scratch schemas were then dropped.

## What was intentionally excluded from Git

No credentials, database dumps, customer data, or unredacted `.env` content were
committed. The encrypted archive and passphrase live outside the repository.

## Not done / manual

- Off-host replication of the encrypted archive and passphrase is a manual step
  not possible to fully verify from inside this environment (see RISKS-AND-BLOCKERS.md).
