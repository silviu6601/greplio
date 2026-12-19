<?php

namespace App\Http\Controllers;

use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ConnectedFreeAuditReportController extends Controller
{
    public function pdf(
        string $connectionUuid,
        int $reportId,
        ProspectReportAccessService $access,
        ProspectReportPdf $pdfRenderer,
    ): SymfonyResponse {
        $report = $this->resolve($connectionUuid, $reportId);
        $access->recordView($report, request(), 'connected_report_pdf_downloaded');
        $calculator = $pdfRenderer->calculatorAssumptions(
            request()->query('cv'),
            request()->query('cp'),
        );
        $pdf = $pdfRenderer->configure(
            Pdf::loadView('prospects.report-pdf', ['report' => $report, 'calculator' => $calculator]),
            $report,
        );

        return $pdf->download('greplio-connected-profile-report-'.$report->uuid.'.pdf')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function activate(string $connectionUuid): RedirectResponse
    {
        $this->assertSessionConnection($connectionUuid);

        $connection = FreeAuditConnection::query()
            ->where('uuid', $connectionUuid)
            ->whereIn('status', ['selected', 'connected', 'completed'])
            ->first();

        abort_unless($connection instanceof FreeAuditConnection, 404);
        abort_unless(
            $connection->reports()->whereIn('status', ['completed', 'completed_partial'])->exists(),
            404,
            'This connection does not have a completed audit yet.',
        );

        session()->put('free_audit_conversion', [
            'connection_uuid' => $connection->uuid,
            'team_id' => $connection->team_id,
            'channel_id' => $connection->selected_channel_id,
            'business_name' => $connection->selected_channel_name,
            'selected_at' => now()->toIso8601String(),
        ]);

        return redirect()->route('plan.start');
    }

    private function resolve(string $connectionUuid, int $reportId): ProspectReport
    {
        $this->assertSessionConnection($connectionUuid);

        $report = ProspectReport::query()
            ->whereKey($reportId)
            ->where('audit_mode', 'connected')
            ->where('status', '!=', 'failed')
            ->whereHas('connection', fn ($query) => $query->where('uuid', $connectionUuid))
            ->first();

        abort_unless($report instanceof ProspectReport && $report->expires_at->isFuture(), 404, 'This report is unavailable or has expired.');

        return $report;
    }

    private function assertSessionConnection(string $connectionUuid): void
    {
        $sessionUuid = (string) session('free_audit_connection_uuid', '');

        abort_unless(
            $sessionUuid !== '' && hash_equals($sessionUuid, $connectionUuid),
            404,
            'This report is unavailable.',
        );
    }
}
