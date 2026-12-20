# R5.1 limitations and open gates

## Externally blocked

- Shared DEV deployment (`https://dev.greplio.com`): the DNS endpoint is served
  through Cloudflare and no deployer/SSH origin credential was available in
  this environment. Backend revision, migrations, worker restart and an
  authenticated DEV Weekly Summary could not be established. No production
  change was attempted.
- Stripe test checkout: the local database has no configured Greplio AI Manager
  product/plan/price or Stripe test credentials, so the checkout, webhook
  ordering/duplication and reconciliation lifecycle could not be exercised
  end-to-end. Deterministic entitlement behavior is covered by fixtures.
- Visual acceptance: this implementation environment has no image-input vision.
  Screenshots can be captured but not inspected here; a vision-capable reviewer
  is required before visual acceptance.
- Live provider refetch: retained genuine DataForSEO observations were reused
  for the report-presentation correction. No paid scans were repeated, in line
  with the review instruction not to repeat paid scans for a cosmetic defect.

## Partially verified

- Owner-facing monthly HTML/PDF page, weekly and monthly Mailpit digests, and
  the complete R4 browser journeys (reviews, content, photos, guard, review
  growth downloads) are not yet proven through a real authenticated browser in
  this package.
- Weekly provider refresh remains environment-disabled (`weekly_manager.provider_refresh_enabled=false`);
  due operations are recorded as deferred, which is honest but is not completed
  external work.
- Monthly growth focus uses retained scored opportunities; a fresh
  DataForSEO keyword-demand refresh for this cycle was not performed.

## Deferred (not defects)

- Visual polish, report density and additional accessibility passes remain for
  the scheduled integration/quality phase.
