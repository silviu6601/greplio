<?php

namespace Tests\Unit;

use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\BudgetGuard;
use App\Services\Prospects\ProspectReportService;
use Mockery;
use Mockery\MockInterface;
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

    public function test_empty_or_unparseable_model_output_is_retried_once_with_more_tokens_and_its_own_reservation(): void
    {
        $first = Mockery::mock(AiCostReservation::class);
        $second = Mockery::mock(AiCostReservation::class);
        $feature = new AiBrainFeature;
        $this->mock(BudgetGuard::class, function (MockInterface $mock) use ($first, $second): void {
            $mock->shouldReceive('settleFailure')->once()->with($first, Mockery::type(AiBrainException::class));
            $mock->shouldReceive('reserve')->once()->withArgs(fn ($f, $op, $provider, $model, int $tokens) => $tokens === 1700)->andReturn($second);
            $mock->shouldReceive('settleSuccess')->once()->with($second, Mockery::type(AiProviderResult::class));
        });
        $result = new AiProviderResult(provider: 'deepseek', model: 'deepseek-flash', protocol: 'chat', content: '{}', structured: [], estimatedCost: 0.001);
        $tokensSeen = [];
        $run = function (int $tokens) use (&$tokensSeen, $result): AiProviderResult {
            $tokensSeen[] = $tokens;

            if (count($tokensSeen) === 1) {
                throw new AiBrainException('empty_response', 'finish=length');
            }

            return $result;
        };

        $reservation = $first;
        $method = new ReflectionMethod(ProspectReportService::class, 'runAiWithRetry');
        $returned = $method->invokeArgs(app(ProspectReportService::class), [$feature, 'op', 'deepseek', 'deepseek-flash', 1000, 5000, &$reservation, $run]);

        $this->assertSame($result, $returned);
        $this->assertSame([1000, 1700], $tokensSeen);
        $this->assertSame($second, $reservation);
    }

    public function test_geo_scan_uses_distinct_tracking_terms_and_falls_back_to_templates(): void
    {
        $method = new ReflectionMethod(ProspectReportService::class, 'geoScanQueries');
        $service = app(ProspectReportService::class);
        $templates = ['Dentist in Chicago', 'best Dentist in Chicago', 'Dentist near Chicago', 'ignored fourth'];

        $measured = $method->invoke($service, ['geo_tracking_candidates' => [
            ['keyword' => 'dentist near me'],
            ['keyword' => 'Dentist near me'],
            ['keyword' => 'dental implants'],
        ]], [], $templates);
        $this->assertSame(['dentist near me', 'dental implants'], $measured);

        $fromIntelligence = $method->invoke($service, [], ['geo_tracking_candidates' => [['keyword' => 'baruri in Iasi']]], $templates);
        $this->assertSame(['baruri in Iasi'], $fromIntelligence);

        $this->assertSame(array_slice($templates, 0, 3), $method->invoke($service, ['geo_tracking_candidates' => []], [], $templates));
    }
}
