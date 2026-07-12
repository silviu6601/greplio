# Greplio Code + Database Snapshot

Snapshot: code-db-snapshot-before-rating-only-final-polish-20260712-1108

## Code

Git HEAD:

```
44f83d756dfb623a8c15dd3e13377e677a55874c
```

Backup branch:

```
backup/before-rating-only-final-polish-20260712-1108
```

Snapshot branch:

```
code-db-snapshot-before-rating-only-final-polish-20260712-1108
```

## Database Backup

Server path:

```
/root/backups/greplio-before-rating-only-final-polish-20260712-1108/database.sql.gz
```

SHA256:

```
9bf7c1541cc810b29bd438dba8446aaff81c39d6a83c19fc9958544299f831e6
```

## Code Archive Backup

Server path:

```
/root/backups/greplio-before-rating-only-final-polish-20260712-1108/greplio-code.tar.gz
```

SHA256:

```
3eadb90664a6cdedd8f7893833d44909c22616a52e8b77fd29a7d128f87daa31
```

## Restore Notes

To restore code:

```bash
git checkout code-db-snapshot-before-rating-only-final-polish-20260712-1108
```

To verify database backup:

```bash
gzip -t /root/backups/greplio-before-rating-only-final-polish-20260712-1108/database.sql.gz
sha256sum /root/backups/greplio-before-rating-only-final-polish-20260712-1108/database.sql.gz
```

To inspect dump ending:

```bash
zcat /root/backups/greplio-before-rating-only-final-polish-20260712-1108/database.sql.gz | tail -n 5
```

Do not commit database dumps, .env files, tokens, or customer data to Git.
