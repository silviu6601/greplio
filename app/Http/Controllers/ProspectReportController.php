<?php

namespace App\Http\Controllers;

use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ProspectReportController extends Controller
{
    public function show(Request $request, string $token, ProspectReportAccessService $access): Response
    {
        $report = $access->resolve($token);
        $access->recordView($report, $request);
        $detailed = $request->boolean('detailed');

        return response()->view('prospects.report', compact('report', 'token', 'detailed'))
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function pdf(
        Request $request,
        string $token,
        ProspectReportAccessService $access,
        ProspectReportPdf $pdfRenderer,
    ): SymfonyResponse {
        $report = $access->resolve($token);
        $access->recordView($report, $request, 'report_pdf_downloaded');
        $defaults = app(ProspectReportPresentation::class)->calculatorProfile($report);
        $calculator = $pdfRenderer->calculatorAssumptions(
            $request->query('cv'),
            $request->query('cp'),
            $defaults['customer_value'],
            $defaults['customers'],
        );
        $pdf = $pdfRenderer->configure(
            Pdf::loadView('prospects.report-pdf', ['report' => $report, 'calculator' => $calculator]),
            $report,
        );

        return $pdf->download('greplio-public-profile-report-'.$report->uuid.'.pdf')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function beginConversion(
        Request $request,
        string $token,
        ProspectReportAccessService $access,
    ): RedirectResponse {
        $report = $access->resolve($token);
        $request->session()->put('prospect_conversion', [
            'report_uuid' => $report->uuid,
            'business_name' => $report->business_name,
            'address' => $report->address,
            'place_id' => $report->place_id,
            'cid' => $report->cid,
            'selected_at' => now()->toIso8601String(),
        ]);

        return redirect()->route('plan.start');
    }
}
