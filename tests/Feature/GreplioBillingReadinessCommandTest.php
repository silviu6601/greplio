<?php

namespace Tests\Feature;

use App\Constants\PaymentProviderConstants;
use App\Constants\PlanType;
use App\Constants\SubscriptionStatus;
use App\Models\Currency;
use App\Models\Location;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPaymentProviderData;
use App\Models\PlanPrice;
use App\Models\PlanPricePaymentProviderData;
use App\Models\Product;
use App\Models\Subscription;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class GreplioBillingReadinessCommandTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $planIds = Plan::query()
            ->whereHas('product', fn ($query) => $query->where('name', 'like', 'Greplio%')->orWhere('slug', 'like', 'greplio%'))
            ->pluck('id');
        $planPriceIds = PlanPrice::query()->whereIn('plan_id', $planIds)->pluck('id');

        Subscription::query()->whereIn('plan_id', $planIds)->delete();
        PlanPaymentProviderData::query()->whereIn('plan_id', $planIds)->delete();
        PlanPricePaymentProviderData::query()->whereIn('plan_price_id', $planPriceIds)->delete();
        PlanPrice::query()->whereIn('id', $planPriceIds)->delete();
        Plan::query()->whereIn('id', $planIds)->delete();
        Product::query()->where('name', 'like', 'Greplio%')->orWhere('slug', 'like', 'greplio%')->delete();
    }

    public function test_command_exists_with_description(): void
    {
        $command = Artisan::all()['greplio:billing-readiness'] ?? null;

        $this->assertNotNull($command);
        $this->assertStringContainsString('Greplio location-based billing', $command->getDescription());
    }

    public function test_handles_no_products_gracefully(): void
    {
        $payload = $this->runJson(['--product' => 'missing-greplio-product']);

        $this->assertSame('warning', $payload['readiness_status']);
        $this->assertSame([], $payload['products']);
        $this->assertContains('No Greplio subscription products found.', $payload['warnings']);
    }

    public function test_reports_and_validates_product_max_locations_metadata(): void
    {
        $this->createGreplioProduct('Greplio Starter', 'greplio-starter', 5);
        $this->createGreplioProduct('Greplio Growth', 'greplio-growth', 15);
        $this->createGreplioProduct('Greplio Scale', 'greplio-scale', 30);
        $this->createGreplioProduct('Greplio Enterprise', 'greplio-enterprise', 'unlimited');

        $payload = $this->runJson();
        $products = collect($payload['products'])->keyBy('slug');

        $this->assertSame('pass', $payload['readiness_status']);
        $this->assertSame(5, $products['greplio-starter']['max_locations']);
        $this->assertSame(15, $products['greplio-growth']['max_locations']);
        $this->assertSame(30, $products['greplio-scale']['max_locations']);
        $this->assertSame('unlimited', $products['greplio-enterprise']['max_locations']);
        $this->assertTrue($products['greplio-enterprise']['max_locations_valid']);
    }

    public function test_warns_when_max_locations_is_missing(): void
    {
        $this->createGreplioProduct('Greplio Starter', 'greplio-starter', null);

        $payload = $this->runJson();

        $this->assertSame('warning', $payload['readiness_status']);
        $this->assertStringContainsString('missing or invalid max_locations', implode(' ', $payload['warnings']));
    }

    public function test_reports_provider_data_without_exposing_variant_id_or_secrets(): void
    {
        config()->set('services.lemon_squeezy.api_key', 'lemon-secret-token');
        $plan = $this->createGreplioProduct('Greplio Starter', 'greplio-starter', 5);
        $provider = PaymentProvider::query()->where('slug', PaymentProviderConstants::LEMON_SQUEEZY_SLUG)->firstOrFail();
        PlanPaymentProviderData::query()->create([
            'plan_id' => $plan->id,
            'payment_provider_id' => $provider->id,
            'payment_provider_product_id' => 'variant-secret-12345',
        ]);

        $output = $this->runRaw(['--json' => true, '--include-provider' => '1']);
        $payload = json_decode($output, true);
        $firstPlan = $payload['products'][0]['plans'][0];

        $this->assertTrue($firstPlan['lemon_squeezy_provider_data_exists']);
        $this->assertTrue($firstPlan['lemon_squeezy_variant_id_configured']);
        $this->assertStringNotContainsString('variant-secret-12345', $output);
        $this->assertStringNotContainsString('lemon-secret-token', $output);
    }

    public function test_warns_when_max_users_per_tenant_is_not_zero(): void
    {
        $this->createGreplioProduct('Greplio Starter', 'greplio-starter', 5, ['max_users_per_tenant' => 3]);

        $payload = $this->runJson();

        $this->assertSame('warning', $payload['readiness_status']);
        $this->assertStringContainsString('Max Users Per Tenant', implode(' ', $payload['warnings']));
    }

    public function test_tenant_mode_reports_subscription_and_location_entitlement(): void
    {
        $tenant = $this->createTenant();
        $userA = $this->createUser($tenant);
        $this->createUser($tenant);
        $plan = $this->createGreplioProduct('Greplio Starter', 'greplio-starter', 5);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $userA->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ]);
        Location::factory()->count(2)->create(['tenant_id' => $tenant->id]);

        $payload = $this->runJson(['--tenant' => (string) $tenant->id]);

        $this->assertSame('tenant', $payload['mode']);
        $this->assertSame(SubscriptionStatus::ACTIVE->value, $payload['subscription']['status']);
        $this->assertSame(5, $payload['entitlement']['max_locations']);
        $this->assertSame(2, $payload['entitlement']['current_location_count']);
        $this->assertSame(3, $payload['entitlement']['remaining_locations']);
        $this->assertTrue($payload['entitlement']['can_add_location']);
        $this->assertSame(2, $payload['users_count_reference_only']);
        $this->assertTrue($payload['users_ignored_for_location_billing']);
        $this->assertStringContainsString('ignored', $payload['note']);
    }

    public function test_json_output_is_valid_secret_free_and_makes_no_provider_calls(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.lemon_squeezy.api_key', 'lemon-secret-token');
        $this->createGreplioProduct('Greplio Starter', 'greplio-starter', 5);

        $output = $this->runRaw(['--json' => true]);
        $payload = json_decode($output, true);

        $this->assertIsArray($payload);
        $this->assertStringNotContainsString('lemon-secret-token', $output);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $planOverrides
     */
    private function createGreplioProduct(string $name, string $slug, int|string|null $maxLocations, array $planOverrides = []): Plan
    {
        $metadata = $maxLocations === null ? [] : ['max_locations' => $maxLocations];
        $product = Product::factory()->create([
            'name' => $name,
            'slug' => $slug,
            'metadata' => $metadata,
        ]);
        $plan = Plan::factory()->create(array_merge([
            'name' => $name.' Monthly',
            'slug' => $slug.'-monthly',
            'product_id' => $product->id,
            'type' => PlanType::FLAT_RATE->value,
            'max_users_per_tenant' => 0,
            'is_active' => true,
            'is_visible' => true,
        ], $planOverrides));
        PlanPrice::factory()->create([
            'plan_id' => $plan->id,
            'currency_id' => Currency::query()->where('code', 'USD')->firstOrFail()->id,
        ]);

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function runJson(array $arguments = []): array
    {
        return json_decode($this->runRaw($arguments + ['--json' => true]), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function runRaw(array $arguments = []): string
    {
        Artisan::call('greplio:billing-readiness', $arguments);

        return Artisan::output();
    }
}
