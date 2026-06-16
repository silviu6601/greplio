<?php

namespace App\Console\Commands;

use App\Constants\PaymentProviderConstants;
use App\Models\Currency;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\Greplio\Billing\LocationEntitlementService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

#[Signature('greplio:billing-readiness {--json : Emit machine-readable JSON} {--tenant= : Tenant id, uuid, domain, or name} {--product= : Product id, name, or slug filter} {--include-provider=0 : Include provider configured booleans only; never prints provider ids}')]
#[Description('Check Greplio location-based billing products, plans, provider data, and tenant entitlements without provider API calls.')]
class GreplioBillingReadinessCommand extends Command
{
    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * @var array<int, string>
     */
    private array $failures = [];

    public function handle(LocationEntitlementService $entitlements): int
    {
        $tenant = $this->tenant();
        $payload = $tenant === null
            ? $this->productPayload()
            : $this->tenantPayload($tenant, $entitlements);

        $payload['readiness_status'] = $this->status();
        $payload['warnings'] = $this->warnings;
        $payload['failures'] = $this->failures;
        $payload = $this->sanitizePayload($payload);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));

            return $this->failures === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line(json_encode($payload, JSON_PRETTY_PRINT));

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(): array
    {
        $products = $this->products();

        if ($products->isEmpty()) {
            $this->warnAbout('No Greplio subscription products found.');
        }

        $names = $products->pluck('name')->map(fn (string $name): string => strtolower($name))->all();

        foreach (['starter', 'growth', 'scale', 'enterprise'] as $tier) {
            if (! collect($names)->contains(fn (string $name): bool => str_contains($name, $tier))) {
                $this->warnAbout(ucfirst($tier).' product is missing.');
            }
        }

        return [
            'mode' => 'products',
            'include_provider' => $this->includeProvider(),
            'products' => $products->map(fn (Product $product): array => $this->productSummary($product))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantPayload(Tenant $tenant, LocationEntitlementService $entitlements): array
    {
        $subscription = $tenant->subscriptions()->with('plan.product')->latest('created_at')->first();
        $summary = $entitlements->summary($tenant);

        return [
            'mode' => 'tenant',
            'tenant' => [
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'name' => $tenant->name,
                'domain' => $tenant->domain,
            ],
            'subscription' => [
                'status' => $subscription?->status,
                'subscription_id' => $subscription?->id,
                'product_name' => $subscription?->plan?->product?->name,
                'plan_name' => $subscription?->plan?->name,
            ],
            'entitlement' => [
                'max_locations' => $summary['max_locations'],
                'current_location_count' => $summary['current_location_count'],
                'remaining_locations' => $summary['remaining_locations'],
                'can_add_location' => $summary['can_add_location'],
                'is_unlimited_or_enterprise' => $summary['is_unlimited_or_enterprise'],
                'reason' => $summary['reason'],
            ],
            'users_count_reference_only' => $tenant->users()->count(),
            'users_ignored_for_location_billing' => true,
            'note' => 'Users/seats are informational only and are ignored for Greplio monitored-location billing.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productSummary(Product $product): array
    {
        $maxLocations = $product->metadata['max_locations'] ?? null;
        $metadataValid = $this->validMaxLocations($maxLocations);

        if (! $metadataValid) {
            $this->warnAbout('Product '.$product->name.' has missing or invalid max_locations metadata.');
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'is_default' => (bool) $product->is_default,
            'max_locations' => $maxLocations,
            'max_locations_valid' => $metadataValid,
            'plans' => $product->plans->map(fn (Plan $plan): array => $this->planSummary($plan))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function planSummary(Plan $plan): array
    {
        if ((int) $plan->max_users_per_tenant !== 0) {
            $this->warnAbout('Plan '.$plan->name.' has Max Users Per Tenant set; Greplio location billing ignores users.');
        }

        $usdPrices = $this->monthlyUsdPrices($plan);
        $lemonProvider = $this->lemonProvider();
        $wrongOwnerData = $lemonProvider === null
            ? collect()
            : $plan->paymentProviderData->where('payment_provider_id', $lemonProvider->id);

        if ($usdPrices->count() !== 1) {
            $this->warnAbout('Plan '.$plan->name.' must have exactly one monthly USD PlanPrice.');
        }

        if ($wrongOwnerData->isNotEmpty()) {
            $this->warnAbout('Plan '.$plan->name.' has Lemon Squeezy provider data attached to the plan instead of a plan price.');
        }

        $priceSummaries = $usdPrices
            ->map(fn (PlanPrice $planPrice): array => $this->planPriceSummary($plan, $planPrice))
            ->values()
            ->all();

        $configured = collect($priceSummaries)->contains(fn (array $price): bool => $price['lemon_squeezy_variant_id_configured']);

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'type' => $plan->type,
            'interval' => $plan->interval?->slug ?? $plan->interval?->name,
            'active' => (bool) $plan->is_active,
            'visible' => (bool) $plan->is_visible,
            'max_users_per_tenant' => (int) $plan->max_users_per_tenant,
            'prices_exist' => $plan->prices->isNotEmpty(),
            'monthly_usd_plan_prices_count' => $usdPrices->count(),
            'lemon_squeezy_plan_level_provider_data_exists' => $wrongOwnerData->isNotEmpty(),
            'lemon_squeezy_provider_data_exists' => $configured,
            'lemon_squeezy_variant_id_configured' => $configured,
            'prices' => $priceSummaries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function planPriceSummary(Plan $plan, PlanPrice $planPrice): array
    {
        $lemonProvider = $this->lemonProvider();
        $providerData = $lemonProvider === null
            ? collect()
            : $planPrice->planPricePaymentProviderData->where('payment_provider_id', $lemonProvider->id);

        $duplicates = max(0, $providerData->count() - 1);
        $configured = $providerData->contains(fn ($data): bool => filled($data->payment_provider_price_id));

        if ((bool) $plan->is_active && (bool) $plan->is_visible && ! $configured) {
            $this->warnAbout('Plan price '.$planPrice->id.' for '.$plan->name.' is missing Lemon Squeezy variant data.');
        }

        if ($duplicates > 0) {
            $this->warnAbout('Plan price '.$planPrice->id.' for '.$plan->name.' has duplicate Lemon Squeezy provider data.');
        }

        return [
            'id' => $planPrice->id,
            'currency' => $planPrice->currency?->code,
            'type' => $planPrice->type,
            'price' => $planPrice->price,
            'lemon_squeezy_provider_data_exists' => $providerData->isNotEmpty(),
            'lemon_squeezy_variant_id_configured' => $configured,
            'lemon_squeezy_duplicate_provider_data_count' => $duplicates,
        ];
    }

    private function tenant(): ?Tenant
    {
        $identifier = $this->option('tenant');

        if (! filled($identifier)) {
            return null;
        }

        $tenant = Tenant::query()
            ->whereKey((string) $identifier)
            ->orWhere('uuid', (string) $identifier)
            ->orWhere('domain', (string) $identifier)
            ->orWhere('name', (string) $identifier)
            ->first();

        if ($tenant === null) {
            $this->failAbout('Selected tenant was not found.');
        }

        return $tenant;
    }

    /**
     * @return Collection<int, Product>
     */
    private function products()
    {
        $filter = $this->option('product');

        return Product::query()
            ->with(['plans.interval', 'plans.prices.currency', 'plans.prices.planPricePaymentProviderData', 'plans.paymentProviderData'])
            ->where(function (Builder $query): void {
                $query->where('name', 'like', '%Greplio%')
                    ->orWhere('slug', 'like', '%greplio%')
                    ->orWhereNotNull('metadata->max_locations');
            })
            ->when(filled($filter), function (Builder $query) use ($filter): void {
                $query->where(function (Builder $query) use ($filter): void {
                    $query->whereKey(ctype_digit((string) $filter) ? (int) $filter : 0)
                        ->orWhere('name', 'like', '%'.$filter.'%')
                        ->orWhere('slug', (string) $filter);
                });
            })
            ->orderBy('id')
            ->get();
    }

    private function monthlyUsdPrices(Plan $plan): \Illuminate\Support\Collection
    {
        $usd = Currency::query()->where('code', 'USD')->first();

        if ($usd === null || $plan->interval?->slug !== 'month' || (int) $plan->interval_count !== 1) {
            return collect();
        }

        return $plan->prices->where('currency_id', $usd->id)->values();
    }

    private function validMaxLocations(mixed $value): bool
    {
        if (is_string($value) && strtolower($value) === 'unlimited') {
            return true;
        }

        if (is_numeric($value)) {
            return (int) $value > 0;
        }

        return false;
    }

    private function lemonProvider(): ?PaymentProvider
    {
        static $provider = false;

        if ($provider === false) {
            $provider = PaymentProvider::query()->where('slug', PaymentProviderConstants::LEMON_SQUEEZY_SLUG)->first();
        }

        return $provider;
    }

    private function includeProvider(): bool
    {
        return filter_var($this->option('include-provider'), FILTER_VALIDATE_BOOL);
    }

    private function warnAbout(string $message): void
    {
        $this->warnings[] = $message;
    }

    private function failAbout(string $message): void
    {
        $this->failures[] = $message;
    }

    private function status(): string
    {
        if ($this->failures !== []) {
            return 'fail';
        }

        return $this->warnings === [] ? 'pass' : 'warning';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        foreach (collect(Arr::dot(config('services')))->filter(fn (mixed $value, string $key): bool => is_string($value) && filled($value) && strlen($value) > 5 && str($key)->contains(['key', 'secret', 'password', 'token'])) as $secret) {
            $encoded = str_replace((string) $secret, '[redacted]', $encoded);
        }

        return json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    }
}
