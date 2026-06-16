<?php

namespace Tests\Feature;

use App\Constants\PlanPriceType;
use App\Models\Currency;
use App\Models\Interval;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Product;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PricingPagePlanRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pricing_excludes_visible_usage_based_plan_without_meter(): void
    {
        $currency = Currency::factory()->create([
            'code' => config('app.default_currency'),
            'name' => 'US Dollar',
            'symbol' => '$',
        ]);
        $interval = Interval::query()->forceCreate([
            'name' => 'month',
            'slug' => 'month',
            'date_identifier' => 'month',
            'adverb' => 'monthly',
        ]);
        $product = Product::factory()->create(['name' => 'Greplio']);
        $validPlan = Plan::factory()->create([
            'interval_id' => $interval->id,
            'is_visible' => true,
            'product_id' => $product->id,
        ]);
        $invalidPlan = Plan::factory()->create([
            'interval_id' => $interval->id,
            'is_visible' => true,
            'meter_id' => null,
            'product_id' => $product->id,
        ]);

        PlanPrice::factory()->create([
            'currency_id' => $currency->id,
            'plan_id' => $validPlan->id,
        ]);
        PlanPrice::factory()->create([
            'currency_id' => $currency->id,
            'plan_id' => $invalidPlan->id,
            'type' => PlanPriceType::USAGE_BASED_PER_UNIT->value,
        ]);

        $plans = app(PlanService::class)->getAllPlansWithPrices(onlyVisible: true);

        $this->assertTrue($plans->contains($validPlan));
        $this->assertFalse($plans->contains($invalidPlan));
    }
}
