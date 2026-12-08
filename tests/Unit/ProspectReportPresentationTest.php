<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPresentation;
use Tests\TestCase;

class ProspectReportPresentationTest extends TestCase
{
    public function test_customer_summary_removes_technical_jargon(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'summary' => 'Semantic opportunities and deterministic findings were reviewed for this profile.',
        ]);

        $summary = $service->customerSummary($report);

        $this->assertStringNotContainsString('semantic', strtolower($summary));
        $this->assertStringNotContainsString('deterministic', strtolower($summary));
    }

    public function test_prepared_work_filters_sentiment_selective_review_steps(): void
    {
        $service = app(ProspectReportPresentation::class);

        $sanitized = $service->sanitizedPreparedWork([
            'review_growth_plan' => [
                'steps' => [
                    'Ask satisfied customers for positive reviews.',
                    'Respond to recent reviews with a helpful reply.',
                    'Invite only happy patients to leave reviews.',
                ],
            ],
        ]);

        $this->assertSame(
            ['Respond to recent reviews with a helpful reply.'],
            $sanitized['review_growth_plan']['steps'],
        );
    }

    public function test_competitor_rows_place_subject_first_and_normalize_values(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Coffee',
            'business_snapshot' => ['rating' => 4.5, 'review_count' => 120],
            'competitor_comparison' => [
                'competitors' => [
                    ['name' => 'Brew Co', 'rating' => 4.9, 'review_count' => 300, 'sampled_best_position' => 2],
                ],
            ],
        ]);

        $rows = $service->competitorRows($report);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]['is_subject']);
        $this->assertSame('4.5', $rows[0]['rating']);
        $this->assertSame('Brew Co', $rows[1]['name']);
        $this->assertSame('2', $rows[1]['sampled_best_position']);
    }

    public function test_opening_hours_are_formatted_as_compact_days(): void
    {
        $service = app(ProspectReportPresentation::class);

        $hours = $service->openingHours([
            'work_hours' => [
                'monday' => [['open' => ['hour' => 8, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]],
                'saturday' => null,
            ],
        ]);

        $this->assertStringContainsString('Monday: 08:00–17:00', $hours);
        $this->assertStringContainsString('Saturday: closed', $hours);
    }
}
