<?php

namespace Tests\Unit;

use App\Services\Prospects\RankingInterpretationService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RankingInterpretationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_interpretation_falls_back_to_deterministic_narrative_when_ai_is_disabled(): void
    {
        $this->seed(AiBrainSeeder::class);
        config()->set('services.ai_brain.enabled', false);

        $result = app(RankingInterpretationService::class)->interpret(
            ['business_name' => 'Demo Dental', 'category' => 'Dental clinic'],
            ['geographic' => [[
                'keyword' => 'dentist near me',
                'points' => [
                    ['position' => 2, 'status' => 'observed'],
                    ['position' => 9, 'status' => 'observed'],
                    ['position' => null, 'status' => 'provider_failure'],
                ],
                'configuration' => ['fingerprint' => 'abc'],
            ]]],
            ['service_keyword_intelligence' => ['by_service' => [], 'by_keyword' => []]],
        );

        $this->assertSame('deterministic', $result['mode']);
        $this->assertNotEmpty($result['summary']);
    }
}
