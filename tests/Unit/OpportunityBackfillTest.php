<?php

namespace Tests\Unit;

use App\Services\Prospects\ProspectReportService;
use ReflectionMethod;
use Tests\TestCase;

class OpportunityBackfillTest extends TestCase
{
    public function test_measured_findings_the_model_omitted_are_appended_unchanged(): void
    {
        $ai = [['field' => 'description', 'title' => 'Fix the description', 'observed' => 'Mismatched text.']];
        $deterministic = [
            ['field' => 'description', 'title' => 'Add a clear business description', 'observed' => 'Missing.'],
            ['field' => 'website', 'title' => 'Add a website link', 'observed' => 'No website is shown.'],
            ['field' => 'regular_hours', 'title' => 'Add opening hours', 'observed' => 'No hours.'],
        ];

        $method = new ReflectionMethod(ProspectReportService::class, 'backfillDeterministicOpportunities');
        $result = $method->invoke(app(ProspectReportService::class), $ai, $deterministic);

        $this->assertSame('Fix the description', $result[0]['title']);
        $this->assertSame(['Fix the description', 'Add a website link', 'Add opening hours'], array_column($result, 'title'));
    }

    public function test_the_list_never_exceeds_twelve_opportunities(): void
    {
        $many = array_map(fn (int $i): array => ['field' => 'attributes', 'title' => "Item {$i}", 'observed' => 'x'], range(1, 14));

        $method = new ReflectionMethod(ProspectReportService::class, 'backfillDeterministicOpportunities');

        $this->assertCount(12, $method->invoke(app(ProspectReportService::class), $many, []));
    }
}
