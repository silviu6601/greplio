# Phase 4 Verification

Date: 2026-12-02. Branch: `refactor/ai-gbp-manager`.

## Acceptance result

The preserved connected location is automatically assessed into durable,
location-scoped facts; an evidence-based versioned plan identifies the next
needed customer action; scheduled work runs through the existing Horizon queue;
and customer requests use signed, expiring links. Phase 4 performs no external
Google modification.

Live preserved location:

- Location ID `72`, Harbor & Bean Coffee Co.
- `123 W Lake St, Chicago IL 60601, US`
- Google location identity
  `accounts/113955601912219533478/locations/9074792219385707227`
- Connection remains connected.

Three completed live assessments used the configured DeepSeek generation route:

| Trigger | Assessment | Estimated cost |
| --- | --- | ---: |
| manual | `f181dc65-a889-41a9-9894-89b72beab349` | `$0.002322` |
| scheduled/background | `d09a1455-116f-4906-b79f-1ebda0973b0c` | `$0.002357` |
| manual after browser confirmation | `b6b201f4-909e-4ca1-87d8-dea7ee3cd12f` | `$0.001757` |

Total estimated token cost: `$0.006436`. No provider invoice is available, so
this is clearly recorded as estimated rather than provider-confirmed. The
weekly-cadence equivalent is `$0.009296` per location per 30-day month.

## Business understanding

Provider-verified:

- business name;
- address;
- exact Google location ID.

Customer-confirmed through the signed request flow:

- primary category: Coffee shop;
- services: coffee and baked goods;
- hours: Monday-Friday 08:00-18:00, closed weekends;
- factual description;
- commitment to provide an authorized exterior photograph separately.

Explicitly unknown:

- website;
- review summary.

Each fact stores its source, source reference, observation/confirmation time,
verification status, location and freshness. Unknown information is not filled
by inference.

Active growth plan v3 contains one remaining action: obtain the real exterior
photograph. The separate upload criterion remains open; a written promise does
not mark the photo upload complete.

## Security and tenancy

- Assessment and request state is bound to tenant and location.
- Customer requests use signed URLs, expire, deduplicate and are scoped to
  authorized tenant recipients.
- GET is read-only. Completion requires POST plus CSRF.
- Submitted fields are intersected with the durable request allowlist.
- Verified provider identity cannot be replaced by AI hypotheses or arbitrary
  customer submissions.
- Paused and disconnected locations do not dispatch or run assessments.
- Unique jobs, bounded retries and two-hour stale-job recovery are tested.
- Reserved, settled, failed and expired paid operations count toward global AI
  budgets. Unknown pricing fails closed before provider execution.
- Phase 4 actions are requests or internal review only. There is no external
  Google write path.

## Functional verification

- Registry and seeder idempotency: covered by retained tests.
- Generic evaluation specifications: review replies and Business Manager.
- Approval, activation, rollback and conflicting-active-version guards:
  covered by tests and browser interaction evidence.
- Assessment queueing after connection and Horizon background execution:
  separately verified.
- Fact provenance, hypothesis protection and unknown handling: covered.
- Customer request dedupe, expiry semantics, allowlist, one-recipient
  completion, recipient cancellation and idempotence: covered.
- Location pause/resume and disconnect behavior: covered.
- No duplicate queued assessment; stale job recovery: covered.
- Prompt variables, versions and effective prompt composition: verified.
- Admin authorization and operational visibility: covered by PHPUnit and
  browser audit.

## Browser evidence

`evidence/phase4-business-manager-browser.json` records 18 views and 5 actual
interactions across 320, 390, 768 and 1440 px:

- customer manager state;
- signed request form and completion;
- Admin AI Brain Business Manager module;
- Admin Business AI Managers operations;
- proposal approval, activation and rollback;
- pause and resume restoration.

The audit recorded zero horizontal overflow, console errors, page errors and CSP
violations. Individual screenshots are under `screenshots/phase4-*.png`.

## Regression and build

- Full PHPUnit: 550 passed, 2,158 assertions.
- Focused final Phase 3/4 suite: 36 passed, 143 assertions.
- Pint: passed.
- Composer validation: passed.
- Vite production build: passed. The existing large blog-chunk warning remains.
- PHPStan/Larastan were not installed or run, per instruction.

## Evidence files

- `evidence/phase4-account-acceptance.json`
- `evidence/phase4-business-context.json`
- `evidence/phase4-growth-plan.json`
- `evidence/phase4-business-requests.json`
- `evidence/phase4-costs.json`
- `evidence/phase4-ai-prompts.json`
- `evidence/phase4-business-manager-browser.json`
- `evidence/phase4-runtime.txt`
- `evidence/phase4-tests.txt`
- `evidence/phase4-secret-scan.txt`
- `evidence/phase4-ALL-IMAGES.jpg`
- `evidence/phase4-BEFORE-AFTER.jpg`

## Remaining limitations

- bundle.social's verified channel contract does not provide GBP categories,
  hours, website, description, review totals or media inventory. Unsupported
  fields remain unknown and require customer confirmation or a future verified
  public-observation adapter.
- Phase 4 records customer information requests but does not send email/SMS
  campaigns. Actual authorized delivery and reminders remain future work.
- The photo request currently captures a customer instruction/commitment. A
  secure upload and media-intake workflow is not part of Phase 4.
- Recurring cost is an estimate from actual token usage and published rates;
  provider invoice reconciliation remains a later operational feature.
- Initial connection-queue behavior is proven in tests. The preserved live
  scheduled assessment proves background execution through the configured
  Horizon path.
