<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use App\Services\Prospects\ManagementPlanService;
use App\Services\Prospects\ProfileReadinessScore;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\ReviewPolicyGuard;
use Tests\TestCase;

/**
 * Permanent La Umbreluțe / NeoQRcode regression cases for the premium audit.
 */
class PremiumAuditRegressionTest extends TestCase
{
    /**
     * @return array<int, array<string, mixed>>
     */
    private function umbreluteGrid(): array
    {
        $found = [10, 6, 19, 5, 1, 9, 14, 6, 19];
        $points = array_fill(0, 49, ['status' => 'not_observed_within_sampled_depth', 'position' => null, 'depth' => 20]);

        foreach ($found as $i => $position) {
            $points[$i * 5] = ['status' => 'observed', 'position' => $position, 'depth' => 20];
        }

        return $points;
    }

    public function test_umbrelute_first_grid_metrics_are_exact(): void
    {
        $matrix = app(ProspectReportPresentation::class)->heatmapMatrix([
            'keyword' => 'Bar Iasi',
            'grid' => ['rows' => 7, 'columns' => 7],
            'points' => $this->umbreluteGrid(),
            'radius_meters' => 1000,
        ], true);

        $this->assertSame(49, $matrix['valid']);
        $this->assertSame(9, $matrix['found']);
        $this->assertSame(1, $matrix['top_three']);
        $this->assertSame(6, $matrix['top_ten']);
        $this->assertSame(1, $matrix['best_position']);
        $this->assertSame(9.89, $matrix['average_found']);
        $this->assertSame('Bar Iasi', $matrix['keyword']);
        $this->assertSame(20, $matrix['depth']);
        $this->assertStringContainsString('not that it ranks', app(ProspectReportPresentation::class)->heatmapMatrix([
            'grid' => ['rows' => 7, 'columns' => 7],
            'points' => array_fill(0, 49, ['status' => 'not_observed_within_sampled_depth', 'position' => null, 'depth' => 20]),
        ])['interpretation']);
    }

    public function test_aggregate_visibility_reports_best_position_and_excludes_failures(): void
    {
        $points = $this->umbreluteGrid();
        $points[1] = ['status' => 'provider_failure', 'position' => null];
        $result = app(LocalVisibilityService::class)->compute(['geographic' => [['points' => $points]]]);

        $this->assertSame(1, $result['best_position']);
        $this->assertSame(9, $result['found_observations']);
        $this->assertSame(48, $result['valid_observations']);
        $this->assertSame(1, $result['provider_failures']);
    }

    public function test_competitor_medians_match_the_regression_values(): void
    {
        $report = new ProspectReport([
            'business_snapshot' => ['rating' => 3.8, 'review_count' => 41],
            'competitor_intelligence' => [
                'direct' => [
                    ['name' => 'A', 'rating' => 4.5, 'review_count' => 1398, 'relationship' => 'direct'],
                    ['name' => 'B', 'rating' => 5.0, 'review_count' => 7, 'relationship' => 'direct'],
                    ['name' => 'C', 'rating' => 4.7, 'review_count' => 1073, 'relationship' => 'direct'],
                ],
                'service_specific' => [],
            ],
        ]);
        $stats = app(ProspectReportPresentation::class)->competitorStats($report);

        $this->assertSame(4.7, $stats['median_rating']);
        $this->assertSame(1073, $stats['median_review_count']);
        $this->assertStringContainsString('0.9 lower', $stats['notes'][0]);
    }

