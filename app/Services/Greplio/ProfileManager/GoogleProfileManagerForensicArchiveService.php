<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Support\Greplio\Forensics\SecretScanPatterns;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Step 28A — private forensic artifact for the shadow Google Profile Manager.
 *
 * It packages the real profile facts, the current Health issues, the vNext
 * prioritized plans, the prompt, the active playbook, the source manifest and
 * the action-capability audit. Read-only: nothing here changes a profile or a
 * production decision, and no secrets are included.
 */
class GoogleProfileManagerForensicArchiveService
{
    public const ARCHIVE_NAME = 'greplio-google-profile-manager-step28a.zip';

    public const ROOT_DIR_NAME = 'greplio-google-profile-manager-step28a';

    public function __construct(
        private readonly GoogleProfilePlaybookService $playbook,
        private readonly GoogleProfileFactsBuilder $facts,
        private readonly GoogleProfileHealthService $currentHealth,
        private readonly GoogleProfileManagerIntelligenceEngine $engine,
    ) {}

    public function archivePath(): string
    {
        $configured = config('services.greplio.google_profile_manager_archive_path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : $this->baseDir().'/'.self::ARCHIVE_NAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Tenant $tenant): array
    {
        $root = $this->baseDir().'/'.self::ROOT_DIR_NAME;

        if (File::isDirectory($root)) {
            File::deleteDirectory($root);
        }

        File::ensureDirectoryExists($root.'/locations');

        $playbook = $this->playbook->active();
        $currentIssues = $this->currentHealth->issuesForTenant((int) $tenant->id);
        $analyses = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->get()
            ->keyBy('location_id');
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $entries = [];

        foreach ($locations as $location) {
            $analysis = $analyses->get($location->id);
            $context = $this->facts->build($location, $playbook['hash'] ?? null, GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
            $entry = [
                'location' => ['id' => (int) $location->id, 'name' => (string) $location->name],
                'verified_profile_facts' => $context['facts'],
                'source_warnings' => $context['warnings'],
                'current_health_issues' => $currentIssues
                    ->where('location_id', $location->id)
                    ->map(fn (array $issue): array => $issue)
                    ->values()
                    ->all(),
                'vnext' => $analysis === null ? null : [
                    'profile_state' => $analysis->profile_state,
                    'top_action' => $analysis->top_action,
                    'other_actions' => $analysis->other_actions,
                    'what_is_good' => $analysis->what_is_good,
                    'warnings' => $analysis->warnings,
                    'capability_audit' => $analysis->capability_audit,
                    'contract_valid' => $analysis->contract_valid,
                    'provider' => $analysis->provider,
                    'model' => $analysis->model,
                    'playbook_version' => $analysis->playbook_version,
                    'context_fingerprint' => $analysis->context_fingerprint,
                    'analyzed_at' => $this->iso($analysis->analyzed_at),
                ],
            ];

            $entries[] = $entry;
            File::put(
                $root.'/locations/'.$location->id.'-'.Str::slug((string) $location->name).'.json',
                (string) json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            );
        }

        $metrics = $this->metrics();

        File::put($root.'/metrics.json', (string) json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        File::put($root.'/playbook.json', (string) json_encode([
            'version' => $playbook['version'] ?? null,
            'hash' => $playbook['hash'] ?? null,
            'source_status' => $playbook['source_status'] ?? null,
            'refreshed_at' => $playbook['refreshed_at'] ?? null,
            'sections' => $playbook['sections'] ?? [],
            'sources' => $playbook['sources'] ?? [],
            'prompt_rules' => $playbook['prompt_rules'] ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/prompt.json', (string) json_encode($this->engine->promptForArtifact(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/source-manifest.json', (string) json_encode([
            'official_sources' => $playbook['sources'] ?? [],
            'note' => 'Raw pages are never stored or fed into the prompt; only the frozen structured sections are used.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/action-capability-audit.md', $this->capabilityAuditMarkdown());
        File::put($root.'/representative-cases.md', $this->representativeCasesMarkdown($entries));
        File::put($root.'/claim-state-evidence.json', (string) json_encode($this->claimStateEvidence($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/address-conflict-evidence.json', (string) json_encode($this->conflictEvidence($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/plan-comparison.md', $this->planComparisonMarkdown($tenant, $entries));
        $this->writeProduction($root, $tenant, $entries);

        /*
         * Step 35A — the Profile Health product-value forensic. Deterministic,
         * read-only, and additive to the existing Step 28A archive.
         */
        File::ensureDirectoryExists($root.'/step35a');
        $step35a = app(ProfileHealthStep35aForensics::class);

        foreach ($step35a->build($tenant) as $name => $contents) {
            File::put($root.'/step35a/'.$name, (string) $contents);
        }

        $step35a->copyScreenshots($root);

        /*
         * Step 35B — truth fixes and the KISS Profile Manager contract.
         */
        File::ensureDirectoryExists($root.'/step35b');
        $step35b = app(ProfileHealthStep35bForensics::class);

        foreach ($step35b->build($tenant) as $name => $contents) {
            File::put($root.'/step35b/'.$name, (string) $contents);
        }

        $step35b->copyScreenshots($root);

        File::put($root.'/README.md', $this->readme($tenant, $metrics, $playbook));

        $secretScan = $this->secretScan($root);
        $this->writeSums($root);

        $result = $this->zip($root, $secretScan, $metrics);
        File::put($root.'/secret-scan.json', (string) json_encode($secretScan, JSON_PRETTY_PRINT));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function metrics(): array
    {
        $path = $this->baseDir().'/private/latest-shadow-run.json';

        if (File::exists($path)) {
            $decoded = json_decode((string) File::get($path), true);

            if (is_array($decoded) && isset($decoded['metrics'])) {
                return (array) $decoded['metrics'];
            }
        }

        return ['note' => 'No shadow run summary found next to the archive; run greplio:google-profile-manager:shadow first.'];
    }

    private function capabilityAuditMarkdown(): string
    {
        $lines = [
            '# Action capability audit (verified against the codebase)',
            '',
            '- GREPLIO_CAN_DO: draft and publish Google Posts through the connected Business Profile workflow',
            '  (`LocationSeoSuggestion` + `BundleGooglePostPublisher` + `LocationSocialDestinationResolver`, which must',
            '  resolve a verified Google Business destination).',
            '- Review replies: published by a human through the existing review-reply workflow; not part of this plan.',
            '- OPEN_GOOGLE: every profile field edit — hours, special hours, phone, website, address, category, description,',
            '  photos, logo, cover, verification/claim. No Google Business Profile write API is integrated, so Greplio never',
            '  offers an automated button for these.',
            '- NEEDS_CUSTOMER_INFO: the business must supply the fact first (services, attributes, booking link, the right',
            '  primary category).',
            '',
            'Enforcement: the model may propose any capability, but `GoogleProfileActionRules` recomputes it from the',
            'verified facts. A GREPLIO_CAN_DO claim is only kept for post work with a verified destination; everything else',
            'is corrected and counted as an unsupported action in the metrics.',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function representativeCasesMarkdown(array $entries): string
    {
        $lines = ['# Representative current vs vNext cases', ''];
        $used = [];

        foreach ($entries as $entry) {
            $state = (string) data_get($entry, 'vnext.profile_state', 'UNKNOWN');

            if (isset($used[$state])) {
                continue;
            }

            $used[$state] = true;

            $lines[] = '## '.$entry['location']['name'].' — '.$state;
            $lines[] = '';
            $lines[] = 'Current Health issues: '.count((array) $entry['current_health_issues']);

            foreach ((array) $entry['current_health_issues'] as $issue) {
                $lines[] = '- '.$issue['title'].' — '.$issue['why'];
            }

            $top = data_get($entry, 'vnext.top_action');

            if (is_array($top)) {
                $lines[] = '';
                $lines[] = 'vNext top action: **'.$top['title'].'** ('.$top['issue_code'].', '.$top['action_capability'].')';
                $lines[] = 'Why: '.$top['why_it_matters'];
                $lines[] = 'Do: '.$top['recommended_action'];
                $lines[] = 'Fact basis: '.implode('; ', (array) $top['fact_basis']);
            }

            $lines[] = '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $playbook
     */
    private function readme(Tenant $tenant, array $metrics, array $playbook): string
    {
        $lines = [
            '# Greplio Google Profile Manager Intelligence — Step 28A shadow artifact',
            '',
            'Shadow only. No Google Business Profile was modified, no Post was published and no production Profile Health',
            'decision was changed. REAL_GOOGLE_WRITES = 0.',
            '',
            '## Tenant',
            '',
            '- tenant id: '.$tenant->id,
            '- locations packaged: '.($metrics['locations_analyzed'] ?? 'n/a'),
            '- playbook: `'.($playbook['version'] ?? 'unknown').'` ('.($playbook['source_status'] ?? 'unknown').')',
            '- prompt version: `'.GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION.'`',
            '',
            '## Contents',
            '',
            '- `locations/` — verified profile facts, current Health issues and the vNext prioritized plan per location.',
            '- `metrics.json` — current vs vNext metrics for this run.',
            '- `playbook.json` — the frozen structured guidance and its official sources.',
            '- `prompt.json` — the exact prompt contract and provider routing.',
            '- `source-manifest.json` — the bounded official sources and their fetch status.',
            '- `action-capability-audit.md` — what Greplio can and cannot perform.',
            '- `representative-cases.md` — one current-vs-vNext example per profile state.',
            '- `claim-state-evidence.json` — the exact provider fields behind any owner-verification statement.',
            '- `address-conflict-evidence.json` — provenance and class for every stored-vs-verified conflict.',
            '- `plan-comparison.md` — Step 28A vs Step 28A.1 plan size and the KISS cap.',
            '- `production/` — Step 28B wiring: the canonical switch, the page contract and the live QA evidence.',
            '- `secret-scan.json` — credential scan result (no secrets are included).',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private function claimStateEvidence(array $entries): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            $facts = (array) ($entry['verified_profile_facts']['verified_profile'] ?? []);
            $evidence = (array) ($facts['claimed_evidence'] ?? []);

            $rows[] = [
                'location_id' => $entry['location']['id'],
                'location_name' => $entry['location']['name'],
                'claimed_state' => $facts['claimed_state'] ?? 'unknown',
                'raw_structured_field' => $evidence['provider_field'] ?? null,
                'source_table_column' => ($evidence['source_table'] ?? null).'.'.($evidence['source_column'] ?? ''),
                'provider' => $evidence['provider'] ?? null,
                'provider_meaning' => $evidence['provider_meaning'] ?? null,
                'value' => $evidence['value'] ?? null,
                'synced_at' => $evidence['synced_at'] ?? null,
                'trust_level' => $evidence['trust'] ?? 'unknown',
                'customer_rule' => 'Owner-verification wording stays conditional: never state the profile is unclaimed as a fact.',
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'note' => 'Only the provider snapshot establishes claim state. Greplio never infers it from a missing website or empty fields.',
            'locations' => $rows,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private function conflictEvidence(array $entries): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            foreach ((array) ($entry['source_warnings'] ?? []) as $warning) {
                if (! is_array($warning) || ! str_starts_with((string) ($warning['code'] ?? ''), 'stored_vs_verified_')) {
                    continue;
                }

                $rows[] = [
                    'location_id' => $entry['location']['id'],
                    'location_name' => $entry['location']['name'],
                    'code' => $warning['code'],
                    'class' => $warning['class'] ?? 'unverified',
                    'customer_action_safe' => (bool) ($warning['customer_action_safe'] ?? false),
                    'message' => $warning['message'],
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'note' => 'A conflict whose class is greplio_record_needs_review is an internal location-record question and is never turned into a customer Google Profile task.',
            'conflicts' => $rows,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function planComparisonMarkdown(Tenant $tenant, array $entries): string
    {
        $current = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->get()
            ->keyBy('location_id');
        $previous = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', '!=', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->get()
            ->keyBy('location_id');

        $lines = [
            '# Step 28A → Step 28A.1 plan comparison',
            '',
            '| Location | 28A actions | 28A.1 customer actions | 28A.1 deferred |',
            '| --- | --- | --- | --- |',
        ];
        $before = 0;
        $after = 0;
        $deferred = 0;

        foreach ($entries as $entry) {
            $id = $entry['location']['id'];
            $old = $previous->get($id);
            $new = $current->get($id);
            $oldCount = $old === null ? 0 : count(array_filter(array_merge([$old->top_action], (array) $old->other_actions), 'is_array'));
            $newCount = $new === null ? 0 : count(array_filter(array_merge([$new->top_action], (array) $new->other_actions), 'is_array'));
            $deferredCount = $new === null ? 0 : count((array) ($new->deferred_actions ?? []));
            $before += $oldCount;
            $after += $newCount;
            $deferred += $deferredCount;

            $lines[] = '| '.$entry['location']['name'].' | '.$oldCount.' | '.$newCount.' | '.$deferredCount.' |';
        }

        $lines[] = '| **Total** | **'.$before.'** | **'.$after.'** | **'.$deferred.'** |';
        $lines[] = '';
        $lines[] = 'KISS contract: exactly one top action per location and at most three next actions. Everything else is a deferred finding, not a customer task.';
        $lines[] = '';
        $lines[] = 'Reviews awaiting replies are surfaced as a context signal to the Reviews workflow and never counted as a Google Profile action.';

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function zip(string $root, array $secretScan, array $metrics): array
    {
        $zipPath = $this->archivePath();
        File::ensureDirectoryExists(dirname($zipPath));

        if (File::exists($zipPath)) {
            File::delete($zipPath);
        }

        $zip = new ZipArchive;
        $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened === true) {
            foreach (File::allFiles($root) as $file) {
                $relative = str_replace($root.'/', '', $file->getPathname());
                $zip->addFile($file->getPathname(), self::ROOT_DIR_NAME.'/'.$relative);
            }

            $zip->close();
        }

        $valid = File::exists($zipPath) && (new ZipArchive)->open($zipPath) === true;

        return [
            'zip' => $zipPath,
            'root' => $root,
            'sha256' => File::exists($zipPath) ? hash_file('sha256', $zipPath) : null,
            'size_bytes' => File::exists($zipPath) ? (int) File::size($zipPath) : 0,
            'zip_valid' => $valid,
            'secret_scan' => $secretScan,
            'prompt_version' => GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
            'metrics' => $metrics,
        ];
    }

    /**
     * @return array{result: string, files_scanned: int, findings: array<int, string>}
     */
    private function secretScan(string $root): array
    {
        $findings = [];
        $scanned = 0;

        foreach (File::allFiles($root) as $file) {
            $relative = str_replace($root.'/', '', $file->getPathname());

            if (str_ends_with($relative, 'secret-scan.json')) {
                continue;
            }

            $scanned++;
            $contents = (string) File::get($file->getPathname());

            foreach (SecretScanPatterns::all() as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $findings[] = $relative;
                    break;
                }
            }
        }

        return [
            'result' => $findings === [] ? 'PASS' : 'FAIL',
            'files_scanned' => $scanned,
            'findings' => $findings,
        ];
    }

    private function writeSums(string $root): void
    {
        $lines = [];

        foreach (File::allFiles($root) as $file) {
            $relative = str_replace($root.'/', '', $file->getPathname());

            if ($relative === 'SHA256SUMS') {
                continue;
            }

            $lines[] = hash_file('sha256', $file->getPathname()).'  '.$relative;
        }

        sort($lines);
        File::put($root.'/SHA256SUMS', implode("\n", $lines)."\n");
    }

    /**
     * Step 28B — the production wiring evidence: the canonical switch, the page
     * contract, the live plan table and the browser QA summary.
     *
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function writeProduction(string $root, Tenant $tenant, array $entries): void
    {
        File::ensureDirectoryExists($root.'/production');

        $plans = app(GoogleProfileManagerProductionService::class);
        $table = [];
        $capabilities = [
            'GREPLIO_CAN_DO' => 0,
            'OPEN_GOOGLE' => 0,
            'NEEDS_CUSTOMER_INFO' => 0,
        ];

        foreach (Location::query()->where('tenant_id', $tenant->id)->orderBy('name')->get() as $location) {
            $plan = $plans->planForLocation($location);
            $fixFirst = $plan['fix_first'];

            if (is_array($fixFirst)) {
                $capability = (string) $fixFirst['capability'];
                $capabilities[$capability] = ($capabilities[$capability] ?? 0) + 1;
            }

            $table[] = [
                'location' => $plan['location_name'],
                'state' => $plan['state_label'],
                'fix_first' => is_array($fixFirst) ? $fixFirst['title'] : null,
                'capability' => is_array($fixFirst) ? $fixFirst['capability'] : null,
                'button' => is_array($fixFirst) ? $fixFirst['button_label'] : null,
                'next_actions' => count($plan['next_actions']),
                'other_improvements' => $plan['other_improvements_count'],
                'data_warning' => $plan['data_warning'] !== null,
                'refresh_pending' => (bool) $plan['refresh_pending'],
            ];
        }

        $summary = [
            'generated_at' => now()->toIso8601String(),
            'production_engine' => $plans->enabled() ? 'google-profile-manager (canonical)' : 'legacy profile health checklist',
            'rollback_path' => 'config services.greplio.google_profile_manager_canonical_enabled = false (env GREPLIO_GOOGLE_PROFILE_MANAGER_CANONICAL_ENABLED); legacy rows stay untouched',
            'config_keys' => [
                'services.greplio.google_profile_manager_canonical_enabled',
                'services.greplio.google_profile_playbook_version',
                'services.greplio.google_profile_playbook_refresh_enabled',
                'services.greplio.google_profile_manager_archive_path',
                'services.greplio.ai_manager.tasks.google_profile_manager.max_output_tokens',
                'services.greplio.ai_manager.tasks.google_profile_manager.reasoning_effort',
            ],
            'async_analysis_path' => 'App\\Jobs\\Greplio\\AnalyzeGoogleProfileManagerJob (redis-intelligence / profile-intelligence) dispatched by the verified profile sync and by greplio:google-profile-health:queue-stale',
            'fingerprint' => 'verified profile facts + conflict/trust state + playbook hash + prompt version',
            'last_good_plan' => 'a failed analysis keeps the last valid plan visible and is retryable',
            'page_contract' => [
                'rows' => 'one row per location',
                'columns' => ['Location', 'Profile state', 'Fix first', 'Why', 'Action', 'Other improvements'],
                'states' => ['Fix first', 'Improve', 'Up to date', 'Preparing plan'],
                'drawer_sections' => ['Profile summary', 'Fix first', 'Next improvements', 'What looks good', 'Other Greplio work', 'Data warning'],
                'max_next_actions' => GoogleProfileManagerResult::MAX_OTHER_ACTIONS,
            ],
            'capability_totals' => $capabilities,
            'stale_plans' => count($plans->staleLocationIds($tenant)),
            'plan_table' => $table,
            'issue_workflow' => $this->issueWorkflowSummary($tenant),
        ];

        File::put($root.'/production/production-wiring.json', (string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $lines = [
            '# Step 28B production wiring',
            '',
            '- Production engine: `'.$summary['production_engine'].'`',
            '- Rollback: '.$summary['rollback_path'],
            '- Async analysis: '.$summary['async_analysis_path'],
            '- Fingerprint: '.$summary['fingerprint'],
            '- Failed analysis: '.$summary['last_good_plan'],
            '- Stale plans at packaging time: '.$summary['stale_plans'],
            '',
            '## Page contract',
            '',
            '- One row per location: '.implode(' · ', $summary['page_contract']['columns']),
            '- States: '.implode(' · ', $summary['page_contract']['states']),
            '- Slide-over: '.implode(' · ', $summary['page_contract']['drawer_sections']),
            '- Capability totals: '.json_encode($capabilities),
            '',
            '| Location | State | Fix first | Capability | Button | Next | Warning |',
            '| --- | --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($table as $row) {
            $lines[] = '| '.$row['location'].' | '.$row['state'].' | '.($row['fix_first'] ?? '—')
                .' | '.($row['capability'] ?? '—').' | '.($row['button'] ?? '—').' | '.$row['next_actions']
                .' | '.($row['data_warning'] ? 'yes' : '—').' |';
        }

        $workflow = $summary['issue_workflow'];
        $lines[] = '';
        $lines[] = '## Issue workflow (Step 28B.1)';
        $lines[] = '';
        $lines[] = '- Identity: tenant + location + semantic issue key (a refreshed plan updates the same row).';
        $lines[] = '- Issues: '.$workflow['total'].' · needs action: '.$workflow['needs_action']
            .' · resolved: '.$workflow['resolved'].' · dismissed: '.$workflow['dismissed'];
        $lines[] = '- Verification: verified facts decide whether an issue is fixed; a still-detected user-resolved issue reopens, a dismissed one stays dismissed unless its condition signature changes.';
        $lines[] = '- Conflicts materialized as Google tasks: '.$workflow['conflict_issues'].' (must stay 0).';
        $lines[] = '- AI plan membership is never used for verification: only the deterministic predicates decide fixedness.';
        $lines[] = '';
        $lines[] = '### Predicate table';
        $lines[] = '';

        foreach ($workflow['predicates'] as $key => $condition) {
            $lines[] = '- `'.$key.'` → '.$condition;
        }

        $lines[] = '';
        $lines[] = '| Location | Issue | Status | Capability | Verified | Source | First detected |';
        $lines[] = '| --- | --- | --- | --- | --- | --- | --- |';

        foreach ($workflow['issues'] as $issue) {
            $lines[] = '| '.$issue['location'].' | '.$issue['title'].' | '.$issue['status'].' | '.$issue['capability']
                .' | '.($issue['verification_result'] ?? '—').' | '.($issue['verification_source'] ?? '—')
                .' | '.$issue['first_detected_at'].' |';
        }

        $qa = $this->latestProfileHealthBrowserQaSummary();
        $lines[] = '';
        $lines[] = '## Browser QA';
        $lines[] = '';

        if ($qa === null) {
            $lines[] = 'No Google Profile Health browser QA summary was found next to the archive.';
        } else {
            $lines[] = '- captured at: '.($qa['capturedAt'] ?? 'unknown');
            $lines[] = '- run dir: `'.($qa['runDir'] ?? '').'`';
            $lines[] = '- checks passed: '.(collect((array) ($qa['checks'] ?? []))->every(fn ($value): bool => $value === true) ? 'yes' : 'no')
                .' ('.count((array) ($qa['checks'] ?? [])).' checks)';
            $lines[] = '- provider requests during render: '.count((array) ($qa['providerRequests'] ?? []));
        }

        File::put($root.'/production/production-wiring.md', implode("\n", $lines)."\n");

        if ($qa !== null) {
            File::put($root.'/production/browser-qa.json', (string) json_encode($qa, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * Step 28B.1 — the persistent issue workflow snapshot.
     *
     * @return array<string, mixed>
     */
    private function issueWorkflowSummary(Tenant $tenant): array
    {
        $issues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->with('location')
            ->orderBy('location_id')
            ->orderBy('issue_role')
            ->orderBy('id')
            ->get();

        return [
            'total' => $issues->count(),
            'needs_action' => $issues->where('status', GoogleProfileHealthIssueStatus::NEEDS_ACTION)->count(),
            'resolved' => $issues->where('status', GoogleProfileHealthIssueStatus::RESOLVED)->count(),
            'dismissed' => $issues->where('status', GoogleProfileHealthIssueStatus::DISMISSED)->count(),
            'conflict_issues' => $issues->filter(fn (GoogleProfileHealthIssue $issue): bool => str_contains((string) $issue->issue_key, 'conflict'))->count(),
            'issues' => $issues->map(function (GoogleProfileHealthIssue $issue): array {
                $verification = (array) ($issue->verification ?? []);

                return [
                    'location' => (string) ($issue->location?->name ?? ''),
                    'issue_key' => (string) $issue->issue_key,
                    'title' => (string) $issue->title,
                    'status' => (string) $issue->status,
                    'capability' => (string) $issue->action_capability,
                    'first_detected_at' => $this->iso($issue->first_detected_at) ?? '—',
                    'how_to_fix_source' => (string) $issue->how_to_fix_source,
                    'verification_result' => $issue->verificationResult(),
                    'verification_source' => $issue->verificationSourceLabel(),
                    'verification_trust' => $verification['trust'] ?? null,
                    'last_verified_at' => $this->iso($issue->last_verified_at),
                ];
            })->values()->all(),
            'predicates' => GoogleProfileIssuePredicate::catalog(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestProfileHealthBrowserQaSummary(): ?array
    {
        $dirs = glob(base_path('.browser-qa/screenshots/google-profile-health-*')) ?: [];

        if ($dirs === []) {
            return null;
        }

        usort($dirs, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        foreach ($dirs as $dir) {
            $path = $dir.'/google-profile-health-summary.json';

            if (! File::exists($path)) {
                continue;
            }

            $decoded = json_decode((string) File::get($path), true);

            if (! is_array($decoded)) {
                continue;
            }

            return [
                'capturedAt' => $decoded['capturedAt'] ?? null,
                'runDir' => $decoded['runDir'] ?? null,
                'checks' => $decoded['checks'] ?? [],
                'providerRequests' => $decoded['providerRequests'] ?? [],
                'screenshots' => array_map(
                    fn ($shot): string => basename((string) $shot),
                    (array) ($decoded['screenshots'] ?? []),
                ),
            ];
        }

        return null;
    }

    private function baseDir(): string
    {
        $configured = config('services.greplio.google_profile_manager_archive_dir');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/greplio/google-profile-manager');
    }

    /**
     * Timestamps are date-cast at runtime but typed as strings by static
     * analysis, so both shapes are normalized here.
     */
    private function iso(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
