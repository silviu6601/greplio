# Greplio Location-Based Billing Audit

## What SaaSykit Billing Already Provides

What SaaSykit billing already provides:

- Subscription products, plans, plan prices, subscriptions, discounts, trials, invoices, and payment provider integrations.
- Payment provider abstractions for Stripe, Paddle, Lemon Squeezy, Polar, Creem, and Offline.
- SaaSykit admin resources for products, plans, prices, subscriptions, and provider data.
- Tenant subscriptions stored in `subscriptions` with `tenant_id`, `plan_id`, status, trial/end dates, quantity, provider ids, price type, and pricing details.
- `SubscriptionService` owns subscription creation, status checks, trials, changes, cancellation, and provider webhook updates.
- `TenantSubscriptionService` owns seat-based quantity sync and counts tenant users for SaaSykit seat plans.

## What Greplio Already Customized

- Greplio adds tenant-scoped `locations`, Google/business profile identities, DataForSEO review/profile syncs, Location SEO data, review requests, notifications, weekly reports, and demo/staging docs.
- Greplio uses Horizon queues for DataForSEO and SEO work, but billing was still inherited from SaaSykit subscription concepts.
- No Greplio-specific location entitlement layer existed before this change.

## Storage And Metadata

- Products are stored in `products`; `Product` has JSON `metadata`.
- Plans are stored in `plans`; `Plan` has `type`, `max_users_per_tenant`, trial fields, and provider relation data.
- Plan prices are stored in `plan_prices`; they include flat-rate, usage, and seat price fields.
- Subscriptions are stored in `subscriptions`; tenant subscriptions point to a plan and provider state.
- Product metadata exists and can store `max_locations`.
- Plan metadata does not currently exist, so the least invasive implementation reads `max_locations` from the subscribed product metadata.

## Subscription And Seat Handling Today

- Tenant active subscriptions are checked from local database records; no normal entitlement check needs a provider API call.
- Trial-like local states use `trial_ends_at` and `pending_user_verification`.
- Canceled or expired subscriptions should not grant new monitored locations.
- SaaSykit seat-based subscription quantity is user-seat based: `TenantSubscriptionService::calculateCurrentSubscriptionQuantity()` returns tenant user count for seat plans.
- `app:sync-seat-based-subscription-quantities` syncs user-seat quantities hourly.

## Why Greplio Must Not Use User Seats

Greplio pricing is based on monitored business locations, not users. Tenant users, team members, roles, invitations, and assignments are operational access controls. They must not increase subscription price or determine monitored location limits.
Greplio must not use user-seat count for billing limits.

## Location Creation Paths

- Dashboard manual create: `App\Filament\Dashboard\Resources\Locations\Pages\CreateLocation`.
- Resource entry point: `LocationResource`.
- Google-place onboarding: `App\Services\Greplio\LocationOnboardingService`, used by `AddLocationFromGoogle`.
- Existing locations can be viewed, edited, assigned, and reported on even when a tenant is over limit.
- Demo seeding and factories are test/staging helpers, not normal customer billing paths.
- No Greplio bulk location import path was found in the current app code.

## Existing Tests Around Billing

- SaaSykit plan/product/subscription resource smoke tests.
- Subscription service tests for max users, trials, plan changes, and provider behavior.
- Invitation tests enforce `max_users_per_tenant`; this remains user-access governance, not Greplio location billing.
- Location access/resource tests cover tenant/location scoping.

## Safest Implementation Plan

Safest implementation plan:

1. Keep SaaSykit checkout, payment providers, invoices, trials, discounts, and webhooks unchanged.
2. Use flat-rate SaaSykit subscription tiers.
3. Store Greplio `max_locations` in subscription product metadata.
4. Add a Greplio-only `LocationEntitlementService`.
5. Count only active tenant locations.
6. Ignore tenant user count for location billing.
7. Block new active monitored location creation when the limit is reached.
8. Allow admin override for operational recovery.
9. Do not delete or hide existing locations when a tenant is over limit.
10. Avoid payment provider API calls during entitlement checks.
11. The entitlement service makes no payment provider API calls.
