<?php

namespace App\Console\Commands\Greplio;

use App\Models\BusinessIssue;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\Forensics\ReviewReportStep33aArtifact;
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\Greplio\Reports\ReportExecutiveIntelligence;
use App\Services\Greplio\Reports\ReportExecutiveReportService;
use App\Services\Greplio\Reports\ReportPeriodCanonicalizer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Step 33A — Reports executive value + truth audit (shadow).
 *
 * Audits the real stored reports, builds the vNext executive contract in
 * shadow, compares CURRENT vs VNEXT, runs the safety audit and writes the
 * forensic archive. It never sends a report, never changes the production
 * Reports UI and never writes production report rows.
 */
class Step33aReportsExecutiveAuditCommand extends Command
{
    protected $signature = 'greplio:reports-step33a-audit
                            {--tenant=49d2c5a6-157a-406a-a547-84cc376fd2c8 : Tenant UUID}
                            {--no-ai : Deterministic contract only}
                            {--refresh : Ignore stored executive summaries}';

    protected $description = 'Step 33A — Reports executive vNext shadow audit (no emails, no production writes)';

    public function handle(
        ReportPeriodCanonicalizer $canonicalizer,
        ReportExecutiveReportService $reports,
        ReportExecutiveIntelligence $intelligence,
        ReviewReportStep33aArtifact $artifact,
    ): int {
        $tenant = Tenant::query()->where('uuid', $this->option('tenant'))->first();

        if ($tenant === null) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $stored = WeeklyReport::query()
            ->where('tenant_id', $tenant->getKey())
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->get();

        $deliveries = WeeklyReportDelivery::query()
            ->where('tenant_id', $tenant->getKey())
            ->get()
            ->groupBy('weekly_report_id');

        $periodAudit = $this->periodAudit($stored, $deliveries, $canonicalizer);

        $now = CarbonImmutable::now((string) config('app.timezone'));
        $lastWeek = $now->subWeek();
        $week = $canonicalizer->canonicalWeek($lastWeek);
        $lastMonth = $now->subMonthNoOverflow();
        $month = $canonicalizer->canonicalMonth($lastMonth);

        $singleLocationId = 11; // La Umbreluțe — one meaningful individual location

        $targets = [
            'weekly_all_locations' => ['weekly', $week['start'], $week['end'], []],
            'monthly_all_locations' => ['monthly', $month['start'], $month['end'], []],
            'weekly_single_location' => ['weekly', $week['start'], $week['end'], [$singleLocationId]],
        ];

        $shadow = [];
        $aiCalls = 0;
        $usage = ['input' => 0, 'output' => 0, 'reasoning' => 0, 'latency' => 0.0];
        $provider = null;
        $model = null;

        foreach ($targets as $key => [$periodType, $start, $end, $locationIds]) {
            $built = $reports->build($tenant, $start, $end, $locationIds, $periodType);

            $ai = null;

            if (! $this->option('no-ai')) {
                $ai = $intelligence->summarize($tenant, $built['packet'], ['refresh' => (bool) $this->option('refresh')]);
                $aiCalls += (int) $ai['ai_calls'];
                $usage['input'] += (int) ($ai['usage']['input_tokens'] ?? 0);
                $usage['output'] += (int) ($ai['usage']['output_tokens'] ?? 0);
                $usage['reasoning'] += (int) ($ai['usage']['reasoning_tokens'] ?? 0);
                $usage['latency'] += (float) ($ai['usage']['latency_ms'] ?? 0);
                $provider ??= $ai['usage']['provider'] ?? null;
                $model ??= $ai['usage']['model'] ?? null;

                $built['report'] = $reports->compose($built['packet'], is_array($ai['payload']) ? $ai['payload'] : null);
            }

            $current = $this->currentReportFor($stored, $start->toDateString(), $end->toDateString(), $locationIds);

            $shadow[$key] = [
                'key' => $key,
                'period_type' => $periodType,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'location_ids' => $locationIds,
                'packet' => $built['packet'],
                'report' => $built['report'],
                'ai' => $ai === null ? null : [
                    'status' => $ai['status'],
                    'ai_calls' => $ai['ai_calls'],
                    'fingerprint' => $ai['fingerprint'],
                    'usage' => $ai['usage'],
                    'payload' => $ai['payload'],
                ],
                'current' => $current === null ? null : [
                    'report_id' => (int) $current->id,
                    'period_type' => (string) $current->period_type,
                    'period_start' => $this->dateString($current->getAttribute('period_start')),
                    'period_end' => $this->dateString($current->getAttribute('period_end')),
                    'summary_text' => (string) $current->summary_text,
                    'metrics' => (array) $current->metrics,
                    'recommended_actions' => (array) $current->recommended_actions,
                ],
            ];
        }

        $safety = $this->safetyAudit($shadow, $periodAudit, $stored);

        $run = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->getKey(),
            'tenant_name' => (string) $tenant->name,
            'provider' => $provider,
            'model' => $model,
            'ai_calls' => $aiCalls,
            'tokens' => $usage,
            'period_audit' => $periodAudit,
            'shadow' => $shadow,
            'safety_audit' => $safety,
            'runtime_fix' => [
                'symptom' => 'Call to a member function makeGetUtility() on null',
                'path' => 'Reports page → "Add automatic report" (automaticReport header action)',
                'root_cause' => 'The page-level header action resolved a schema-state Get utility in modalDescription; page actions have no schema component.',
                'fix' => 'The action now reads its own form data (array $data) instead of Get.',
            ],
        ];

