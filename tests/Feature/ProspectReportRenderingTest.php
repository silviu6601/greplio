<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPdf;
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

        $this->assertSame('Your audit in 30 seconds', $headings[0]);
        $this->assertSame('Audit methodology', $headings[array_search('Audit methodology', $headings)]);
        $this->assertSame('Greplio AI Manager', $headings[array_key_last($headings)]);

        $calculatorIndex = array_search('What could more customers mean for your business?', $headings);
        $aiManagerIndex = array_search('Greplio AI Manager', $headings);
        $this->assertSame($calculatorIndex + 1, $aiManagerIndex);

        $this->assertStringContainsString('Your audit in 30 seconds', $html);
        $this->assertStringContainsString('What could more customers mean for your business?', $html);
        $this->assertStringContainsString('Average revenue per new customer', $html);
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
}
