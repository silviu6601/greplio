# Greplio paid pilot — internal runbook (paid pilot, Lemon Squeezy checkout)

Billing is the existing canonical SaaSykit flow: pricing → Lemon Squeezy checkout → webhook →
subscription → entitlements. Do not create duplicate products or prices.

## 0. Before you start

```bash
php artisan greplio:pilot-readiness --tenant=<uuid> --by-location
php artisan greplio:backup-health
php artisan greplio:delivery-health
```

Target: `OVERALL: READY` (or `NEEDS_ACTION` with only customer-side items left, e.g. "connect Google").

## 1. Create / activate the customer workspace

1. Customer registers (or you create the workspace and invite the owner).
2. `Tenant` is live (`go_live_state=live`), one workspace per pilot customer.
3. Set the workspace timezone (or leave one location's timezone as the fallback).

## 2. Add up to five locations

1. Dashboard → Locations → `add-from-google` (preferred) or manual create.
2. Confirm each location shows **Monitored** (review + profile sync evidence).
3. Re-run `greplio:pilot-readiness --tenant=<uuid> --by-location` until MONITORING is READY (all locations fresh within 30h).

## 3. Verify monitoring

```bash
php artisan greplio:monitoring-health --tenant=<numeric-id>
php artisan greplio:advanced-monitoring-health --tenant=<numeric-id>
```

Review import and profile snapshots must both be fresh; investigate any stale location before the first invoice.

## 4. Assign the responsible person

Dashboard → Team → assign the primary owner per location (receives alerts/tasks/reports) and set the workspace default owner.

## 5. Confirm notification preferences

Dashboard → Notifications → "Use recommended defaults", then confirm with the customer which channels they want. In-app works out of the box; email/SMS only after the customer approves a recipient.

## 6. Configure Review Requests (if included in the deal)

Dashboard → Review Requests → sending settings (channel, from, footer, compliance acknowledgement) → templates → first campaign preview. Never send a real request during onboarding without the customer's approval.

## 7. Connect Google publishing (only if the customer authorizes it)

1. Customer clicks **Connect Google** and authorizes the location(s).
2. Greplio verifies the destination (status `verified`) for that location.
3. Only then do replies/posts become publishable (the global write gate stays closed until an operator opens it for that tenant).
4. Human test sequence: connect → verify → approve one prepared reply → controlled real publish → verify on Google.

## 8. Verify first value

Confirm persisted evidence exists: imported reviews, profile facts, at least one prepared reply draft, and (usually) one grouped customer issue.

## 9. Open the first Executive Business Review

```bash
php artisan greplio:executive-review:generate --tenant=<uuid> --window=both --no-notify
```

Read it with the customer: what changed, what Greplio handled, what needs them, what is ready.

## 10. Begin the paid pilot

1. Send the customer `/pricing` and have them complete the Lemon Squeezy checkout (Greplio Starter).
   Lemon Squeezy creates the subscription, transaction and invoice automatically.
2. Confirm the subscription is active (Admin → Subscriptions) and entitlements resolve (Admin → Plans).
2. Weekly: confirm monitoring health + failed-job count.
3. Monthly: generate the Executive Business Review and review it with the customer.

## Daily operations (5 minutes)

```bash
php artisan greplio:backup-health      # fresh backup + restore verification
php artisan greplio:delivery-health    # mail transport + queue + last email
php artisan horizon:status             # workers running
php artisan greplio:pilot-readiness --tenant=<uuid>
```

Escalate to engineering when: FAILED_JOBS > 0 in the last 24h, BACKUP not fresh, DISK < 15% free, or GOOGLE_PUBLISHING flips to BLOCKED for a paying customer.