    public function test_owner_questions_cover_missing_facts_and_never_repeat_known_ones(): void
    {
        $report = new ProspectReport([
            'audit_mode' => 'public',
            'business_snapshot' => ['business_name' => 'La Umbreluțe', 'phone' => null, 'website' => null, 'services' => []],
            'prepared_work' => ['confirmation_requests' => [
                ['topic' => 'Oferta localului', 'question' => 'Which products or services do you offer today?'],
                ['topic' => 'Differentiator', 'question' => 'What makes you different?'],
            ]],
        ]);
        $questions = app(ProspectReportPresentation::class)->ownerQuestions($report);
        $topics = array_column($questions, 'topic');

        $this->assertSame(['Opening hours', 'Phone number', 'Website or social page', 'What you offer'], $topics);
        $this->assertStringNotContainsString('Which products or services do you offer today', $questions[3]['question']);

        $known = new ProspectReport([
            'audit_mode' => 'public',
            'business_snapshot' => ['phone' => '+1 312 555 0100', 'website' => 'https://example.com', 'work_hours' => ['monday' => [['open' => ['hour' => 9, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]]], 'services' => ['Cleaning']],
        ]);
        $this->assertSame([], array_column(app(ProspectReportPresentation::class)->ownerQuestions($known), 'topic'));
    }

    public function test_owner_questions_reuse_shared_understanding_instead_of_asking_for_known_services(): void
    {
        $report = new ProspectReport([
            'audit_mode' => 'public',
            'business_name' => 'Cramer-Krasselt',
            'category' => 'Advertising agency',
            'business_snapshot' => ['services' => [], 'phone' => '+1 312 555 0100', 'website' => 'https://c-k.com'],
            'business_understanding' => ['dimensions' => [
                'services_products' => ['status' => 'observed_evidence', 'value' => ['Creative services', 'Media planning']],
            ]],
            'prepared_work' => ['confirmation_requests' => [
                ['topic' => 'Service list', 'question' => 'Which of these services should be shown on Google?'],
            ]],
        ]);

        $questions = app(ProspectReportPresentation::class)->ownerQuestions($report);
        $topics = array_column($questions, 'topic');

        $this->assertNotContains('What you offer', $topics);
        $this->assertContains('Service list', $topics);
        $this->assertStringNotContainsString('Which products or services do you offer today', $questions[0]['question']);
    }

    public function test_owner_questions_do_not_ask_about_outdated_review_observations(): void
    {
        $report = new ProspectReport([
            'audit_mode' => 'public',
            'business_name' => 'La Umbreluțe',
            'business_snapshot' => [
                'phone' => '+4 123', 'website' => 'https://example.com',
                'work_hours' => ['monday' => [['open' => ['hour' => 9, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]]],
                'services' => [],
                'reviews_activity' => ['themes' => ['themes' => [
                    ['theme' => 'Decent prices for cold beer', 'sentiment' => 'positive', 'latest_date' => '2021-06-11'],
                ]]],
            ],
            'business_understanding' => ['dimensions' => [
                'services_products' => ['status' => 'unknown', 'value' => null],
            ]],
            'prepared_work' => ['confirmation_requests' => []],
        ]);

        $questions = app(ProspectReportPresentation::class)->ownerQuestions($report);
        $text = implode(' ', array_column($questions, 'question'));

        $this->assertStringNotContainsStringIgnoringCase('2021', $text);
        $this->assertStringNotContainsStringIgnoringCase('cold beer', $text);
    }

    public function test_review_policy_failure_never_reaches_growth_plan_or_customer_output(): void
    {
        $bad = 'Pregătesc un text scurt și un mod simplu de a cere recenzii clienților mulțumiți; tu aprobi formularea.';
        $this->assertTrue(ReviewPolicyGuard::violates($bad));

        $method = new \ReflectionMethod(ManagementPlanService::class, 'validatedPlan');
        $method->setAccessible(true);
        $plan = $method->invoke(app(ManagementPlanService::class), ['weeks' => array_map(fn (int $week): array => [
            'week' => $week,
            'title' => 'Week '.$week,
            'actions' => [['opportunity_ref' => 'O1', 'action' => $week === 3 ? 'I will ask satisfied customers for a review.' : 'I draft your description.', 'owner' => 'greplio_prepares', 'why' => 'x']],
        ], [1, 2, 3, 4])], [['ref' => 'O1', 'why_it_matters' => 'x']], ['O1' => true]);

        $this->assertNull($plan, 'A plan containing a sentiment-selective review request must be rejected.');
    }

    public function test_growth_plan_text_is_scrubbed_at_render_time_for_historical_reports(): void
    {
        $report = new ProspectReport([
            'business_name' => 'La Umbreluțe',
            'summary' => 'x',
            'management_plan' => [['week' => 3, 'title' => 't', 'detail' => 'Pregătesc un text scurt și un mod simplu de a cere recenzii clienților mulțumiți; tu aprobi formularea.', 'owner' => 'o', 'benefit' => 'b', 'requires' => 'r']],
        ]);
        $presentation = app(ProspectReportPresentation::class);
        $method = new \ReflectionMethod($presentation, 'scrubReviewPolicy');
        $method->setAccessible(true);

        $this->assertStringContainsString('regardless of how their visit went', $method->invoke($presentation, $report->management_plan[0]['detail']));
    }

    public function test_photo_shot_list_is_business_specific_and_does_not_assume_a_terrace(): void
    {
        $presentation = app(ProspectReportPresentation::class);
        $method = new \ReflectionMethod($presentation, 'photoShotList');
        $method->setAccessible(true);
        $bar = implode(' ', $method->invoke($presentation, 'Bar'));

        $this->assertStringContainsString('Bar counter', $bar);
        $this->assertStringContainsString('only if you have one', $bar);
        $this->assertStringNotContainsStringIgnoringCase('terrace', $bar);
        $this->assertStringNotContainsStringIgnoringCase('kitchen', $bar);
    }

    public function test_health_bands_use_the_documented_scale(): void
    {
        $method = new \ReflectionMethod(ProfileReadinessScore::class, 'label');
        $method->setAccessible(true);
        $service = app(ProfileReadinessScore::class);

        foreach ([[0, 'Critical improvements needed'], [39, 'Critical improvements needed'], [40, 'Needs improvement'], [59, 'Needs improvement'], [60, 'Good foundation'], [79, 'Good foundation'], [80, 'Well optimized'], [89, 'Well optimized'], [90, 'Excellent profile health'], [100, 'Excellent profile health']] as [$score, $label]) {
            $this->assertSame($label, $method->invoke($service, $score), (string) $score);
        }
    }
}
