<?php

namespace Tests\Feature;

use App\Constants\PaymentProviderConstants;
use App\Filament\Admin\Resources\Plans\RelationManagers\PaymentProviderDataRelationManager;
use App\Models\Currency;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlanPricePaymentProviderData;
use Illuminate\Support\Facades\Http;

class PaymentProviderDataValidationTest extends FeatureTest
{
    public function test_missing_plan_price_context_returns_clear_message_without_provider_call(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $plan = Plan::factory()->create();

        $this->assertNull(PaymentProviderDataRelationManager::resolvePlanPrice($plan, null));
        $this->assertSame(
            'Select or save a plan price before validating the Lemon Squeezy variant.',
            PaymentProviderDataRelationManager::missingPlanPriceMessage(),
        );
        Http::assertNothingSent();
    }

    public function test_provider_data_can_be_attached_to_plan_price_idempotently(): void
    {
        $plan = Plan::factory()->create();
        $planPrice = PlanPrice::factory()->create([
            'plan_id' => $plan->id,
            'currency_id' => Currency::query()->where('code', 'USD')->firstOrFail()->id,
        ]);
        $provider = PaymentProvider::query()->where('slug', PaymentProviderConstants::LEMON_SQUEEZY_SLUG)->firstOrFail();

        PaymentProviderDataRelationManager::upsertLemonSqueezyVariant($planPrice, '1777593');
        PaymentProviderDataRelationManager::upsertLemonSqueezyVariant($planPrice, '1777593');

        $this->assertSame(1, PlanPricePaymentProviderData::query()
            ->where('plan_price_id', $planPrice->id)
            ->where('payment_provider_id', $provider->id)
            ->count());
        $this->assertSame('1777593', PlanPricePaymentProviderData::query()
            ->where('plan_price_id', $planPrice->id)
            ->where('payment_provider_id', $provider->id)
            ->value('payment_provider_price_id'));
    }
}
