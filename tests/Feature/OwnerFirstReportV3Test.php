<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPresentation;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class OwnerFirstReportV3Test extends TestCase
{
    private function report(array $overrides = []): ProspectReport
    {
        return new ProspectReport([
            'business_name' => 'Owner First Plumbing',
            'address' => '500 Market St, Philadelphia, PA 19106',
            'category' => 'Plumber',
            'audit_mode' => 'public',
            'status' => 'completed',
            'business_snapshot' => [
                'rating' => 4.8,
                'review_count' => 18,
                'website' => 'https://example.com',
                'phone' => '+1 215-555-0100',
                'services' => ['Drain cleaning', 'Water heaters'],
            ],
            'search_visibility' => [
                'geographic' => [[
                    'keyword' => 'plumber near me',
                    'observed_at' => '2026-12-20T12:00:00Z',
                    'configuration' => ['grid_rows' => 10, 'grid_columns' => 10, 'depth' => 20],
                    'points' => collect(range(0, 99))
                        ->map(fn (int $index): array => [
                            'row' => intdiv($index, 10),
                            'column' => $index % 10,
                            'lat' => 39.95,
                            'lng' => -75.16,
                            'status' => $index < 30 ? 'observed' : 'not_observed_within_sampled_depth',
                            'position' => $index < 30 ? ($index % 20) + 1 : null,
                        ])
                        ->all(),
                ]],
            ],
            'prepared_work' => [
                'description' => ['text' => 'Owner First Plumbing handles drain cleaning and water heaters in Philadelphia.'],
                'review_invitation' => ['text' => 'Thank you for choosing Owner First Plumbing.'],
            ],
            'summary' => 'The public listing has a strong rating and a clear service opportunity.',
            'opportunities' => [],
            'strengths' => [],
            'limitations' => ['Sampled data only.'],
            'observed_at' => now(),
            'expires_at' => now()->addDays(7),
            ...$overrides,
        ]);
    }

    public function test_v3_component_renders_nine_owner_first_sections_without_prototype_labels(): void
    {
        $html = Blade::render('<x-prospects.report-content-v3 :report="$report" :token="null" :pdf-url="null" :detailed-url="null" />', [
            'report' => $this->report(),
        ]);

        $this->assertStringContainsString('Your growth report', $html);
        $this->assertStringContainsString('Show me my 3 growth opportunities', $html);
        $this->assertStringContainsString('What customers compare before they call', $html);
        $this->assertStringContainsString('Where customers find you', $html);
        $this->assertStringContainsString('Who customers see instead', $html);
        $this->assertStringContainsString('Your first three moves', $html);
        $this->assertStringContainsString('What Greplio does each month', $html);
        $this->assertStringContainsString('What would one extra job mean?', $html);
        $this->assertStringContainsString('Which services do you actually offer?', $html);
        $this->assertStringContainsString('Start with a free Greplio account', $html);
        $this->assertStringContainsString('Technical evidence', $html);
        $this->assertStringNotContainsString('V3.0', $html);
        $this->assertStringNotContainsString('Personalized opening', $html);
        $this->assertStringNotContainsString('Prototype', $html);
    }

    public function test_v3_headline_distinguishes_weak_visibility_without_fabricating_failure(): void
    {
        $presentation = app(ProspectReportPresentation::class);
        $weak = $this->report();

        $this->assertSame(
            'Customers near you often see other plumber businesses first.',
            $presentation->v3Headline($weak),
        );

        $strong = $this->report([
            'business_snapshot' => [
                'rating' => 4.9,
                'review_count' => 120,
                'website' => 'https://example.com',
                'phone' => '+1 215-555-0100',
            ],
            'search_visibility' => [
                'queries' => [['query' => 'plumber near me', 'position' => 1, 'status' => 'observed']],
            ],
        ]);

        $this->assertSame(
            'Owner First Plumbing is already easy to find and choose nearby.',
            $presentation->v3Headline($strong),
        );
    }

    public function test_customer_decision_factors_use_verified_survey_scope(): void
    {
        $factors = app(ProspectReportPresentation::class)->customerDecisionFactors($this->report());

        $this->assertCount(6, $factors);
        $this->assertSame([32, 30, 29, 27, 27, 18], array_column($factors, 'percent'));
        $this->assertSame('Clear, complete information', $factors[0]['factor']);
    }

    public function test_break_even_calculator_and_service_questionnaire_are_interactive(): void
    {
        $html = Blade::render('<x-prospects.report-content-v3 :report="$report" :token="null" :pdf-url="null" :detailed-url="null" />', [
            'report' => $this->report(),
        ]);

        $this->assertStringContainsString('id="v3-job-revenue"', $html);
        $this->assertStringContainsString('id="v3-break-even-jobs"', $html);
        $this->assertStringContainsString('v3-service-input', $html);
        $this->assertStringContainsString('id="v3-coordinate-map"', $html);
        $this->assertStringContainsString('const grids =', $html);
        // Number(null) is 0: without this guard a "not found" point renders as a top-three "0".
        $this->assertStringContainsString('point.position !== null', $html);
    }

    public function test_v3_component_shows_the_stored_recommendations_services_and_monthly_plan(): void
    {
        $report = $this->report([
            'business_understanding' => ['dimensions' => ['services_products' => ['value' => ['Sewer line repair']]]],
            'opportunities' => [[
                'field' => 'service_list',
                'title' => 'Publish a consolidated service list',
                'observed' => 'The public profile shows an empty services list.',
                'why_it_matters' => 'Service details help customers decide before they call.',
                'greplio_can_help' => 'Greplio prepares the change and you approve it.',
            ]],
        ]);

        $html = Blade::render('<x-prospects.report-content-v3 :report="$report" :token="null" :pdf-url="null" :detailed-url="null" />', [
            'report' => $report,
        ]);

        $this->assertStringContainsString('The public profile shows an empty services list.', $html);
        $this->assertStringContainsString('Service details help customers decide before they call.', $html);
        $this->assertStringContainsString('Greplio prepares the change and you approve it.', $html);
        $this->assertStringContainsString('value="Sewer line repair"', $html);
        $groups = app(ProspectReportPresentation::class)->forReport($report)['recurring']['plan']['groups'];
        $this->assertNotEmpty($groups);
        $this->assertStringContainsString(e($groups[0]['items'][0]['text']), $html);
        $this->assertStringContainsString('We checked 1 relevant search,', $html);
    }
}
