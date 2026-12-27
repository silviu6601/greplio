<?php

namespace App\Http\Controllers;

use App\Models\ProspectReport;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\ProfileOptimization\Score\Assessment\ServiceEntryCheck;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ProspectReportController extends Controller
{
    public function show(Request $request, string $token, ProspectReportAccessService $access): Response
    {
        $report = $access->resolve($token);
        $access->recordView($report, $request);
        $detailed = $request->boolean('detailed');
        $store = app(GrowthReportStore::class);

        if (! $detailed && config('growth_report.enabled') && $store->has($report)) {
            $file = $request->query('view') === 'evidence' ? 'evidence.html' : 'report.html';

            return $this->private(response($store->page($report, $file, $token)));
        }

        $growthState = ! $detailed && config('growth_report.enabled') ? $store->state($report) : null;

        return response()->view('prospects.report', compact('report', 'token', 'detailed', 'growthState'))
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /** The signed-in owner's way back to a report. Another account gets the same answer as a missing one. */
    public function mine(Request $request, ProspectReportAccessService $access, ?string $uuid = null): RedirectResponse
    {
        $ids = $access->claimed($request->user());
        $report = ProspectReport::query()->whereIn('id', $ids)->when($uuid !== null, fn ($query) => $query->where('uuid', $uuid))->get()
            ->filter->isAvailableToOwner()->sortBy(fn (ProspectReport $report) => $ids->search($report->getKey()))->first();
        abort_unless($report instanceof ProspectReport, 404, 'This report is unavailable or has expired.');

        return redirect()->route('prospect-reports.show', ['token' => $access->issueToken($report)]);
    }

    public function download(Request $request, string $token, ProspectReportAccessService $access, GrowthReportStore $store): Response
    {
        $report = $access->resolve($token);
        abort_unless(config('growth_report.enabled') && $store->has($report), 404);
        $access->recordView($report, $request, 'report_html_downloaded');

        return $this->private(response($store->page($report, 'report.html', null)))
            ->header('Content-Disposition', 'attachment; filename="greplio-growth-report.html"');
    }

    /** Is what the owner typed a service or an amenity? The answer is not saved to the report. */
    public function serviceCheck(Request $request, string $token, ProspectReportAccessService $access, GrowthReportStore $store, ServiceEntryCheck $check): JsonResponse
    {
        $report = $access->resolve($token);
        $data = $request->validate(['entry' => ['required', 'string', 'max:200']]);
        abort_unless(config('growth_report.enabled') && $store->has($report), 404);
        // A limit for each report, and one across all of them: anonymous visitors cause paid calls here.
        // The limit per visitor address keeps one person from using up everybody's.
        $limits = [$report->uuid => config('growth_report.service_checks_per_day'), 'from:'.hash('sha256', (string) $request->ip()) => config('growth_report.service_checks_per_day_per_address'), 'all' => config('growth_report.service_checks_per_day_total')];
        foreach ($limits as $scope => $limit) {
            $key = "growth-service-check:{$scope}:".now()->toDateString();
            Cache::add($key, 0, now()->addDay());
            abort_if(Cache::increment($key) > $limit, 429);
        }

        return response()->json(['type' => $check->classify($data['entry'], $this->serviceContext($report, $store))]);
    }

    /** @return array{category: string, services: array<int, string>} */
    private function serviceContext(ProspectReport $report, GrowthReportStore $store): array
    {
        $snapshot = $store->json($report, 'snapshot.json');

        return ['category' => (string) ($snapshot['own_categories'][0] ?? $report->category),
            'services' => array_values(array_column((array) data_get($snapshot, 'result.context.website_services', []), 'name'))];
    }

    private function private(Response $response): Response
    {
        return $response->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer');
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

        if ($request->user() !== null) {
            $access->claim($request->user(), $report->uuid);
        }

        return redirect()->route('plan.start');
    }
}
