# R4.1 limitations

## External blockers

- **R4.1-01 DEV deployment.** `dev.greplio.com` resolves only to Cloudflare
  (no SSH origin configured in this environment), so the four new migrations
  could not be applied to the shared DEV deployment or a served backend SHA
  independently established. The same migrations were applied forward-only to
  the local `greplio_clean` development database. No production change was
  attempted. Blocked on provisioning the DEV server/credentials (already in
  `BACKLOG.md`).
- **NeoQRcode review destination.** No verified Google `place_id` exists in the
  retained Bundle.social snapshot, so the Review Growth page for NeoQRcode
  correctly remains empty. Review materials were instead generated for an
  isolated QA location that carries Radiant's independently confirmed public
  `place_id` (`ChIJgaWi-H21RIYRSO43JeIAhSY`).

## Evidence classification

- Radiant 10x10 baseline and follow-up: REAL PUBLIC PROVIDER DATA (two genuine
  separate DataForSEO Maps scans, same configuration, same day).
- Content and review-reply drafts: REAL AI GENERATION (DeepSeek Flash through
  the centralized AI Brain) using the isolated simulated connected Radiant
  location. The location connection is SIMULATED; the generated text itself is
  real AI output.
- Review-reply inputs: SYNTHETIC QA FIXTURE (clearly labelled; no public or
  connected-provider reviews were available for NeoQRcode).

## Not completed in this bounded pass

- Browser-driven visual acceptance at 320/390/768/1440 for the new surfaces.
  No vision-capable reviewer is available in this environment, so visual
  acceptance remains pending independent review. Automated screenshot
  generation was not equated with visual inspection.
- Full browser journey for the new photo upload page; the secure scoped upload
  link, expiry and single-use behavior are covered by feature tests, but the
  live browser capture was not repeated this pass.
