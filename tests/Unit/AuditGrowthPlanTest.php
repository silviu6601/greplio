<?php

namespace Tests\Unit;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\Prospects\ManagementPlanService;
use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class AuditGrowthPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.ai_brain.enabled', true);
        config()->set('services.prospect_intelligence.ai_enabled', true);

        $feature = AiBrainFeature::query()->firstOrCreate(
            ['key' => 'prospect_intelligence'],
            ['name' => 'Prospect intelligence', 'status' => 'foundation'],
        );
        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $feature->getKey(), 'key' => 'audit_growth_plan', 'version' => 1],
            [
                'title' => 'Growth plan',
                'body' => 'Plan',
                'system_template' => 'Plan from supplied opportunities only.',
                'user_template' => "{{business_name}}\n{{business_facts}}\n{{opportunities}}",
                'variables' => json_encode(['business_name', 'business_facts', 'opportunities']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::growthPlan()),
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function opportunities(): array
    {
        return [
            ['title' => 'Replace the placeholder business description', 'requires_confirmation' => false, 'improvement' => 'A description.', 'why_it_matters' => 'Customers see wrong text.'],
            ['title' => 'List the services you offer', 'requires_confirmation' => true, 'improvement' => 'Confirmation needed before any change is prepared.', 'why_it_matters' => 'Services help customers decide.'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $weeks
     */
    private function providerResult(array $weeks): AiProviderResult
    {
        return new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'responses',
            content: '{}',
            structured: ['weeks' => $weeks],
            inputTokens: 10,
            outputTokens: 10,
            durationMs: 1,
            estimatedCost: 0.000001,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validWeeks(string $ref = 'O1', string $action = 'I replace the placeholder text with an accurate description for you to approve.'): array
    {
        $weeks = [];

        foreach ([1, 2, 3, 4] as $week) {
            $weeks[] = [
                'week' => $week,
                'title' => 'Week '.$week.' focus',
                'actions' => [['opportunity_ref' => $ref, 'action' => $action, 'owner' => 'greplio_prepares', 'why' => 'Customers see accurate information.']],
            ];
        }

        return $weeks;
    }

    private function plan(): array
    {
        return app(ManagementPlanService::class)->buildIntelligent(
            ['business_name' => 'NeoQRcode', 'category' => 'Internet marketing service'],
            [],
            [],
            $this->opportunities(),
            ['language' => 'en'],
        );
    }

    public function test_valid_ai_plan_is_used_with_the_existing_plan_shape(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->providerResult($this->validWeeks())));

        $plan = $this->plan();

        $this->assertCount(4, $plan);
        $this->assertStringContainsString('placeholder text', $plan[0]['detail']);
        $this->assertSame('Greplio prepares, you approve', $plan[0]['owner']);
        $this->assertSame([1, 2, 3, 4], collect($plan)->pluck('week')->all());
    }

    public function test_plan_referencing_an_invented_opportunity_falls_back_to_the_deterministic_plan(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->providerResult($this->validWeeks('O9'))));

        $plan = $this->plan();

        $this->assertCount(4, $plan);
        $this->assertStringNotContainsString('placeholder text', $plan[0]['detail']);
        $this->assertStringContainsString('List the services you offer', $plan[0]['detail']);
    }

    public function test_plan_promising_outcomes_is_rejected(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->providerResult($this->validWeeks('O1', 'I guarantee this will rank you number one.'))));

        $plan = $this->plan();

        $this->assertStringNotContainsString('guarantee', mb_strtolower(collect($plan)->pluck('detail')->implode(' ')));
    }

    public function test_no_opportunities_means_no_ai_call(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldNotReceive('run'));

        $plan = app(ManagementPlanService::class)->buildIntelligent(['category' => 'Dentist'], [], [], [], ['language' => 'en']);

        $this->assertCount(4, $plan);
    }
}
