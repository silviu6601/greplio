<?php

namespace App\Services\Greplio\Forensics;

use App\Services\Greplio\Reports\ReportExecutiveIntelligence;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 33A — Reports executive value + truth audit forensic artifact.
 *
 * One shadow run: what the current production reporting does, what the stored
 * report periods actually are, the deterministic truth packets, the vNext
 * executive contract, CURRENT vs VNEXT comparisons, the safety audit and a
 * human-readable summary. No credentials, no customer PII.
 */
class ReviewReportStep33aArtifact
{
    public const LABEL = 'greplio-reports-step33a';

    private const SECRET_PATTERN = '/(sk-[a-zA-Z0-9]{10,}|api[_-]?key["\']?\s*[:=]\s*["\']?[A-Za-z0-9_\-]{12,}|bearer\s+[A-Za-z0-9_\-\.]{20,}|password["\']?\s*[:=])/i';

    /**
     * @param  array<string, mixed>  $run
     * @return array{path: string, sha256: string, files: array<int, string>, secret_scan: array<string, mixed>}
     */
    public function build(array $run, ?string $base = null): array
    {
        $base ??= storage_path('app/greplio/reports/'.self::LABEL);

        File::deleteDirectory($base);

        foreach (['current', 'architecture', 'period-audit', 'truth-packets', 'vnext', 'prompt', 'playbook', 'comparisons', 'evidence', 'screenshots', 'tests'] as $folder) {
            File::ensureDirectoryExists($base.'/'.$folder);
        }

        $this->write($base, 'README.md', $this->readme($run));
        $this->write($base, 'HUMAN-READABLE-REPORT.md', $this->report($run));

        /* current/ — what production does today, from persisted data only. */
        $this->writeJson($base, 'current/stored-reports.json', (array) $run['period_audit']);
        $this->writeJson($base, 'current/current-vs-vnext.json', $this->comparisons($run));
        $this->write($base, 'current/delivery-status.md', $this->deliveryStatus($run));

        /* architecture/ */
        $this->write($base, 'architecture/report-architecture.md', $this->architecture());
        $this->writeJson($base, 'architecture/report-generators.json', $this->generators());

        /* period-audit/ */
        $this->writeJson($base, 'period-audit/period-audit.json', (array) $run['period_audit']);
        $this->write($base, 'period-audit/canonical-period-rules.md', $this->canonicalRules($run));

        foreach ((array) $run['shadow'] as $key => $entry) {
            $this->writeJson($base, 'truth-packets/'.$key.'.json', (array) $entry['packet']);
            $this->writeJson($base, 'vnext/'.$key.'.json', [
                'key' => $key,
                'period' => $entry['packet']['period'],
                'scope' => $entry['packet']['scope'],
                'report' => $entry['report'],
                'ai' => $entry['ai'],
            ]);
            $this->writeJson($base, 'comparisons/'.$key.'-current-vs-vnext.json', [
                'key' => $key,
                'current' => $entry['current'],
                'vnext' => $entry['report'],
            ]);
        }

        /* prompt/ + playbook/ */
        $this->write($base, 'prompt/role.md', ReportExecutiveIntelligence::systemPrompt());
        $this->writeJson($base, 'prompt/schema.json', ReportExecutiveIntelligence::responseSchema());
        $this->writeJson($base, 'playbook/playbook.json', [
            'prompt_version' => ReportExecutiveIntelligence::PROMPT_VERSION,
            'playbook_version' => ReportExecutiveIntelligence::PLAYBOOK_VERSION,
            'summary_keys' => ReportExecutiveIntelligence::SUMMARY_KEYS,
            'prohibited_copy' => ReportExecutiveIntelligence::PROHIBITED_COPY,
        ]);

        /* evidence/ + safety */
        $this->writeJson($base, 'evidence/safety-audit.json', (array) $run['safety_audit']);
        $this->writeJson($base, 'evidence/runtime-fix.json', (array) ($run['runtime_fix'] ?? []));

        /* screenshots/ + tests/ — references, never binaries or secrets. */
        $this->write($base, 'screenshots/README.md', $this->screenshotsNote());
        $this->write($base, 'tests/README.md', $this->testsNote());

        $secretScan = $this->secretScan($base);
        $this->writeJson($base, 'secret-scan.json', $secretScan);
        $this->writeJson($base, 'MANIFEST.json', $this->manifest($run, $base));

        $sums = [];

        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }

            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }

        sort($sums);
        File::put($base.'/SHA256SUMS', implode("\n", $sums)."\n");

        $zipPath = $base.'.zip';
        File::delete($zipPath);

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach (File::allFiles($base) as $file) {
                $zip->addFile($file->getPathname(), basename($base).'/'.str_replace($base.'/', '', $file->getPathname()));
            }

            $zip->close();
        }

        return [
            'path' => $zipPath,
            'sha256' => hash_file('sha256', $zipPath),
            'files' => array_map(
                fn ($file): string => str_replace($base.'/', '', $file->getPathname()),
                File::allFiles($base),
            ),
            'secret_scan' => $secretScan,
        ];
    }

    public function archivePath(): string
    {
        $configured = config('services.greplio.reports_archive_path');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return storage_path('app/greplio/reports/'.self::LABEL.'.zip');
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function readme(array $run): string
    {
        return implode("\n", [
            '# Greplio Reports — Step 33A executive value + truth audit (shadow)',
            '',
            'This archive is the forensic record of ONE shadow audit run. No report email',
            'was sent, no SMS, no Google or Facebook write, and the production Reports UI',
            'was not redesigned. The only production change is the confirmed runtime fix.',
            '',
            'Generated: '.($run['generated_at'] ?? now()->toIso8601String()),
            'Tenant: '.($run['tenant_id'] ?? 'unknown'),
            'Stored reports audited: '.count((array) ($run['period_audit'] ?? [])),
            'Shadow reports: '.count((array) ($run['shadow'] ?? [])),
            'AI provider: '.($run['provider'] ?? 'not called'),
            'AI model: '.($run['model'] ?? 'not called'),
            'AI calls: '.(int) ($run['ai_calls'] ?? 0),
            'Prompt version: '.ReportExecutiveIntelligence::PROMPT_VERSION,
            '',
            'Layout: current/ architecture/ period-audit/ truth-packets/ vnext/ prompt/',
            'playbook/ comparisons/ evidence/ screenshots/ tests/ MANIFEST.json',
            'SHA256SUMS secret-scan.json. Aggregate counts only — no customer PII.',
            '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function report(array $run): string
    {
        $lines = [
            '# Reports vNext — CURRENT vs VNEXT (shadow)',
            '',
            'Shadow only. No report email was sent and the production Reports page is unchanged.',
            '',
        ];

        foreach ((array) $run['shadow'] as $key => $entry) {
            $packet = (array) $entry['packet'];
            $report = (array) $entry['report'];
            $current = $entry['current'];

            $lines[] = '## '.$key.' — '.$packet['period']['start'].' → '.$packet['period']['end']
                .' ('.count((array) $packet['scope']['location_names']).' locations)';
            $lines[] = '';
            $lines[] = '### CURRENT (production stored report)';
            $lines[] = $current === null
                ? '- no stored production report matches this exact period/scope'
                : '- report #'.$current['report_id'].' ('.$current['period_type'].'): '.$current['summary_text'];
            $lines[] = '';
            $lines[] = '### VNEXT executive summary';

            foreach ((array) $report['A_executive_summary'] as $line) {
                $lines[] = '- '.$line;
            }

            $lines[] = '';
            $lines[] = '### NEEDS YOUR ATTENTION';
            $attention = (array) $report['B_needs_your_attention']['items'];
            $lines[] = $attention === []
                ? '- Nothing needs your attention right now.'
                : '- '.count($attention).' item(s): '.collect($attention)->take(4)->pluck('what_needs_you')->implode(' · ');

            $lines[] = '';
            $lines[] = '### WHAT CHANGED';

            foreach (array_slice((array) $report['C_what_changed'], 0, 6) as $fact) {
                $lines[] = '- '.$fact['statement'];
            }

            $lines[] = '';
            $lines[] = '### WHAT GREPLIO DID';

            foreach ((array) $report['D_what_greplio_did'] as $bucket => $items) {
                foreach ((array) $items as $item) {
                    $lines[] = '- ['.$bucket.'] '.$item;
                }
            }

            $lines[] = '';
            $lines[] = '### OUTCOMES';
            $outcomes = (array) $report['E_outcomes'];

            foreach ((array) $outcomes['observed_change'] as $line) {
                $lines[] = '- observed: '.$line;
            }

            foreach ((array) $outcomes['too_early_to_judge'] as $line) {
                $lines[] = '- too early to judge: '.$line;
            }

            $lines[] = '- causation claimed: '.($outcomes['causation_claimed'] ? 'yes' : 'no');
            $lines[] = '';
            $lines[] = '### LOCATION PRIORITIES';

            foreach ((array) $report['F_location_priorities'] as $priority) {
                $lines[] = '- '.$priority['location_name'].' — '.$priority['status'].' — '.$priority['why_it_matters'].' → '.$priority['next_step'];
            }

            if ((array) $report['F_location_priorities'] === []) {
                $lines[] = '- all locations in scope are being monitored and none currently require HQ attention';
            }

            $lines[] = '';
            $lines[] = '### WHAT HAPPENS NEXT';

            foreach ((array) $report['G_what_happens_next'] as $line) {
                $lines[] = '- '.$line;
            }

            $lines[] = '';
            $lines[] = '- FACTS_WITH_EVIDENCE_COUNT: '.count((array) $packet['facts']);
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function comparisons(array $run): array
    {
        $out = [];

        foreach ((array) $run['shadow'] as $key => $entry) {
            $out[$key] = [
                'current_customer_summary' => $entry['current']['summary_text'] ?? null,
                'vnext_executive_summary' => $entry['report']['A_executive_summary'] ?? [],
                'needs_attention' => $entry['report']['B_needs_your_attention'] ?? [],
                'what_changed' => $entry['report']['C_what_changed'] ?? [],
                'what_greplio_did' => $entry['report']['D_what_greplio_did'] ?? [],
                'outcomes' => $entry['report']['E_outcomes'] ?? [],
                'location_priorities' => $entry['report']['F_location_priorities'] ?? [],
                'what_happens_next' => $entry['report']['G_what_happens_next'] ?? [],
                'facts_with_evidence_count' => count((array) ($entry['packet']['facts'] ?? [])),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function deliveryStatus(array $run): string
    {
        $rows = collect((array) $run['period_audit'])
            ->groupBy('DELIVERY_STATUS')
            ->map(fn ($group) => $group->count());

        $lines = ['# Delivery status (from persisted rows only)', ''];

        foreach ($rows as $status => $count) {
            $lines[] = '- '.$status.': '.$count.' report(s)';
        }

        $lines[] = '';
        $lines[] = 'Report origin is not stored on the report row today; it is derived from';
        $lines[] = 'period_type plus window shape (see period-audit/). Delivery status comes';
        $lines[] = 'from weekly_report_deliveries.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function architecture(): string
    {
        return <<<'MD'
# Current Reports architecture (audit)

## Surfaces
- `App\Filament\Dashboard\Pages\Reports` — the single customer Reports page
  (view `filament.dashboard.pages.reports`). Sections: Latest, What changed,
  Outcomes, Multi-location, History, Automatic reports, Delivery defaults.

## Generation
- `ReputationReportService` — the only generator: generateDaily/Weekly/Monthly/
  Custom + generateReport (upsert keyed on tenant + period type + window +
  scope key). Stores into `weekly_reports`.
- Manual flow: Reports page "Generate report" action (type, scope, location,
  period start, custom end) → ReputationReportService.
- Scheduled flow: `greplio:send-weekly-reports` (Mon 08:00) and
  `greplio:report-schedules:dispatch` for customer ReportSchedule rows
  (weekly/monthly/custom cadence + recipients).
- Adjacent persisted families in the same table: `customer_weekly` and
  `first_month` (customer-success loop, daily 07:30) and
  `monthly_value_review` (daily 07:45).

## Storage
- `weekly_reports`: period_type/start/end, location_scope(_key), location_ids,
  summary_text, metrics, recommended_actions, material_fingerprint, facts,
  lifecycle_window, status, ai_used/ai_model, generated_at.
- `weekly_report_deliveries`: per report/user/channel delivery + status.
- `report_schedules` (+ recipients): automatic report configuration.

## Delivery
- `WeeklyReportDeliveryService` + `SendWeeklyReportsCommand`; channels resolve
  through notification preferences; `HqReportMail` renders the report email.

## AI usage today
- The generator itself is deterministic (`ai_used` false on stored rows);
  report copy is template text from metrics.

## Rendering
- The Reports page composes existing artifacts on render: `WeeklyReport` rows,
  `GrowthAndIssuesSummaryService` (Outcomes), `GreplioHqIntelligenceService`
  (Multi-location), `GreplioCustomerSuccessLoopService` (Latest brief).
  No AI or provider calls happen while rendering.
MD;
    }

    /**
     * @return array<string, mixed>
     */
    private function generators(): array
    {
        return [
            'ReputationReportService' => ['daily', 'weekly', 'monthly', 'custom'],
            'customer_success_loop' => ['customer_weekly', 'first_month'],
            'monthly_value_review' => ['monthly_value_review'],
            'manual (Reports page + WeeklyReports resource)' => ['daily', 'weekly', 'monthly', 'custom range'],
            'legacy period types found in stored data' => (array) config('services.greplio.reports.legacy_period_types', []),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function canonicalRules(array $run): string
    {
        $audit = collect((array) $run['period_audit']);

        $lines = [
            '# Canonical period rules (designed in Step 33A, not yet productionized)',
            '',
            '- Weekly: Monday 00:00 → Sunday 23:59:59 in the tenant timezone.',
            '- Monthly: first → last day of the calendar month (tenant timezone).',
            '- One canonical report per (tenant, family, period, scope).',
            '- Manual/ad-hoc reports keep their exact window but are labelled Manual and',
            '  never presented as an automatic period.',
            '',
            '## Audit summary',
            '- stored reports: '.$audit->count(),
            '- canonical periods: '.$audit->where('CANONICAL_PERIOD', true)->count(),
            '- overlapping (duplicate-of another report): '.$audit->whereNotNull('DUPLICATE_OF')->count(),
            '- by origin: '.json_encode($audit->groupBy('ORIGIN')->map->count()->all()),
            '- by family: '.json_encode($audit->groupBy('FAMILY')->map->count()->all()),
            '',
        ];

        return implode("\n", $lines);
    }

    private function screenshotsNote(): string
    {
        return "# Screenshots\n\nStep 33A is a shadow/audit step; the only production UI change is the\nruntime fix. The DEV Reports page and its actions were exercised during the\naudit (see review.txt), and no screenshot binary is stored here to avoid\ncapturing customer data.\n";
    }

    private function testsNote(): string
    {
        return "# Tests\n\nFocused coverage lives in tests/Feature/ReportsStep33ATest.php:\nruntime regression (Reports → Add automatic report modal mounts), truth-packet\ndeterminism, conservative outcomes (no causation), repeated-issue aggregation,\nexecutive summary validation (no invented numbers / no gating / no causation),\nfingerprint reuse with zero AI calls, last-good on provider failure, no AI on\nreport render, and the admin-only archive download.\n";
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function manifest(array $run, string $base): array
    {
        $files = [];

        foreach (File::allFiles($base) as $file) {
            $files[str_replace($base.'/', '', $file->getPathname())] = hash_file('sha256', $file->getPathname());
        }

        ksort($files);

        return [
            'label' => self::LABEL,
            'generated_at' => $run['generated_at'] ?? now()->toIso8601String(),
            'tenant_id' => $run['tenant_id'] ?? null,
            'provider' => $run['provider'] ?? null,
            'model' => $run['model'] ?? null,
            'ai_calls' => (int) ($run['ai_calls'] ?? 0),
            'stored_reports' => count((array) ($run['period_audit'] ?? [])),
            'shadow_reports' => array_keys((array) ($run['shadow'] ?? [])),
            'safety_audit' => $run['safety_audit'] ?? [],
            'files' => $files,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function secretScan(string $base): array
    {
        $hits = [];

        foreach (File::allFiles($base) as $file) {
            $contents = (string) File::get($file->getPathname());

            if (preg_match(self::SECRET_PATTERN, $contents, $matches) === 1) {
                $hits[] = [
                    'file' => str_replace($base.'/', '', $file->getPathname()),
                    'pattern' => mb_substr($matches[1], 0, 8).'…',
                ];
            }
        }

        return [
            'scanned_at' => now()->toIso8601String(),
            'files_scanned' => count(File::allFiles($base)),
            'matches' => $hits,
            'clean' => $hits === [],
        ];
    }

    private function write(string $base, string $relative, string $contents): void
    {
        File::ensureDirectoryExists(dirname($base.'/'.$relative));
        File::put($base.'/'.$relative, $contents);
    }

    /**
     * @param  array<string, mixed>|array<int, mixed>  $payload
     */
    private function writeJson(string $base, string $relative, array $payload): void
    {
        $this->write($base, $relative, (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }
}
