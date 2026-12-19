<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\Prospects\PreparedWorkReadiness;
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

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, [
            'states' => app(PreparedWorkReadiness::class)->artifactStates([]),
            'reply_drafts' => 0,
            'post_drafts' => 0,
            'ready' => [],
        ]);
        $actions = collect($output['weeks'])->flatMap(fn (array $week): array => $week['actions'])->all();

        $this->assertStringContainsString('no high-confidence', $output['summary']['headline']);
        $this->assertSame(['connect', 'check-later'], array_column($actions, 'id'));
    }

    public function test_existing_strength_is_a_strength_not_a_priority(): void
    {
        $report = $this->report();
        $growth = $this->growthFromOpportunities([
            $this->strength('Water Heater Repair'),
        ]);

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, $this->work());

        $this->assertSame([], $output['summary']['priorities']);
        $this->assertSame(['Keep monitoring Water Heater Repair'], $output['summary']['working']);
        $this->assertSame(['connect', 'check-later'], collect($output['weeks'])->flatMap(fn (array $week): array => $week['actions'])->pluck('id')->all());
    }

    public function test_unconfirmed_service_is_a_question_not_an_executable_priority(): void
    {
        $report = $this->report();
        $growth = $this->growthFromOpportunities([
            $this->unconfirmedService('Tankless Water Heater Installation'),
        ]);

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, $this->work());

        $this->assertSame([], $output['summary']['priorities']);
        $this->assertStringContainsString('1 question', $output['summary']['headline']);
        $this->assertSame(['connect', 'confirm-services', 'check-later'], collect($output['weeks'])->flatMap(fn (array $week): array => $week['actions'])->pluck('id')->all());
    }

    public function test_measurement_only_priority_is_never_presented_as_a_published_change(): void
    {
        $report = $this->report();
        $growth = $this->growthFromOpportunities([
            $this->measurementOnly('Toilet Repair'),
        ]);

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, $this->work());
        $weekTwo = collect($output['weeks'])->firstWhere('week', 2);
        $action = $weekTwo['actions'][0] ?? null;

        $this->assertNotNull($action);
        $this->assertSame('Measure visibility for Toilet Repair', $action['title']);
        $this->assertStringNotContainsString('publish', mb_strtolower($action['requires']));
        $this->assertSame('Week 4', $action['follow_up']);
        $this->assertStringContainsString('ranking measurement', $action['measure']);
    }

    public function test_plan_stays_within_four_weeks_and_defers_overflow(): void
    {
        $report = $this->report();
        $priorities = [];
        $prepared = [];

        for ($i = 1; $i <= 3; $i++) {
            $priorities[] = $this->priority("Priority {$i}", "priority-{$i}");
            $prepared[] = $this->preparedOpportunity("Prepared {$i}", "prepared-{$i}");
        }

        $growth = [
            'rules_version' => 2,
            'snapshot' => ['id' => 'snapshot-capacity'],
            'conclusion' => ['headline' => 'Several things are worth doing for Test Business.'],
            'priorities' => $priorities,
            'questions' => [],
            'prepared' => $prepared,
            'working' => [],
            'additional' => [],
        ];
        $work = [
            'states' => [
                'review_invitation' => ['state' => 'awaiting_review_link'],
                'photo_shot_list' => ['state' => 'ready_for_owner'],
            ],
            'reply_drafts' => 1,
            'post_drafts' => 1,
            'ready' => [],
        ];

        $output = app(UnifiedGrowthPlan::class)->build($report, $growth, $work);
        $weeks = collect($output['weeks']);

        $this->assertSame([1, 2, 3, 4], $weeks->pluck('week')->all());
        $this->assertSame(3, count($weeks->firstWhere('week', 2)['actions']));
        $this->assertSame(3, count($weeks->firstWhere('week', 3)['actions']));
        $this->assertSame(4, count($weeks->firstWhere('week', 4)['deferred']));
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
    private function work(): array
    {
        return [
            'states' => app(PreparedWorkReadiness::class)->artifactStates([]),
            'reply_drafts' => 0,
            'post_drafts' => 0,
            'ready' => [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<string, mixed>
     */
    private function growthFromOpportunities(array $opportunities): array
    {
        return [
            'rules_version' => 2,
            'snapshot' => ['id' => 'snapshot-'.Str::random(8)],
            'opportunities' => $opportunities,
            'conclusion' => ['headline' => ''],
            'priorities' => [],
            'questions' => [],
            'prepared' => [],
            'working' => [],
            'additional' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function strength(string $offering): array
    {
        return [
            'opportunity_key' => 'strength-'.Str::slug($offering),
            'type' => GrowthOpportunityEngine::TYPE_STRONG_PERFORMER,
            'offering' => $offering,
            'title' => 'Keep monitoring '.$offering,
            'summary' => $offering.' is already performing well.',
            'why_it_matters' => 'Regular measurement protects that position.',
            'priority' => 'high',
            'confidence' => 90,
            'evidence_coverage' => 1.0,
            'recommended_improvement' => 'No change needed; re-measure on the recurring schedule.',
            'owner_involvement' => 'none',
            'future_action' => ['description' => 'Re-measure on the configured recurring schedule.'],
            'success_measurement' => ['Comparable ranking measurements remain available over time.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unconfirmedService(string $offering): array
    {
        return [
            'opportunity_key' => 'unconfirmed-'.Str::slug($offering),
            'type' => GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            'offering' => $offering,
            'title' => 'Check whether you offer '.$offering,
            'summary' => 'This service has relevant demand but is not confirmed.',
            'why_it_matters' => 'Greplio will not assume you offer it.',
            'priority' => 'medium',
            'confidence' => 75,
            'evidence_coverage' => 0.9,
            'recommended_improvement' => 'Ask the owner once whether this service is offered.',
            'owner_involvement' => 'service_confirmation',
            'future_action' => ['description' => 'After confirmation, prepare a service entry.'],
            'success_measurement' => ['Owner decision recorded.'],
            'lifecycle_state' => 'detected',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function measurementOnly(string $offering): array
    {
        return [
            'opportunity_key' => 'measure-'.Str::slug($offering),
            'type' => GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING,
            'offering' => $offering,
            'title' => 'Measure visibility for '.$offering,
            'summary' => $offering.' is confirmed but has no ranking measurement yet.',
            'why_it_matters' => 'A measurement is needed before judging visibility.',
            'priority' => 'medium',
            'confidence' => 75,
            'evidence_coverage' => 0.9,
            'recommended_improvement' => 'Schedule a bounded geographic ranking measurement for this confirmed service.',
            'owner_involvement' => 'none',
            'future_action' => ['description' => 'Run a bounded Google Maps coordinate scan.'],
            'success_measurement' => ['A valid sampled ranking measurement exists for this service.'],
            'lifecycle_state' => 'detected',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function priority(string $title, string $key): array
    {
        return [
            'opportunity_key' => $key,
            'type' => GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
            'title' => $title,
            'summary' => 'A measured gap supports this action.',
            'why_it_matters' => 'Nearby customers may not see this service.',
            'priority' => 'high',
            'confidence' => 90,
            'evidence_coverage' => 1.0,
            'recommended_improvement' => 'Prepare a factual improvement for owner approval.',
            'owner_involvement' => 'approval',
            'future_action' => ['description' => 'Re-measure after the change is published.'],
            'success_measurement' => ['The same search measured again.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function preparedOpportunity(string $title, string $key): array
    {
        return [
            'opportunity_key' => $key,
            'type' => GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
            'title' => $title,
            'summary' => 'A profile detail can be prepared for review.',
            'why_it_matters' => 'Complete details help customers decide.',
            'priority' => 'medium',
            'confidence' => 80,
            'evidence_coverage' => 1.0,
            'recommended_improvement' => 'Prepare the exact profile change for owner approval.',
            'owner_involvement' => 'approval',
            'future_action' => ['description' => 'Prepare the exact profile change for owner approval.'],
            'success_measurement' => ['The profile field is corrected and verified after publication.'],
            'lifecycle_state' => 'detected',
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
