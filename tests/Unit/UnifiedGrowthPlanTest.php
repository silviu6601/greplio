<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\UnifiedGrowthPlan;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedGrowthPlanTest extends TestCase
{
    public function test_summary_and_plan_share_the_same_priority_identifiers(): void
    {
        $report = $this->report();
        $growth = $this->growthWithPriorities();

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, [
            'states' => $this->states(),
            'reply_drafts' => 2,
            'post_drafts' => 1,
            'ready' => [
                ['item' => '2 review reply drafts', 'state' => 'prepared'],
                ['item' => '1 Google post draft', 'state' => 'prepared'],
            ],
        ]);

        $summaryIds = collect($output['summary']['priorities'])->pluck('id')->all();
        $planIds = collect($output['weeks'])
            ->flatMap(fn (array $week): array => $week['actions'])
            ->pluck('id')
            ->filter(fn (string $id): bool => str_contains($id, 'test-opportunity'))
            ->values()
            ->all();

        $this->assertNotEmpty($summaryIds);
        $this->assertSame($summaryIds, $planIds);
        $this->assertSame('growth_opportunity_engine', $output['source']);
    }

    public function test_prepared_artifacts_are_in_the_plan(): void
    {
        $report = $this->report();
        $growth = $this->growthWithPriorities();

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, [
            'states' => [
                ...$this->states(),
                'review_invitation' => ['state' => 'awaiting_review_link'],
                'photo_shot_list' => ['state' => 'ready_for_owner'],
            ],
            'reply_drafts' => 2,
            'post_drafts' => 1,
            'ready' => [
                ['item' => '2 review reply drafts', 'state' => 'prepared'],
                ['item' => '1 Google post draft', 'state' => 'prepared'],
                ['item' => 'a review invitation', 'state' => 'awaiting review link'],
                ['item' => 'a photo shot list', 'state' => 'ready'],
            ],
        ]);

        $artifacts = collect($output['weeks'])
            ->flatMap(fn (array $week): array => $week['actions'])
            ->pluck('artifact')
            ->filter()
            ->all();

        foreach (['review_reply_drafts', 'google_post_drafts', 'review_invitation', 'photo_shot_list'] as $artifact) {
            $this->assertContains($artifact, $artifacts);
        }
    }

    public function test_a_healthy_report_has_no_invented_action(): void
    {
        $report = $this->report();
        $growth = [
            'rules_version' => 1,
            'snapshot' => ['id' => 'snapshot-empty'],
            'conclusion' => ['headline' => 'I found no high-confidence growth opportunity that requires a decision right now for Test Business.'],
            'priorities' => [],
            'questions' => [],
            'prepared' => [],
            'working' => [],
            'additional' => [],
        ];

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, $this->states());
        $actions = collect($output['weeks'])->flatMap(fn (array $week): array => $week['actions'])->all();

        $this->assertStringContainsString('no high-confidence', $output['summary']['headline']);
        $this->assertSame(['connect', 'check-later'], array_column($actions, 'id'));
    }

    private function report(): ProspectReport
    {
        return new ProspectReport([
            'business_name' => 'Test Business',
            'audit_mode' => 'public',
            'business_snapshot' => [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function states(): array
    {
        return [
            'description' => ['state' => 'information_needed'],
            'services' => ['state' => 'information_needed'],
            'google_posts' => ['state' => 'information_needed'],
            'photo_shot_list' => ['state' => 'information_needed'],
            'review_invitation' => ['state' => 'information_needed'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function growthWithPriorities(): array
    {
        $key = 'test-opportunity-'.Str::random(8);

        return [
            'rules_version' => 1,
            'snapshot' => ['id' => 'snapshot-'.Str::random(8)],
            'conclusion' => ['headline' => 'One thing is worth doing first for Test Business.'],
            'priorities' => [[
                'opportunity_key' => $key,
                'type' => 'competitor_gap',
                'title' => 'Improve visibility for Water Heater Repair',
                'summary' => 'This confirmed service is weak in sampled Maps results.',
                'why_it_matters' => 'Nearby customers may not see it.',
                'priority' => 'high',
                'confidence' => 90,
                'evidence_coverage' => 1.0,
                'recommended_improvement' => 'Investigate and prepare improvements that strengthen this service.',
                'owner_involvement' => 'approval',
                'future_action' => ['description' => 'Re-measure after the change is published.'],
                'success_measurement' => ['The same search measured again.'],
            ]],
            'questions' => [],
            'prepared' => [],
            'working' => [],
            'additional' => [],
        ];
    }
}
