<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ProspectReportRenderingTest extends TestCase
{
    private function reportWithSelectiveReviewStep(): ProspectReport
    {
        return new ProspectReport([
            'business_name' => 'Historical Sample Clinic',
            'address' => '100 Main St, Chicago, IL 60601',
            'category' => 'Dental clinic',
            'audit_mode' => 'public',
            'status' => 'completed',
            'business_snapshot' => [
                'rating' => 4.6,
                'review_count' => 90,
                'website' => 'https://example.com',
                'phone' => '+1 312-555-0100',
            ],
            'search_visibility' => [
                'queries' => [['query' => 'Dentist in Chicago', 'position' => 2, 'status' => 'observed']],
            ],
            'prepared_work' => [
                'review_growth_plan' => [
                    'steps' => [
                        'Invite only satisfied patients to leave positive reviews.',
                        'Respond to recent reviews with a helpful reply.',
                    ],
                ],
            ],
            'summary' => 'I found deterministic findings worth reviewing.',
            'opportunities' => [],
            'strengths' => [],
            'limitations' => ['Sampled data only.'],
            'observed_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);
    }

    public function test_historical_selective_review_step_is_not_rendered_in_html(): void
    {
        $report = $this->reportWithSelectiveReviewStep();

        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', [
            'report' => $report,
        ]);

        $this->assertStringNotContainsString('satisfied patients', $html);
        $this->assertStringContainsString('Respond to recent reviews with a helpful reply.', $html);
        $this->assertStringContainsString('Reviews and reputation', $html);
    }

    public function test_historical_selective_review_step_is_not_rendered_in_pdf(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $pdf = app(ProspectReportPdf::class)->configure(Pdf::loadView('prospects.report-pdf', compact('report')), $report);
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-', $output);

        $textFile = tempnam(sys_get_temp_dir(), 'greplio-pdf-').'.txt';
        file_put_contents($textFile, $output);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($textFile).' - 2>/dev/null');
        unlink($textFile);

        $this->assertStringNotContainsString('satisfied patients', $text);
        $this->assertStringContainsString('Reviews and reputation', $text);
    }

    public function test_report_section_order_ends_with_calculator_then_ai_manager(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', [
            'report' => $report,
        ]);

        preg_match_all('/<h2[^>]*>(.*?)<\/h2>/s', $html, $matches);
        $headings = array_map(fn (string $heading): string => trim(strip_tags($heading)), $matches[1]);

        $this->assertSame('What matters for your business', $headings[0]);
        $this->assertSame('Growth opportunities', $headings[1]);
        $this->assertSame('Your Google Business health', $headings[2]);
        $this->assertSame('Audit methodology', $headings[array_search('Audit methodology', $headings)]);
        $this->assertSame('Greplio AI Manager', $headings[array_key_last($headings)]);

        $calculatorIndex = array_search('What could more customers mean for your business?', $headings);
        $aiManagerIndex = array_search('Greplio AI Manager', $headings);
        $this->assertSame($calculatorIndex + 1, $aiManagerIndex);

        $this->assertStringContainsString('data-section="growth-summary"', $html);
        $this->assertStringContainsString('data-section="growth-opportunities"', $html);
        $this->assertStringContainsString('What could more customers mean for your business?', $html);
        $this->assertMatchesRegularExpression('/Average (revenue per new (customer|patient)|spend per visit|booking value|appointment value|completed job value|purchase value)/', $html);
        $this->assertStringContainsString('data-default-value=', $html);
    }

    public function test_revenue_calculator_uses_the_business_market_currency(): void
    {
        $presentation = app(ProspectReportPresentation::class);
        $romanian = $this->reportWithSelectiveReviewStep();
        $romanian->address = 'Strada Exemplu 1, Iași, Romania';

        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', ['report' => $romanian]);

        $this->assertSame('RON', $presentation->market($romanian)['currency']);
        $this->assertStringContainsString('data-currency="RON"', $html);
        $this->assertStringContainsString('data-locale="ro-RO"', $html);
        $this->assertStringNotContainsString('data-currency="USD"', $html);
        $this->assertDoesNotMatchRegularExpression("/x-data='[^']*'[^>]*'/", preg_replace('/\s+/', ' ', (string) preg_match('/<section[^>]*calculator-heading[^>]*>/s', $html, $m) ? $m[0] : ''));
        $this->assertSame('USD', $presentation->market($this->reportWithSelectiveReviewStep())['currency']);

        $noCountryInAddress = $this->reportWithSelectiveReviewStep();
        $noCountryInAddress->address = 'Strada Neculau, 700522 Iași';
        $this->assertSame('RON', $presentation->market($noCountryInAddress)['currency']);
        // Reports are always English; only market data (currency, locale, units) is local.
        $this->assertStringContainsString('$99/month per location', $html);
        $this->assertStringContainsString('Greplio growth audit', $html);
        $this->assertStringNotContainsString('Audit de creștere', $html);

        $english = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', ['report' => $this->reportWithSelectiveReviewStep()]);
        $this->assertStringContainsString('$99/month per location', $english);
        $this->assertStringContainsString('Greplio growth audit', $english);
        $this->assertStringNotContainsString('Audit de creștere', $english);
    }

    public function test_ai_manager_activation_does_not_misrepresent_paid_subscription(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', [
            'report' => $report,
        ]);

        $this->assertStringContainsString('Get started with Greplio', $html);
        $this->assertStringNotContainsString('Activate My AI Manager — $99/month', $html);
        $this->assertStringContainsString('not available to purchase yet', $html);
    }

    public function test_pdf_ai_manager_activation_is_honest(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $pdf = app(ProspectReportPdf::class)->configure(Pdf::loadView('prospects.report-pdf', compact('report')), $report);
        $output = $pdf->output();

        $textFile = tempnam(sys_get_temp_dir(), 'greplio-pdf-').'.txt';
        file_put_contents($textFile, $output);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($textFile).' - 2>/dev/null');
        unlink($textFile);

        $this->assertStringContainsString('Get started with Greplio', $text);
        $this->assertStringContainsString('not available to purchase yet', $text);
        $this->assertStringNotContainsString('Activate My AI Manager', $text);
    }

    public function test_heatmap_matrix_labels_ranks_and_keeps_unavailable_cells_neutral(): void
    {
        $points = [];

        for ($i = 0; $i < 49; $i++) {
            $points[] = match (true) {
                $i === 0 => ['lat' => 1, 'lng' => 1, 'position' => 2, 'status' => 'observed'],
                $i === 1 => ['lat' => 1, 'lng' => 1, 'position' => null, 'status' => 'provider_failure'],
                $i === 2 => ['lat' => 1, 'lng' => 1, 'position' => 14, 'status' => 'observed'],
                default => ['lat' => 1, 'lng' => 1, 'position' => null, 'status' => 'observed'],
            };
        }

        $matrix = app(ProspectReportPresentation::class)->heatmapMatrix([
            'points' => $points,
            'grid' => ['columns' => 7, 'rows' => 7],
            'radius_meters' => 1000,
        ], true);

        $this->assertCount(7, $matrix['rows']);
        $this->assertSame('2', $matrix['rows'][0][0]['label']);
        $this->assertSame('–', $matrix['rows'][0][1]['label']);
        $this->assertSame('14', $matrix['rows'][0][2]['label']);
        $this->assertSame(48, $matrix['valid']);
        $this->assertSame(1, $matrix['unavailable']);
        $this->assertSame(1, $matrix['top_three']);
        $this->assertSame(8.0, $matrix['average_found']);
        $this->assertSame('2.0 km wide', $matrix['extent']);
        $this->assertTrue($matrix['rows'][3][3]['center']);
        $this->assertFalse($matrix['rows'][0][0]['center']);
    }

    public function test_area_leaders_use_valid_observations_only_and_merge_scans(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $points = [['status' => 'observed', 'position' => 3], ['status' => 'observed', 'position' => null], ['status' => 'provider_failure', 'position' => null], ['status' => 'observed', 'position' => 1]];
        $report->search_visibility = ['geographic' => [
            [
                'keyword' => 'hvac repair',
                'observed_at' => '2026-12-20T17:01:54+00:00',
                'configuration' => ['grid_rows' => 10, 'grid_columns' => 10, 'depth' => 20, 'fingerprint' => 'fp-hvac-repair'],
                'points' => $points,
                'competitors' => [['name' => 'Rival One', 'place_id' => 'r1', 'rating' => 4.8, 'review_count' => 120, 'top_three_cells' => 2, 'top_ten_cells' => 3]],
            ],
            [
                'keyword' => 'drain cleaning',
                'observed_at' => '2026-12-20T17:02:54+00:00',
                'configuration' => ['grid_rows' => 10, 'grid_columns' => 10, 'depth' => 20, 'fingerprint' => 'fp-drain-cleaning'],
                'points' => $points,
                'competitors' => [
                    ['name' => 'Rival One', 'place_id' => 'r1', 'rating' => 4.8, 'review_count' => 120, 'top_three_cells' => 1, 'top_ten_cells' => 3],
                    ['name' => 'Rival Two', 'place_id' => 'r2', 'rating' => null, 'review_count' => null, 'top_three_cells' => 0, 'top_ten_cells' => 1],
                ],
            ],
            $this->historicalScan('hvac contractor near me', 'r1', 'Rival One'),
        ]];

        $leaders = app(ProspectReportPresentation::class)->areaLeaders($report);

        $this->assertSame(['Rival One', 'Rival Two'], array_column($leaders, 'name'));
        $this->assertSame('3 of 6', $leaders[0]['top_three']);
        $this->assertSame('6 of 6', $leaders[0]['top_ten']);
        $this->assertSame(50, $leaders[0]['top_three_share']);
        $this->assertSame(100, $leaders[0]['top_ten_share']);
        $this->assertSame(17, $leaders[1]['top_ten_share']);
        $this->assertSame([], app(ProspectReportPresentation::class)->areaLeaders($this->reportWithSelectiveReviewStep()));
    }

    public function test_full_comparison_renders_the_audited_sampled_rankings_not_zero(): void
    {
        $report = $this->reportWithSelectiveReviewStep();
        $report->search_visibility = [
            'geographic' => [
                [
                    'keyword' => 'dentist chicago',
                    'grid' => ['columns' => 2, 'rows' => 2],
                    'radius_meters' => 1000,
                    'points' => [
                        ['lat' => 41.8781, 'lng' => -87.6298, 'status' => 'observed', 'position' => 2],
                        ['lat' => 41.8791, 'lng' => -87.6288, 'status' => 'observed', 'position' => 5],
                        ['lat' => 41.8801, 'lng' => -87.6278, 'status' => 'observed', 'position' => null],
                        ['lat' => 41.8811, 'lng' => -87.6268, 'status' => 'provider_failure', 'position' => null],
                    ],
                    'competitors' => [
                        ['name' => 'Rival Dental', 'place_id' => 'r1', 'relationship' => 'direct', 'relevance' => 'direct', 'top_three_cells' => 1, 'top_ten_cells' => 3, 'category' => 'Dental clinic'],
                    ],
                ],
            ],
        ];
        $report->competitor_intelligence = [
            'competitors' => [
                ['name' => 'Rival Dental', 'place_id' => 'r1', 'relationship' => 'direct', 'relevance' => 'direct', 'top_three_cells' => 1, 'top_ten_cells' => 3, 'category' => 'Dental clinic', 'rating' => 4.8, 'review_count' => 90, 'address' => '10 Main St'],
            ],
        ];

        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', [
            'report' => $report,
        ]);

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query("//*[@data-section='competitors']//details[contains(., 'Full business comparison')]//tbody/tr");

        $this->assertSame(2, $rows->length);
        $cells = fn (\DOMNode $row): array => array_map(
            static fn (\DOMElement $cell): string => trim($cell->textContent),
            iterator_to_array($row->getElementsByTagName('td')),
        );
        $subject = $cells($rows->item(0));

        $this->assertSame('1 of 3', $subject[2]);
        $this->assertSame('2 of 3', $subject[3]);
    }

    /**
     * @return array<string, mixed>
     */
    private function historicalScan(string $keyword, string $placeId, string $name): array
    {
        return [
            'keyword' => $keyword,
            'observed_at' => '2026-12-19T17:00:00+00:00',
            'configuration' => ['grid_rows' => 7, 'grid_columns' => 7, 'depth' => 20, 'fingerprint' => 'fp-old-'.$keyword],
            'points' => array_fill(0, 49, ['status' => 'observed', 'position' => 1]),
            'competitors' => [['name' => $name, 'place_id' => $placeId, 'rating' => 4.8, 'review_count' => 120, 'top_three_cells' => 49, 'top_ten_cells' => 49]],
        ];
    }
}
