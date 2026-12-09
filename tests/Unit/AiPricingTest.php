<?php

namespace Tests\Unit;

use App\Services\AiBrain\AiPricing;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AiPricingTest extends TestCase
{
    public function test_flash_cost_applies_cache_hit_and_miss_rates_at_off_peak(): void
    {
        $pricing = app(AiPricing::class);
        $at = Carbon::create(2026, 12, 9, 12, 0, 0, 'UTC');

        $cost = $pricing->calculateCost('deepseek', 'deepseek-flash', [
            'input_tokens' => 1000,
            'output_tokens' => 500,
            'cache_hit_tokens' => 800,
            'cache_miss_tokens' => 200,
        ], $at);

        // Off-peak: hit 800/1M*$0.003 + miss 200/1M*$0.15 + output 500/1M*$0.60
        $expected = round(800 / 1_000_000 * 0.003 + 200 / 1_000_000 * 0.15 + 500 / 1_000_000 * 0.60, 6);

        $this->assertSame($expected, $cost);
    }

    public function test_flash_cost_uses_peak_rates_during_weekday_peak_hours(): void
    {
        $pricing = app(AiPricing::class);
        $at = Carbon::create(2026, 12, 10, 7, 0, 0, 'UTC');

        $cost = $pricing->calculateCost('deepseek', 'deepseek-flash', [
            'input_tokens' => 1000,
            'output_tokens' => 500,
            'cache_hit_tokens' => 800,
            'cache_miss_tokens' => 200,
        ], $at);

        $expected = round(800 / 1_000_000 * 0.006 + 200 / 1_000_000 * 0.30 + 500 / 1_000_000 * 1.20, 6);

        $this->assertSame($expected, $cost);
    }

    public function test_quote_reserves_at_peak_cache_miss_rates(): void
    {
        $quote = app(AiPricing::class)->quote('deepseek', 'deepseek-flash', 12000, 6000);

        $this->assertSame(0.30, $quote['input_rate']);
        $this->assertSame(1.20, $quote['output_rate']);
        $this->assertSame('deepseek-v4.1-flash-1017', $quote['pricing_version']);
        $this->assertSame(round(12000 / 1_000_000 * 0.30 + 6000 / 1_000_000 * 1.20, 6), $quote['reserved_cost_usd']);
    }

    public function test_is_peak_hour_rules(): void
    {
        $pricing = app(AiPricing::class);

        $this->assertTrue($pricing->isPeakHour(Carbon::create(2026, 12, 10, 2, 0, 0, 'UTC')));
        $this->assertTrue($pricing->isPeakHour(Carbon::create(2026, 12, 10, 8, 0, 0, 'UTC')));
        $this->assertFalse($pricing->isPeakHour(Carbon::create(2026, 12, 10, 12, 0, 0, 'UTC')));
        $this->assertFalse($pricing->isPeakHour(Carbon::create(2026, 12, 12, 8, 0, 0, 'UTC')));
    }
}
