<?php

namespace Tests\Unit;

use App\Services\Prospects\ManagementPlanService;
use Tests\TestCase;

class ManagementPlanServiceTest extends TestCase
{
    public function test_plan_is_business_specific_and_has_four_weeks(): void
    {
        $plan = app(ManagementPlanService::class)->build(
            ['category' => 'Dental clinic', 'description' => null, 'phone' => null, 'website' => 'https://example.com'],
            ['competitors' => []],
            ['queries' => [['status' => 'observed']]],
            ['opportunities' => [['requires_confirmation' => false, 'improvement' => 'A prepared description.']]],
        );

        $this->assertCount(4, $plan);
        $this->assertSame([1, 2, 3, 4], collect($plan)->pluck('week')->all());
        $this->assertStringContainsString('clear description', $plan[0]['detail']);
        $this->assertStringContainsString('prepared description', $plan[1]['detail']);
        $this->assertStringContainsString('read-only watch', $plan[2]['detail']);
    }

    public function test_plan_never_promises_rankings_or_revenue(): void
    {
        $plan = app(ManagementPlanService::class)->build(
            ['category' => 'Restaurant'],
            ['competitors' => [['name' => 'Nearby']]],
            ['queries' => [['status' => 'observed', 'position' => 2]]],
            [],
        );

        $text = collect($plan)->pluck('detail')->implode(' ');

        $this->assertStringNotContainsString('guarantee', mb_strtolower($text));
        $this->assertStringNotContainsString('revenue', mb_strtolower($text));
    }
}
