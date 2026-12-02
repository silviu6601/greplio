<?php

namespace App\Console\Commands;

use App\Models\ProspectBudgetReservation;
use App\Models\ProspectProviderCall;
use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class ProfileAuditBenchmark extends Command
{
    protected $signature = 'profile-audit:benchmark
        {input : JSON file containing name, city and optional place_id/cid}
        {--limit=6 : Maximum number of businesses to execute}
        {--offset=0 : Start offset in the benchmark input}
        {--output= : JSON result path}
        {--pdf-dir= : Optional directory for report PDFs}
        {--ai : Enable AI prioritisation within the same authorized research budget}
        {--force : Ignore recent completed reports and run a fresh analysis}';

    protected $description = 'Run an explicitly authorized, internal-only comprehensive public profile audit benchmark.';

    public function handle(
        PublicProspectDiscoveryService $discovery,
        ProspectReportService $reports,
        ProspectReportAccessService $access,
    ): int {
        if (! config('profile_audit.internal_benchmark.enabled', false)) {
            $this->error('Internal profile-audit validation is disabled.');

            return self::FAILURE;
        }

        $inputPath = (string) $this->argument('input');
        $businesses = json_decode((string) @file_get_contents($inputPath), true);

        if (! is_array($businesses)) {
            $this->error('The benchmark input must be a JSON array.');

            return self::FAILURE;
        }

        config()->set('profile_audit.internal_benchmark.runtime_ai_enabled', (bool) $this->option('ai'));
        config()->set(
            'services.prospect_intelligence.ai_cost_limit_usd',
            (float) config('profile_audit.internal_benchmark.ai_operation_limit_usd', 1.00),
        );
        $startSpend = $this->spend();
        $limit = max(1, min(12, (int) $this->option('limit')));
        $offset = max(0, (int) $this->option('offset'));
        $results = [];

        foreach (array_slice($businesses, $offset, $limit) as $business) {
            if (! is_array($business) || blank($business['name'] ?? null) || blank($business['city'] ?? null)) {
                $results[] = ['input' => $business, 'status' => 'invalid_input'];

                continue;
            }

            try {
                $existing = $this->reusableReport($business);

                if ($existing instanceof ProspectReport) {
                    $results[] = $this->reportResult(
                        $existing,
                        (string) ($business['label'] ?? $business['name']),
                        $this->savePdf($existing, $access),
                    );

                    continue;
                }

                $search = $discovery->search(
                    (string) $business['name'],
                    (string) $business['city'],
                    internalValidation: true,
                );
                $candidate = $this->selectCandidate((array) $search->candidates, $business);

                if ($candidate === null) {
                    $results[] = [
                        'name' => $business['name'],
                        'city' => $business['city'],
                        'status' => 'identity_ambiguous_or_missing',
                        'candidate_count' => count((array) $search->candidates),
                    ];

                    continue;
                }

                $report = $reports->queue(
                    $search,
                    (string) $candidate['key'],
                    dispatch: false,
                    reuseExisting: false,
                );
                $report = $reports->buildInternalValidation($report);
                $pdfPath = $this->savePdf($report, $access);
                $results[] = $this->reportResult(
                    $report,
                    (string) ($business['label'] ?? $business['name']),
                    $pdfPath,
                );
            } catch (Throwable $exception) {
                $results[] = [
                    'name' => $business['name'],
                    'city' => $business['city'],
                    'status' => 'failed',
                    'error' => mb_substr($exception->getMessage(), 0, 500),
                ];
            }
        }

        config()->set('profile_audit.internal_benchmark.runtime_ai_enabled', null);

        $output = [
            'mode' => 'internal_validation',
            'public_redistribution' => false,
            'rights_attestation_created' => false,
            'ai_enabled' => (bool) $this->option('ai'),
            'registry_version' => (string) config('profile_audit.registry_version'),
            'generated_at' => now()->toIso8601String(),
            'budget_before_usd' => $startSpend,
            'budget_after_usd' => $this->spend(),
            'authorized_total_usd' => (float) config('profile_audit.internal_benchmark.authorized_total_usd'),
            'results' => $results,
        ];
        $outputPath = (string) ($this->option('output') ?: storage_path('app/private/profile-audit-benchmark.json'));
        $this->writeJson($outputPath, $output);
        $this->info('Benchmark completed: '.count($results).' businesses. Results: '.$outputPath);

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>|null
     */
    private function selectCandidate(array $candidates, array $business): ?array
    {
        if (filled($business['place_id'] ?? null)) {
            return collect($candidates)->firstWhere('place_id', (string) $business['place_id']);
        }

        if (filled($business['cid'] ?? null)) {
            return collect($candidates)->firstWhere('cid', (string) $business['cid']);
        }

        $matches = collect($candidates)->filter(
            fn (array $candidate): bool => $this->normalize((string) ($candidate['name'] ?? ''))
                === $this->normalize((string) $business['name']),
        );

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function reportResult(ProspectReport $report, string $label, ?string $pdfPath): array
    {
        return [
            'label' => $label,
            'status' => $report->status,
            'business_name' => $report->business_name,
            'address' => $report->address,
            'category' => $report->category,
            'place_id' => $report->place_id,
            'cid' => $report->cid,
            'identity_verification' => $report->identity_verification,
            'registry_version' => $report->registry_version,
            'coverage' => $report->coverage_summary,
            'sections' => $report->section_analysis,
            'strengths' => $report->strengths,
            'opportunities' => collect((array) $report->opportunities)
                ->map(fn (array $opportunity): array => $this->normalizeOpportunity($opportunity))
                ->values()
                ->all(),
            'limitations' => $report->limitations,
            'evidence_graph' => $report->evidence_graph,
            'website_evidence' => $report->website_evidence,
            'analysis_status' => $report->analysis_status,
            'provider_calls' => $report->providerCalls()
                ->get()
                ->map(fn (ProspectProviderCall $call): array => [
                    'operation' => $call->operation,
                    'status' => $call->status,
                    'cost_usd' => (float) $call->cost_usd,
                ])
                ->all(),
            'dataforseo_cost_usd' => (float) $report->actual_provider_cost_usd,
            'ai_cost_usd' => (float) $report->estimated_ai_cost_usd,
            'pdf_path' => $pdfPath,
        ];
    }

    private function savePdf(ProspectReport $report, ProspectReportAccessService $access): ?string
    {
        $directory = trim((string) $this->option('pdf-dir'));

        if ($directory === '') {
            return null;
        }

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException('The PDF directory could not be created.');
        }

        $access->issueToken($report);
        $filename = Str::slug($report->business_name).'-'.substr($report->uuid, 0, 8).'.pdf';
        $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;
        Pdf::loadView('prospects.report-pdf', compact('report'))
            ->setPaper('a4')
            ->setOption(['isRemoteEnabled' => false, 'isHtml5ParserEnabled' => true])
            ->save($path);

        return $path;
    }

    private function reusableReport(array $business): ?ProspectReport
    {
        if ((bool) $this->option('force')) {
            return null;
        }

        return ProspectReport::query()
            ->where('place_id', (string) ($business['place_id'] ?? '__missing__'))
            ->whereIn('status', ['completed', 'completed_partial'])
            ->where('expires_at', '>', now())
            ->where('observed_at', '>=', now()->subDay())
            ->when(
                (bool) $this->option('ai'),
                fn ($query) => $query->where('analysis_status', 'completed_with_ai'),
            )
            ->latest('observed_at')
            ->first();
    }

    private function spend(): ?float
    {
        try {
            return round(
                (float) ProspectBudgetReservation::query()->where('status', 'settled')->sum('actual_usd'),
                6,
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeJson(string $path, array $data): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException('The benchmark output directory could not be created.');
        }

        file_put_contents(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', $value)));
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function normalizeOpportunity(array $opportunity): array
    {
        $evidence = mb_strtolower(implode(' ', array_map('strval', (array) ($opportunity['evidence_keys'] ?? []))));
        $text = mb_strtolower(($opportunity['title'] ?? '').' '.($opportunity['observed'] ?? ''));
        [$field, $action] = match (true) {
            str_contains($evidence, 'search_visibility') => ['search_visibility', null],
            str_contains($evidence, 'work_hours') || str_contains($text, 'opening hours') || str_contains($text, 'hours') => ['regular_hours', 'confirm_opening_hours'],
            str_contains($evidence, 'services') || str_contains($text, 'services') => ['service_list', 'confirm_services'],
            str_contains($evidence, 'description') || str_contains($text, 'description') => ['business_description', 'confirm_business_description'],
            str_contains($evidence, 'phone') || str_contains($text, 'phone number') => ['primary_phone', 'confirm_primary_phone'],
            str_contains($evidence, 'website') || str_contains($evidence, 'business_urls') || str_contains($text, 'website') || str_contains($text, 'order online') || str_contains($text, 'booking') => ['website', 'confirm_website'],
            str_contains($evidence, 'media') || str_contains($text, 'photo') || str_contains($text, 'media') => ['media', 'upload_business_photo'],
            str_contains($evidence, 'review') || str_contains($evidence, 'rating') || str_contains($text, 'review') || str_contains($text, 'rating') => ['reviews', null],
            default => [$opportunity['field'] ?? 'public_profile', $opportunity['action_key'] ?? null],
        };

        return [...$opportunity, 'field' => $field, 'action_key' => $action];
    }
}