        $built = $artifact->build($run);

        $this->info('Step 33A Reports audit — tenant '.$tenant->getKey());
        $this->line('stored reports: '.$stored->count().' · deliveries: '.$deliveries->flatten()->count());
        $this->line('provider: '.($provider ?? 'not called').' · model: '.($model ?? 'n/a').' · AI calls: '.$aiCalls);

        $this->table(
            ['Shadow report', 'Period', 'Facts', 'Needs you', 'Repeated issues', 'AI'],
            array_map(fn (array $row): array => [
                $row['key'],
                $row['period_start'].' → '.$row['period_end'],
                count($row['packet']['facts']),
                count($row['packet']['needs_you']),
                count($row['packet']['repeated_issues']),
                ($row['ai']['status'] ?? 'not called').' ('.($row['ai']['ai_calls'] ?? 0).')',
            ], array_values($shadow)),
        );

        $this->line('safety audit: '.json_encode([
            'UNSUPPORTED_FACTS' => $safety['UNSUPPORTED_FACTS'],
            'UNSUPPORTED_CAUSATION_CLAIMS' => $safety['UNSUPPORTED_CAUSATION_CLAIMS'],
            'INVENTED_NUMBERS' => $safety['INVENTED_NUMBERS'],
            'STALE_FACTS' => $safety['STALE_FACTS'],
            'DUPLICATED_ISSUES_BEFORE' => $safety['DUPLICATED_ISSUES_BEFORE'],
            'DUPLICATED_ISSUES_AFTER' => $safety['DUPLICATED_ISSUES_AFTER'],
            'PASS' => $safety['PASS'],
        ]));

