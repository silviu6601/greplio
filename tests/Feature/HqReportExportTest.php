<?php

namespace Tests\Feature;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Filament\Dashboard\Resources\WeeklyReports\Pages\ViewWeeklyReport;
use App\Filament\Dashboard\Resources\WeeklyReports\Schemas\WeeklyReportInfolist;
use App\Mail\Greplio\HqReportMail;
use App\Models\WeeklyReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Mail;
use ReflectionClass;

class HqReportExportTest extends FeatureTest
{
    public function test_hq_report_view_has_pdf_download_and_email_actions(): void
    {
        $source = file_get_contents((new ReflectionClass(ViewWeeklyReport::class))->getFileName());

        $this->assertStringContainsString("Action::make('downloadPdf')", $source);
        $this->assertStringContainsString("Action::make('emailReport')", $source);
        $this->assertStringContainsString('Pdf::loadView', $source);
        $this->assertStringContainsString('HqReportMail', $source);
        $this->assertStringContainsString('Mail::to', $source);
        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('api_key', strtolower($source));
    }

    /**
     * Step 33B — the customer report detail is the executive contract, not the
     * legacy analyst dump. Legacy metric tables/ranking stay out of the
     * customer-facing view; audit detail lives behind "Measurement details".
     */
    public function test_hq_report_infolist_uses_the_executive_contract(): void
    {
        $source = file_get_contents((new ReflectionClass(WeeklyReportInfolist::class))->getFileName());
        $view = file_get_contents(resource_path('views/greplio/reports/executive-report.blade.php'));

        /*
         * Step 43 — the infolist now dispatches through the stored-report
         * wrapper so an Executive Business Review renders its own layout while
         * every other stored report keeps this executive contract.
         */
        $this->assertStringContainsString('greplio.reports.stored-report', $source);
        $wrapper = file_get_contents(resource_path('views/greplio/reports/stored-report.blade.php'));
        $this->assertStringContainsString('greplio.reports.executive-report', $wrapper);
        $this->assertStringContainsString('greplio.reports.executive-business-review', $wrapper);

        foreach ([
            'Executive summary',
            'Needs your attention',
            'What changed',
            'What Greplio did',
            'Observed outcomes',
            'By location',
            'What happens next',
            'Measurement details',
        ] as $heading) {
            $this->assertStringContainsString($heading, $view);
        }

        foreach (['Risky Reviews', 'Open Risk Alerts', 'Readable Report Tables', 'Location Ranking'] as $legacyTerm) {
            $this->assertStringNotContainsString($legacyTerm, $view);
            $this->assertStringNotContainsString($legacyTerm, $source);
        }

        $this->assertStringNotContainsString('profile_url', $view);
        $this->assertStringNotContainsString('raw_payload', $view);
    }

    public function test_hq_report_pdf_renders_without_raw_payloads(): void
    {
        $tenant = $this->createTenant();
        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly report summary.',
            'metrics' => [
                'total_new_reviews' => 4,
                'average_rating' => 4.5,
                'current_public_rating' => 4.6,
                'public_review_count' => 120,
            ],
            'recommended_actions' => ['Review unanswered reviews.'],
            'generated_at' => now(),
        ]);

        $pdf = Pdf::loadView('greplio.hq-reports.pdf', ['report' => $report])->output();

        $this->assertNotEmpty($pdf);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_hq_report_email_uses_mailer_without_external_delivery(): void
    {
        Mail::fake();
        $tenant = $this->createTenant();
        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::MONTHLY,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_scope_key' => 'all',
            'summary_text' => 'Monthly report summary.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        Mail::to('owner@example.test')->send(new HqReportMail($report, '%PDF-1.7 safe', 'greplio-hq-report.pdf'));

        Mail::assertQueued(HqReportMail::class);
    }
}
