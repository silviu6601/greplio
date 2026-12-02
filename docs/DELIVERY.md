# Delivery and independent review

This is the canonical delivery standard for every Greplio implementation stage.
`AGENTS.md` and `CLAUDE.md` reference this file.

1. Commit implementation, tests, migrations and documentation to
   `silviu6601/greplio` on the current approved feature branch. Stage explicit
   paths only.
2. Commit inspectable evidence to `silviu6601/dentalpostify-evidence` under a
   dedicated stage directory. Include actual outputs, screenshots, test/build
   results, provider usage, costs and meaningful failures.
3. Push both repositories and verify the remote commit equals the delivered
   local commit.
4. Never commit credentials, tokens, database dumps, private customer data or
   raw provider payloads containing secrets.
5. Provide a compact ZIP, preferably below 10 MB, with `ALL-IMAGES.jpg`,
   `SUMMARY.txt` and, when comparison is relevant, `BEFORE-AFTER.jpg` at root.
6. Keep detailed originals in GitHub as well as the ZIP.
7. Provide a working signed download URL, file size, SHA-256, ZIP integrity and
   secret-scan results. Download and verify the archive before delivery.
8. Report paid calls, external writes, cache clearing and remaining blockers.
9. A stage is not delivered until both repositories are pushed.