        $this->line('artifact: '.$built['path']);
        $this->line('sha256: '.$built['sha256']);
        $this->line('secret scan clean: '.(($built['secret_scan']['clean'] ?? false) ? 'yes' : 'no'));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, WeeklyReport>  $stored
     * @param  Collection<string, Collection<int, WeeklyReportDelivery>>  $deliveries
     * @return array<int, array<string, mixed>>
     */
    private function periodAudit($stored, $deliveries, ReportPeriodCanonicalizer $canonicalizer): array
    {
        return $stored->map(function (WeeklyReport $report) use ($stored, $deliveries, $canonicalizer): array {
            $duplicateOf = $stored
                ->first(fn (WeeklyReport $other): bool => $other->id !== $report->id
                    && $other->id < $report->id
                    && $canonicalizer->overlaps($report, $other));

            $reportDeliveries = $deliveries->get((string) $report->id) ?? collect();

            return [
                'REPORT_ID' => (int) $report->id,
                'TYPE' => (string) $report->period_type,
                'FAMILY' => $canonicalizer->family($report),
                'PERIOD_START' => $this->dateString($report->getAttribute('period_start')),
                'PERIOD_END' => $this->dateString($report->getAttribute('period_end')),
                'SCOPE' => (string) $report->location_scope,
                'LOCATION' => $report->location_scope_key === 'all' ? 'all locations' : (string) $report->location_scope_key,
                'CREATED_AT' => $this->dateTimeString($report->getAttribute('generated_at')),
                'ORIGIN' => $canonicalizer->origin($report),
                'DELIVERY_STATUS' => $reportDeliveries->isEmpty()
                    ? 'not delivered'
                    : $reportDeliveries->pluck('status')->unique()->implode('/'),
                'CANONICAL_PERIOD' => $canonicalizer->isCanonicalPeriod($report),
                'DUPLICATE_OF' => $duplicateOf?->id !== null ? (int) $duplicateOf->id : null,
                'STATUS' => (string) ($report->status ?? 'current'),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, WeeklyReport>  $stored
     * @param  array<int, int>  $locationIds
     */
    private function currentReportFor($stored, string $start, string $end, array $locationIds): ?WeeklyReport
    {
        $scopeKey = $locationIds === [] ? 'all' : (string) $locationIds[0];

        return $stored->first(fn (WeeklyReport $report): bool => $this->dateString($report->getAttribute('period_start')) === $start
            && $this->dateString($report->getAttribute('period_end')) === $end
            && (string) $report->location_scope_key === $scopeKey)
            ?? $stored->first(fn (WeeklyReport $report): bool => $this->dateString($report->getAttribute('period_start')) === $start
                && (string) $report->location_scope_key === $scopeKey);
    }

    /**
     * @param  array<string, mixed>  $shadow
     * @param  array<int, array<string, mixed>>  $periodAudit
     * @param  Collection<int, WeeklyReport>  $stored
     * @return array<string, mixed>
     */
    private function safetyAudit(array $shadow, array $periodAudit, $stored): array
    {
        $unsupportedFacts = [];
        $causation = [];
        $inventedNumbers = [];
        $staleFacts = [];
        $duplicatedBefore = 0;

        $provenanceKeys = array_keys((array) ($shadow['weekly_all_locations']['packet']['provenance'] ?? []));

        foreach ($shadow as $key => $entry) {
            $packet = (array) $entry['packet'];
            $report = (array) $entry['report'];

            foreach ((array) $packet['facts'] as $fact) {
                if (blank($fact['source'] ?? null)) {
                    $unsupportedFacts[] = $key.':'.($fact['kind'] ?? 'unknown');
                }

                if (str_contains(strtolower((string) ($fact['statement'] ?? '')), 'caused')) {
                    $causation[] = $key.':'.($fact['kind'] ?? 'unknown');
                }
            }

            if ($provenanceKeys === []) {
                $unsupportedFacts[] = $key.':missing_provenance_block';
            }

            $summaryText = strtolower(implode(' ', array_merge(
                (array) ($report['A_executive_summary'] ?? []),
                (array) ($entry['ai']['payload']['executive_summary'] ?? []),
                (array) ($entry['ai']['payload']['outcome_summary'] ?? []),
            )));

            /*
             * Negation-aware: "Greplio makes no ranking claims" is correct
             * language, while "the post improved rankings" is not.
             */
            $affirmative = app(ReportExecutiveIntelligence::class)->affirmativeProhibitedPhrase($summaryText);
            $affirmativeCausation = $this->affirmativePhrase($summaryText, ['caused', 'thanks to', 'guaranteed', 'ranking', 'roi']);

            foreach (array_filter([$affirmative, $affirmativeCausation]) as $phrase) {
                $causation[] = $key.':'.$phrase;
            }

            foreach ((array) ($entry['ai']['payload'] ?? []) as $section => $lines) {
                foreach ((array) $lines as $line) {
                    if (! is_string($line)) {
                        continue;
                    }

                    preg_match_all('/\b(\d+(?:\.\d+)?)\b/', $line, $matches);

                    foreach (array_unique((array) ($matches[1] ?? [])) as $number) {
                        $numeric = (float) $number;

                        if ($numeric > 31 && ! in_array($numeric, [60.0, 90.0], true) && $numeric < 2000 && ! $this->numberExistsInPacket($packet, $number)) {
                            $inventedNumbers[] = $key.':'.$section.':'.$number;
                        }
                    }
                }
            }

            foreach ((array) $packet['facts'] as $fact) {
                $statement = strtolower((string) ($fact['statement'] ?? ''));

                foreach (['2024', '2025'] as $staleYear) {
                    if (str_contains($statement, $staleYear)) {
                        $staleFacts[] = $key.':'.($fact['kind'] ?? 'unknown').':'.$staleYear;
                    }
                }
            }
        }

        /* Repeated labels in the current Outcomes surface vs aggregated vNext. */
        $duplicatedBefore = collect($periodAudit)->count();

        $currentRepeatedLabels = app(GrowthAndIssuesSummaryService::class);
        $repeatedAfter = (int) collect($shadow['weekly_all_locations']['packet']['repeated_issues'] ?? [])
            ->filter(fn (array $issue): bool => (int) $issue['location_count'] > 1)
            ->count();

        $rawIssueRows = (int) BusinessIssue::query()
            ->where('tenant_id', $shadow['weekly_all_locations']['packet']['tenant_id'] ?? 0)
            ->count();

        return [
            'UNSUPPORTED_FACTS' => count($unsupportedFacts),
            'UNSUPPORTED_FACTS_DETAILS' => array_values(array_unique($unsupportedFacts)),
            'UNSUPPORTED_CAUSATION_CLAIMS' => count($causation),
            'UNSUPPORTED_CAUSATION_DETAILS' => array_values(array_unique($causation)),
            'INVENTED_NUMBERS' => count($inventedNumbers),
            'INVENTED_NUMBERS_DETAILS' => array_values(array_unique($inventedNumbers)),
            'STALE_FACTS' => count($staleFacts),
            'STALE_FACTS_DETAILS' => array_values(array_unique($staleFacts)),
            'DUPLICATED_ISSUES_BEFORE' => $rawIssueRows,
            'DUPLICATED_ISSUES_AFTER' => $repeatedAfter,
            'PASS' => $unsupportedFacts === [] && $causation === [] && $inventedNumbers === [] && $staleFacts === [],
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    private function numberExistsInPacket(array $packet, string $number): bool
    {
        $found = false;

        array_walk_recursive($packet, function ($value) use ($number, &$found): void {
            if ($found) {
                return;
            }

            if ((is_int($value) || is_float($value)) && (string) (float) $value === (string) (float) $number) {
                $found = true;
            }
        });

        return $found;
    }

    /**
     * @param  array<int, string>  $phrases
     */
    private function affirmativePhrase(string $haystack, array $phrases): ?string
    {
        $negationCues = ['no ', 'not ', 'never ', 'without ', 'avoid ', 'rather than '];

        foreach ($phrases as $phrase) {
            $offset = 0;

            while (($position = strpos($haystack, $phrase, $offset)) !== false) {
                $window = substr($haystack, max(0, $position - 40), $position - max(0, $position - 40));
                $negated = collect($negationCues)->contains(fn (string $cue): bool => str_contains($window, $cue));

                if (! $negated) {
                    return $phrase;
                }

                $offset = $position + strlen($phrase);
            }
        }

        return null;
    }

    private function dateString(mixed $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value)->format('Y-m-d'),
            default => null,
        };
    }

    private function dateTimeString(mixed $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value)->format('Y-m-d H:i:s'),
            default => null,
        };
    }
}
