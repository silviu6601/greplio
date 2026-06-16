# Greplio Location-Based Pricing

Billing is based on monitored locations, not users. Users/team members do not increase subscription price, and SaaSykit seat-based billing is intentionally not used for Greplio location limits.

In the tenant dashboard, Orders, Subscriptions, and Payments are grouped under `Billing` below `Settings`. The group is for customer billing records and plan management; it does not change Greplio's monitored-location entitlement model.

## MVP Tiers

- Starter: up to 5 locations, $1,500/month
- Growth: up to 15 locations, $2,500/month
- Scale: up to 30 locations, $4,000/month
- Enterprise: 30+ locations, custom

Future optional model: $750 base + $75-$100 per location/month.

## Current Billing Design

- Use normal SaaSykit flat-rate subscription products/plans.
- Store Greplio entitlement metadata on the subscription product:
  - `max_locations=5`
  - `max_locations=15`
  - `max_locations=30`
  - `max_locations=unlimited` or `enterprise=true`
- Enforce limits in Greplio application code through `LocationEntitlementService`.
- Lemon Squeezy/payment-provider configuration remains managed through SaaSykit admin resources.
- SaaSykit roles, users, teams, invitations, and permissions remain access controls only.
- Tenant owner dashboard visibility is role/permission based, not seat-count based. A paid owner should keep Greplio MVP navigation even when there are zero locations and no explicit location assignments.
- Customer-facing documentation should continue to explain that plans are based on monitored locations, not users, whenever pricing or navigation changes.

## Admin Setup Runbook

1. Create subscription product: `Greplio Reputation Operations`.
2. Create plans:
   - Starter
   - Growth
   - Scale
   - Enterprise/custom if supported by the current sales flow
3. Add monthly prices:
   - Starter: $1,500/month
   - Growth: $2,500/month
   - Scale: $4,000/month
   - Enterprise: custom/manual
4. Add yearly prices later if desired.
5. Add plan features visible on pricing/checkout pages.
6. Add product metadata:
   - Starter product: `max_locations=5`
   - Growth product: `max_locations=15`
   - Scale product: `max_locations=30`
   - Enterprise product: `max_locations=unlimited` or `enterprise=true`
7. Configure Lemon Squeezy variants/provider ids through SaaSykit provider data.
8. Keep tenancy settings:
   - multiple active subscriptions off unless intentionally needed
   - tenant-specific roles off unless intentionally needed
   - teams/invitations on if needed
9. Test checkout in provider sandbox/test mode.
10. Verify webhook subscription activation.
11. Verify the tenant can add only the allowed number of monitored active locations.

## Empty Staging Billing Baseline

If the staging DB is empty and no backup/snapshot exists, recreate the minimum billing records without destructive commands:

- Products:
  - `Greplio Starter`, metadata `max_locations=5`
  - `Greplio Growth`, metadata `max_locations=15`
  - `Greplio Scale`, metadata `max_locations=30`
  - `Greplio Enterprise`, metadata `max_locations=unlimited`
- Plans:
  - monthly flat-rate Starter/Growth/Scale active and visible
  - monthly flat-rate Enterprise active and hidden/contact-sales
  - `max_users_per_tenant=0`
- Prices:
  - Starter `1500` USD/month
  - Growth `2500` USD/month
  - Scale `4000` USD/month
  - Enterprise hidden/custom unless configured

After rebuild, run `php artisan greplio:billing-readiness --json`. Configure Lemon Squeezy variant IDs manually in SaaSykit admin; do not seed or print provider secrets.

## Readiness Checks

After creating products, plans, prices, and Lemon Squeezy provider data, run:

```bash
php artisan greplio:billing-readiness
```

After checkout/webhook activation, verify a tenant entitlement:

```bash
php artisan greplio:billing-readiness --tenant=TENANT
```

Use `--json` for CI or staging logs. The command reports provider setup as yes/no only and does not call Lemon Squeezy APIs.

## Notes

- Existing locations above a limit are not deleted.
- Over-limit tenants can continue viewing existing locations.
- Adding new active monitored locations is blocked until the plan is upgraded or sales/admin resolves the account.
