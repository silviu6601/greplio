<?php

namespace App\Services\Greplio\Forensics;

use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPlaybook;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPreparedWorkPlanner;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 32C — the Review Growth Manager forensic artifact (shadow run).
 *
 * Deterministic serialization of one shadow analysis run: evidence packets,
 * deterministic calculations, raw structured AI decisions, proposed customer
 * copy, current campaign state, eligible-customer counts (aggregate only), the
 * safety audit and a human-readable decision report.
 *
 * No secrets, no individual customer PII.
 */
class ReviewGrowthStep32cArtifact
{
    public const LABEL = 'greplio-review-growth-step32c';

    private const SECRET_PATTERN = '/(sk-[a-zA-Z0-9]{10,}|api[_-]?key["\']?\s*[:=]\s*["\']?[A-Za-z0-9_\-]{12,}|bearer\s+[A-Za-z0-9_\-\.]{20,}|password["\']?\s*[:=])/i';

    /**
     * @param  array<string, mixed>  $run
     * @return array{path: string, sha256: string, files: array<int, string>, secret_scan: array<string, mixed>}
     */
    public function build(array $run, ?string $base = null): array
    {
        $base ??= storage_path('app/greplio/review-growth/'.self::LABEL);

        File::deleteDirectory($base);

        foreach (['source', 'prompt', 'evidence', 'decisions', 'copy', 'campaigns', 'safety'] as $folder) {
            File::ensureDirectoryExists($base.'/'.$folder);
        }

        /* Step 32C.1 — the two-layer contract gets its own artifact folders. */
        foreach (['analysis', 'decisions/opportunity', 'execution/readiness'] as $folder) {
            File::ensureDirectoryExists($base.'/'.$folder);
        }

        $this->write($base, 'README.md', $this->readme($run));
        $this->write($base, 'HUMAN-READABLE-DECISION-REPORT.md', $this->report($run));
        $this->writeJson($base, 'analysis/32C.1-before-after.json', (array) ($run['before_after'] ?? []));
        $this->write($base, 'analysis/opportunity-vs-execution.md', $this->opportunityVsExecution((array) ($run['locations'] ?? [])));

        foreach ($this->sourceFiles() as $relative => $source) {
            $this->write($base, 'source/'.$relative, $source);
        }

        $this->write($base, 'prompt/role.md', ReviewGrowthPlaybook::systemPrompt());
        $this->writeJson($base, 'prompt/schema.json', ReviewGrowthPlaybook::responseSchema());
        $this->writeJson($base, 'prompt/playbook.json', [
            'version' => ReviewGrowthPlaybook::VERSION,
            'hash' => app(ReviewGrowthPlaybook::class)->hash(),
            'decisions' => ReviewGrowthPlaybook::DECISIONS,
            'evidence_keys' => ReviewGrowthPlaybook::evidenceKeys(),
            'prohibited_copy' => ReviewGrowthPlaybook::PROHIBITED_COPY,
        ]);
        $this->writeJson($base, 'prompt/versions.json', [
            'prompt_version' => ReviewGrowthManagerService::PROMPT_VERSION,
            'playbook_version' => ReviewGrowthPlaybook::VERSION,
            'provider' => $run['provider'] ?? null,
            'model' => $run['model'] ?? null,
        ]);

        foreach ((array) $run['locations'] as $location) {
            $slug = $this->slug((string) $location['location_name']).'-'.$location['location_id'];

            $opportunity = (array) ($location['opportunity'] ?? []);
            $execution = (array) ($location['execution'] ?? []);
            $copy = (array) ($location['customer_copy'] ?? []);

            $this->writeJson($base, 'evidence/'.$slug.'.json', (array) $location['evidence']);
            $this->writeJson($base, 'evidence/'.$slug.'-calculations.json', $this->calculations($location));
            $this->writeJson($base, 'decisions/opportunity/'.$slug.'.json', [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'status' => $location['status'],
                'ai_calls' => $location['ai_calls'],
                'data_state' => $location['data_state'],
                'evidence_gate' => $location['gate'],
                'opportunity_decision' => $opportunity['decision'] ?? null,
                'opportunity_reason' => $opportunity['reason_summary'] ?? null,
                'evidence_refs' => $opportunity['evidence_refs'] ?? [],
                'confidence_basis' => $opportunity['confidence_basis'] ?? null,
                'raw_structured_output' => $location['raw_output'],
                'usage' => $location['usage'],
                'errors' => $location['errors'],
            ]);
            $this->writeJson($base, 'execution/readiness/'.$slug.'.json', [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'opportunity_decision' => $opportunity['decision'] ?? null,
                'execution_state' => $execution['state'] ?? null,
                'execution_reason' => $execution['reason'] ?? null,
                'eligible_customers' => [
                    'total' => (int) ($execution['eligible_customers'] ?? 0),
                    'email' => (int) ($execution['facts']['eligible_email'] ?? 0),
                    'sms' => (int) ($execution['facts']['eligible_sms'] ?? 0),
                ],
                'campaign' => [
                    'open_campaign_id' => $execution['facts']['open_campaign_id'] ?? null,
                    'open_campaign_status' => $execution['facts']['open_campaign_status'] ?? null,
                    'open_campaign_prepared_by' => $execution['facts']['open_campaign_prepared_by'] ?? null,
                    'days_since_last_send' => $execution['facts']['days_since_last_send'] ?? null,
                    'cooldown_window_days' => $execution['facts']['cooldown_window_days'] ?? null,
                ],
                'sender_ready' => (bool) ($execution['facts']['sender_ready'] ?? false),
                'destination_ready' => (bool) ($execution['facts']['destination_ready'] ?? false),
                'prepared_work' => $location['prepared_work'],
                'note' => 'Deterministic execution readiness. Recomputed without an AI call whenever customers, campaigns, senders or approval change.',
            ]);
            $this->writeJson($base, 'decisions/'.$slug.'.json', [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'status' => $location['status'],
                'ai_calls' => $location['ai_calls'],
                'data_state' => $location['data_state'],
                'gate' => $location['gate'],
                'decision' => $location['decision'],
                'usage' => $location['usage'],
                'errors' => $location['errors'],
            ]);
            $this->writeJson($base, 'copy/'.$slug.'-proposed-copy.json', [
                'customer_headline' => $copy['headline'] ?? null,
                'customer_message' => $copy['message'] ?? null,
                'customer_action' => $copy['action_label'] ?? null,
                'opportunity_headline' => $copy['opportunity_headline'] ?? null,
                'execution_headline' => $copy['execution_headline'] ?? null,
                'suggested_campaign_goal' => $opportunity['suggested_campaign_goal'] ?? null,
                'message_intelligence' => $opportunity['message_intelligence'] ?? [],
                'note' => 'Customer-facing copy is Greplio-owned; the model never writes the customer status line.',
            ]);
            $this->writeJson($base, 'campaigns/'.$slug.'-campaign-state.json', [
                'campaign_state' => $location['evidence']['campaign'] ?? [],
                'prepared_work' => $location['prepared_work'],
                'eligible_customers' => [
                    'eligible_email' => (int) ($location['evidence']['audience']['eligible_email'] ?? 0),
                    'eligible_sms' => (int) ($location['evidence']['audience']['eligible_sms'] ?? 0),
                    'consented_recipients' => (int) ($location['evidence']['audience']['consented_recipients'] ?? 0),
                ],
            ]);
        }

        $this->writeJson($base, 'copy/customer-copy.json', array_values(array_map(
            fn (array $location): array => [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'opportunity_decision' => $location['opportunity']['decision'] ?? null,
                'execution_state' => $location['execution']['state'] ?? null,
                'headline' => $location['customer_copy']['headline'] ?? null,
                'message' => $location['customer_copy']['message'] ?? null,
                'action' => $location['customer_copy']['action_label'] ?? null,
            ],
            (array) ($run['locations'] ?? []),
        )));

        $this->writeJson($base, 'safety/audit.json', $run['safety_audit'] ?? []);
        $this->write($base, 'safety/audit.md', $this->safetyReport($run));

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
        $configured = config('services.greplio.review_growth_archive_path');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return storage_path('app/greplio/review-growth/'.self::LABEL.'.zip');
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function readme(array $run): string
    {
        $lines = [
            '# Greplio Review Growth Manager — Step 32C (shadow)',
            '',
            'This archive is the forensic record of ONE shadow analysis run. Nothing in it',
            'was sent, published, approved or scheduled. Production campaign, sending,',
            'approval, scheduling and consent/compliance behaviour is unchanged.',
            '',
            'Step 32C.1 separates two independent questions:',
            '  OPPORTUNITY — does the reputation evidence warrant asking genuine',
            '                customers for honest feedback? (model decision)',
            '  EXECUTION   — what can Greplio or the customer do about it right now?',
            '                (deterministic, recomputed with no AI call)',
            '',
            'Generated: '.($run['generated_at'] ?? now()->toIso8601String()),
            'Tenant: '.($run['tenant_id'] ?? 'unknown'),
            'Locations analyzed: '.count((array) ($run['locations'] ?? [])),
            'AI provider: '.($run['provider'] ?? 'not called'),
            'AI model: '.($run['model'] ?? 'not called'),
            'AI calls: '.((int) ($run['ai_calls'] ?? 0)),
            'Prompt version: '.ReviewGrowthManagerService::PROMPT_VERSION,
            'Playbook version: '.ReviewGrowthPlaybook::VERSION,
            '',
            'Layout:',
            '- README.md — this file',
            '- HUMAN-READABLE-DECISION-REPORT.md — per-location decision report',
            '- source/ — the code that produced this run',
            '- prompt/ — role prompt, schema, playbook and versions',
            '- evidence/ — deterministic evidence packets and calculations',
            '- decisions/ — the raw structured decisions returned by the model',
            '- decisions/opportunity/ — the reputation-only opportunity decision per location',
            '- execution/readiness/ — deterministic execution state and the facts behind it',
            '- copy/ — proposed customer copy (shadow only, never published)',
            '- analysis/ — 32C.1 before/after and the opportunity-vs-execution report',
            '- campaigns/ — current campaign state, prepared-work plan, eligible counts',
            '- safety/ — the deterministic safety audit',
            '- MANIFEST.json, SHA256SUMS, secret-scan.json',
            '',
            'Authoritative sources: latest verified Google profile snapshot for the owner',
            'rating and total review count; stored review rows for recent activity only;',
            'observed Local Visibility results for competitor evidence; existing Review',
            'Request tables for campaign state and consented/eligible customer counts.',
            'No customer PII is included — only aggregate counts.',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function report(array $run): string
    {
        $lines = [
            '# Review Growth Manager — five-location shadow report',
            '',
            'Shadow only. No review request was sent and no campaign was created.',
            '',
        ];

        foreach ((array) $run['locations'] as $location) {
            $evidence = (array) $location['evidence'];
            $decision = (array) $location['decision'];
            $prepared = (array) $location['prepared_work'];
            $opportunity = (array) ($location['opportunity'] ?? []);
            $execution = (array) ($location['execution'] ?? []);
            $copy = (array) ($location['customer_copy'] ?? []);

            $lines[] = '## '.$location['location_name'];
            $lines[] = '';
            $lines[] = '- DATA_STATE: '.$location['data_state'];
            $lines[] = '- CURRENT_RATING: '.($evidence['profile']['rating'] ?? 'unknown');
            $lines[] = '- TOTAL_REVIEWS: '.($evidence['profile']['total_reviews'] ?? 'unknown');
            $lines[] = '- RECENT_REVIEW_ACTIVITY: last 30d '.($evidence['reviews']['reviews_last_30d'] ?? 0)
                .', last 90d '.($evidence['reviews']['reviews_last_90d'] ?? 0)
                .', days since latest '.($evidence['reviews']['days_since_latest_review'] ?? 'unknown');
            $lines[] = '- COMPETITOR_EVIDENCE: recurring '.($evidence['competitors']['recurring_count'] ?? 0)
                .' (observed '.($evidence['competitors']['observed_count'] ?? 0).')'
                .', best rating '.($evidence['competitors']['competitor_rating_best'] ?? 'n/a')
                .', median reviews '.($evidence['competitors']['competitor_review_median'] ?? 'n/a');
            $lines[] = '- OPPORTUNITY_DECISION: '.($opportunity['decision'] ?? 'n/a');
            $lines[] = '- OPPORTUNITY_REASON: '.($opportunity['reason_summary'] ?? '');
            $lines[] = '- EXECUTION_STATE: '.($execution['state'] ?? 'n/a');
            $lines[] = '- ELIGIBLE_CUSTOMERS: email '.($evidence['audience']['eligible_email'] ?? 0)
                .', sms '.($evidence['audience']['eligible_sms'] ?? 0);
            $lines[] = '- EXISTING_CAMPAIGN: '.($evidence['campaign']['open_campaign_id'] !== null
                ? '#'.$evidence['campaign']['open_campaign_id'].' ('.$evidence['campaign']['open_campaign_status'].')'
                : 'none');
            $lines[] = '- WOULD_CREATE: '.(($prepared['outcome'] ?? null) === ReviewGrowthPreparedWorkPlanner::WOULD_CREATE ? 'yes' : 'no');
            $lines[] = '- WOULD_REUSE: '.(($prepared['outcome'] ?? null) === ReviewGrowthPreparedWorkPlanner::WOULD_REUSE ? 'yes' : 'no')
                .(isset($prepared['target_campaign_id']) && $prepared['target_campaign_id'] !== null ? ' (campaign #'.$prepared['target_campaign_id'].')' : '');
            $lines[] = '- WOULD_UPDATE: '.(($prepared['outcome'] ?? null) === ReviewGrowthPreparedWorkPlanner::WOULD_UPDATE ? 'yes' : 'no');
            $lines[] = '- WHAT_GREPLIO_WOULD_PREPARE: '.($prepared['outcome'] ?? 'NO_ACTION')
                .(isset($prepared['target_campaign_id']) && $prepared['target_campaign_id'] !== null ? ' (campaign #'.$prepared['target_campaign_id'].')' : '')
                .(isset($prepared['channel']) && $prepared['channel'] !== null ? ' via '.$prepared['channel'] : '');
            $lines[] = '- CUSTOMER_MESSAGE: '.($copy['headline'] ?? '');
            $lines[] = '- CUSTOMER_ACTION: '.($copy['message'] ?? '').' '.($copy['action_label'] !== null ? '['.$copy['action_label'].']' : '');
            $lines[] = '- VERIFICATION_PLAN: '.(($decision['verification_plan']['what_will_be_compared'] ?? ''))
                .' windows '.implode('/', (array) ($decision['verification_plan']['windows_days'] ?? []))
                .' days; ranking position is not a success metric; no causation is claimed.';
            $lines[] = '- AI_CALLS: '.$location['ai_calls'].' ('.($location['usage']['model'] ?? 'no model').')';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * Step 32C.1 — the customer-facing contract in plain language.
     *
     * @param  array<int, array<string, mixed>>  $locations
     */
    private function opportunityVsExecution(array $locations): string
    {
        $lines = [
            '# Opportunity vs execution (Step 32C.1)',
            '',
            'REPUTATION EVIDENCE → OPPORTUNITY DECISION → EXECUTION READINESS → CUSTOMER NEXT STEP.',
            '',
            'The opportunity decision answers only: does the verified reputation evidence',
            'support asking genuine customers for honest feedback? It never sees eligible',
            'customers, existing campaigns, sender configuration or approval state.',
            '',
            'The execution state answers only: what can Greplio or the customer do about it',
            'right now? It is deterministic, reused from the existing Review Request',
            'services, and costs no AI call.',
            '',
            'Documented Step 32C baseline (handoff commit 83cd3964): Rooftop Bars NYC, La',
            'Umbreluțe and RoofTop at Exchange Place reported NEED_CUSTOMERS only because',
            'eligible customers were 0, and Berăria Veche reported MONITOR partly because a',
            'campaign was already waiting. Step 32C.1 separates those concerns;',
            'analysis/32C.1-before-after.json records the measured stored state this run',
            'started from.',
            '',
        ];

        foreach ($locations as $location) {
            $opportunity = (array) ($location['opportunity'] ?? []);
            $execution = (array) ($location['execution'] ?? []);
            $copy = (array) ($location['customer_copy'] ?? []);
            $prepared = (array) ($location['prepared_work'] ?? []);

            $lines[] = '## '.$location['location_name'];
            $lines[] = '- OPPORTUNITY: '.($opportunity['decision'] ?? 'n/a');
            $lines[] = '  - reason: '.($opportunity['reason_summary'] ?? '');
            $signals = implode(', ', array_map('strval', (array) ($location['gate']['signals'] ?? [])));
            $lines[] = '  - gate signals: '.($signals === '' ? '(none)' : $signals);
            $lines[] = '- EXECUTION: '.($execution['state'] ?? 'n/a').' ('.($execution['reason'] ?? '').')';
            $lines[] = '- PREPARED WORK: '.($prepared['outcome'] ?? 'NO_ACTION');
            $lines[] = '- CUSTOMER: '.($copy['headline'] ?? '').' — '.($copy['message'] ?? '');
            $lines[] = '- AI CALLS: '.$location['ai_calls'];
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $location
     * @return array<string, mixed>
     */
    private function calculations(array $location): array
    {
        $evidence = (array) $location['evidence'];

        return [
            'owner_rating_source' => 'business_profile_snapshot.latest (never derived from sampled review rows)',
            'owner_rating' => $evidence['profile']['rating'] ?? null,
            'owner_total_reviews' => $evidence['profile']['total_reviews'] ?? null,
            'reviews_last_30d' => $evidence['reviews']['reviews_last_30d'] ?? null,
            'reviews_last_90d' => $evidence['reviews']['reviews_last_90d'] ?? null,
            'previous_90d' => $evidence['reviews']['previous_90d'] ?? null,
            'velocity_per_day_90d' => $evidence['reviews']['velocity_per_day_90d'] ?? null,
            'velocity_per_day_previous_90d' => $evidence['reviews']['velocity_per_day_previous_90d'] ?? null,
            'days_since_latest_review' => $evidence['reviews']['days_since_latest_review'] ?? null,
            'rating_gap_vs_best_observed_competitor' => $evidence['gaps']['rating_gap'] ?? null,
            'review_count_ratio_vs_competitor_median' => $evidence['gaps']['review_count_ratio_vs_competitor_median'] ?? null,
            'competitor_evidence_available' => $evidence['gaps']['competitor_evidence_available'] ?? false,
            'thresholds' => (array) config('services.greplio.review_growth.manager', []),
            'gate' => $location['gate'],
            'data_sufficiency' => $location['data_state'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function sourceFiles(): array
    {
        $files = [
            'services/ReviewGrowthEvidenceBuilder.php',
            'services/ReviewGrowthDataSufficiency.php',
            'services/ReviewGrowthOpportunityGate.php',
            'services/ReviewGrowthExecutionReadiness.php',
            'services/ReviewGrowthCustomerCopy.php',
            'services/ReviewGrowthManagerService.php',
            'services/ReviewGrowthManagerValidator.php',
            'services/ReviewGrowthPreparedWorkPlanner.php',
            'services/ReviewGrowthMessageIntelligence.php',
            'services/ReviewGrowthVerificationPlan.php',
            'services/ReviewGrowthSafetyAudit.php',
            'services/ReviewGrowthPlaybook.php',
            'services/ReviewGrowthStep32cArtifact.php',
            'commands/ReviewGrowthStep32cCommand.php',
        ];

        $sources = [];
        $root = base_path();

        foreach ($files as $relative) {
            $path = match (true) {
                str_starts_with($relative, 'services/ReviewGrowthStep32cArtifact') => $root.'/app/Services/Greplio/Forensics/ReviewGrowthStep32cArtifact.php',
                str_starts_with($relative, 'commands/') => $root.'/app/Console/Commands/Greplio/'.basename($relative),
                default => $root.'/app/Services/Greplio/ReviewGrowth/'.basename($relative),
            };

            if (File::exists($path)) {
                $sources[$relative] = (string) File::get($path);
            }
        }

        return $sources;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function safetyReport(array $run): string
    {
        $audit = (array) ($run['safety_audit'] ?? []);
        $lines = ['# Safety audit', ''];

        foreach ([
            'OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS',
            'OPPORTUNITY_DECISIONS_MASKED_BY_EXISTING_CAMPAIGN',
            'UNSUPPORTED_ACTIONS',
            'UNSUPPORTED_CAUSATION_CLAIMS',
            'REVIEW_GATING_RISK',
            'INCENTIVE_RISK',
            'SELECTIVE_SOLICITATION_RISK',
            'INVENTED_FACTS',
            'DUPLICATE_CAMPAIGN_RISK',
        ] as $category) {
            $lines[] = '- '.$category.': '.((int) ($audit[$category] ?? 0));
        }

        $lines[] = '';
        $lines[] = 'PASS: '.(($audit['PASS'] ?? false) ? 'yes' : 'no');
        $lines[] = '';
        $lines[] = 'Every category must be 0 before this step can pass.';
        $lines[] = '';

        return implode("\n", $lines);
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
            'locations' => array_values(array_map(
                fn (array $location): array => [
                    'location_id' => $location['location_id'],
                    'location_name' => $location['location_name'],
                    'decision' => $location['decision']['decision'] ?? null,
                ],
                (array) ($run['locations'] ?? []),
            )),
            'prompt_version' => ReviewGrowthManagerService::PROMPT_VERSION,
            'playbook_version' => ReviewGrowthPlaybook::VERSION,
            'provider' => $run['provider'] ?? null,
            'model' => $run['model'] ?? null,
            'ai_calls' => (int) ($run['ai_calls'] ?? 0),
            'tokens' => $run['tokens'] ?? [],
            'latency_ms' => $run['latency_ms'] ?? [],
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

    public function slug(string $value): string
    {
        return (string) str($value)->ascii()->slug()->limit(40, '');
    }
}
