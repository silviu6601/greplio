<?php

namespace App\Services\Greplio\Forensics;

use App\Constants\GreplioLocalVisibilityDecision;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManager;
use App\Services\Greplio\LocalVisibility\LocalVisibilityGrowthPlaybook;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 31C — the Local Visibility Action Manager forensic artifact.
 *
 * Deterministic serialization of one shadow run: what Greplio measured, what
 * the Action Manager decided, what Greplio would prepare (and where), the
 * verification plan, and the audits behind it. No secrets, no raw provider
 * payloads.
 */
class LocalVisibilityStep31cArtifact
{
    public const LABEL = 'greplio-local-visibility-step31c';

    private const SECRET_PATTERN = '/(sk-[a-zA-Z0-9]{10,}|api[_-]?key["\']?\s*[:=]\s*["\']?[A-Za-z0-9_\-]{12,}|bearer\s+[A-Za-z0-9_\-\.]{20,}|password["\']?\s*[:=])/i';

    /**
     * @param  array<string, mixed>  $run
     * @return array{path: string, sha256: string, files: array<int, string>, secret_scan: array<string, mixed>}
     */
    public function build(array $run, ?string $base = null): array
    {
        $base ??= storage_path('app/greplio/local-visibility/'.self::LABEL);

        File::deleteDirectory($base);

        foreach (['current', 'context', 'search-quality', 'prompt', 'vnext', 'analysis'] as $folder) {
            File::ensureDirectoryExists($base.'/'.$folder);
        }

        $this->write($base, 'README.md', $this->readme($run));
        $this->writeJson($base, 'current/current-customer-actions.json', $this->currentCustomerActions($run));
        $this->write($base, 'current/screenshots-summary.md', $this->screenshotsSummary());
        $this->writeJson($base, 'current/proposed-customer-copy.json', $this->proposedCustomerCopy($run));
        $this->writeJson($base, 'current/customer-action-before-after.json', $this->customerActionBeforeAfter($run));
        $this->writeJson($base, 'analysis/action-relevance-audit.json', $this->actionRelevanceAudit($run));
        $this->write($base, 'analysis/action-relevance-human-readable.md', $this->actionRelevanceReport($run));
        /* Step 31D — production evidence. */
        $this->writeJson($base, 'production/canonical-decisions.json', $this->productionBlock($run, 'canonical-decisions'));
        $this->writeJson($base, 'production/targets.json', $this->productionBlock($run, 'targets'));
        $this->writeJson($base, 'production/fingerprint-state.json', $this->productionBlock($run, 'fingerprints'));
        $this->writeJson($base, 'production/verification-contract.json', $this->productionBlock($run, 'verification'));
        $this->writeJson($base, 'production/real-tenant-five-locations.json', $this->productionBlock($run, 'locations'));
        $this->write($base, 'analysis/shadow-vs-production.md', $this->shadowVsProduction($run));
        $this->write($base, 'analysis/customer-value-summary.md', $this->customerValueSummary($run));

        foreach ((array) $run['locations'] as $location) {
            $slug = $this->slug((string) $location['location_name']).'-'.$location['location_id'];
            $this->writeJson($base, 'context/location-'.$slug.'.json', $this->sanitize((array) $location['evidence']));
            $this->writeJson($base, 'vnext/raw-'.$slug.'.json', [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'status' => $location['status'],
                'ai_calls' => $location['ai_calls'],
                'raw_output' => $location['raw_output'],
            ]);
        }

        $this->writeJson($base, 'search-quality/tracked-search-audit.json', $this->searchAudit($run));
        $this->writeJson($base, 'search-quality/rejected-terms.json', $this->rejectedTerms($run));
        $this->writeJson($base, 'search-quality/proposed-repaired-sets.json', $this->proposedSets($run));

        $this->write($base, 'prompt/role.md', $this->promptRole());
        $this->write($base, 'prompt/prompt.md', $this->promptText());
        $this->writeJson($base, 'prompt/schema.json', $this->promptSchema());
        $this->writeJson($base, 'prompt/playbook.json', [
            'version' => LocalVisibilityGrowthPlaybook::VERSION,
            'hash' => app(LocalVisibilityGrowthPlaybook::class)->hash(),
            'guidance' => app(LocalVisibilityGrowthPlaybook::class)->guidance(),
        ]);

        $this->writeJson($base, 'vnext/parsed-decisions.json', $this->parsedDecisions($run));
        $this->write($base, 'vnext/five-location-report.md', $this->report($run));

        $this->write($base, 'analysis/current-vs-action-manager.md', $this->analysisCurrentVsActionManager($run));
        $this->write($base, 'analysis/maintenance-vs-business-action.md', $this->analysisMaintenanceVsBusiness());
        $this->write($base, 'analysis/grounding-audit.md', $this->analysisGrounding($run));
        $this->write($base, 'analysis/causation-audit.md', $this->analysisCausation($run));
        $this->write($base, 'analysis/stale-context-invalidation.md', $this->analysisStaleContext());
        $this->write($base, 'analysis/proposed-Step31D-UX.md', $this->analysisProposedUx($run));
        $this->write($base, 'analysis/31C.1-UI-simulation.md', $this->uiSimulation($run));

        $secretScan = $this->secretScan($base);
        $this->writeJson($base, 'secret-scan.json', $secretScan);

        $manifest = $this->manifest($run, $base);
        $this->writeJson($base, 'MANIFEST.json', $manifest);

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

    /**
     * @param  array<string, mixed>  $run
     */
    private function readme(array $run): string
    {
        return implode("\n", [
            '# Greplio — Step 31C Local Visibility Action Manager (shadow)',
            '',
            'Generated: '.$run['generated_at'],
            'Tenant: '.$run['tenant']['name'].' ('.$run['tenant']['uuid'].')',
            'Model: '.($run['provider']['model'] ?? 'not called').' via '.($run['provider']['provider'] ?? 'n/a'),
            'Prompt version: '.(string) $run['provider']['prompt_version'],
            'Playbook version: '.LocalVisibilityGrowthPlaybook::VERSION,
            '',
            'Step 31C is SHADOW for business interventions: it reports what Greplio WOULD prepare',
            '(and the exact target) but does not create Content Ideas, launch Review Requests or',
            'change any Google profile. Real Google writes: 0. Real Facebook writes: 0.',
            '',
            'Folders: current/, context/, search-quality/, prompt/, vnext/, analysis/.',
            'Files: MANIFEST.json, SHA256SUMS, secret-scan.json.',
            '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function currentCustomerActions(array $run): array
    {
        return [
            'step' => '31B frozen surface',
            'generated_at' => $run['generated_at'],
            'note' => 'What the live Local Visibility drawer shows today (measurement maintenance is Greplio work after Step 31C).',
            'locations' => array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'customer_status' => $location['customer_status'] ?? null,
                'business_decision' => $location['business_decision'] ?? null,
                'primary_customer_message' => $location['primary_customer_message'] ?? null,
                'secondary_greplio_status' => $location['secondary_greplio_status'] ?? null,
                'system_work' => array_column((array) $location['system_work'], 'action'),
                'customer_next_step' => $location['customer_next_step'] ?? null,
            ], (array) $run['locations']),
        ];
    }

    /**
     * Step 31C.1 — proposed customer copy (UI simulation, not productionised).
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function proposedCustomerCopy(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'note' => 'Simulation only: the live drawer keeps its current layout. NEXT STEP is always the customer value; system maintenance is secondary context.',
            'locations' => array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'CUSTOMER_STATUS' => $location['customer_status'] ?? null,
                'NEXT_STEP' => (string) ($location['customer_next_step']['title'] ?? ''),
                'WHY' => (string) ($location['customer_next_step']['why'] ?? ''),
                'GREPLIO_IS_HANDLING' => (string) ($location['secondary_greplio_status'] ?? ''),
                'CTA' => ($location['customer_next_step']['url'] ?? null) !== null
                    ? (string) $location['customer_next_step']['url']
                    : 'none',
                'SYSTEM_WORK' => array_column((array) $location['system_work'], 'action'),
            ], (array) $run['locations']),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function uiSimulation(array $run): string
    {
        $lines = [
            '# Step 31C.1 UI simulation — proposed customer copy',
            '',
            'Simulation only; the live drawer/table keep their approved layout. Rule: without a',
            'supported business action the NEXT STEP is plain "nothing to do" language and Greplio',
            'maintenance is shown underneath as secondary status.',
            '',
        ];

        foreach ((array) $run['locations'] as $location) {
            $lines[] = '## '.$location['location_name'].' ('.$location['customer_status'].')';
            $lines[] = '';
            $lines[] = 'NEXT STEP: '.$location['customer_next_step']['title'];
            $lines[] = '';
            $lines[] = 'WHY: '.$location['customer_next_step']['why'];
            $lines[] = '';
            $lines[] = 'GREPLIO IS HANDLING: '.($location['secondary_greplio_status'] ?? '—');
            $lines[] = '';
            $lines[] = 'CTA: '.(($location['customer_next_step']['url'] ?? null) !== null ? $location['customer_next_step']['url'] : 'none');
            $lines[] = '';
            $lines[] = 'INTERNAL (never shown): decision '.($location['payload']['decision'] ?? '—')
                .' · system work '.implode(', ', array_column((array) $location['system_work'], 'action'));
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function screenshotsSummary(): string
    {
        return implode("\n", [
            '# Screenshots summary',
            '',
            'The live drawer evidence for this step was captured with the authenticated browser QA run',
            '(.browser-qa/step31b3-drawer-qa.mjs → screenshots/step31b3/). Step 31C changes no layout:',
            'rendering proof stays valid for 31B.3 plus the customer-copy rule that measurement',
            'maintenance is never a customer task.',
            '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    /**
     * Step 31D — production evidence views over the run.
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function productionBlock(array $run, string $view): array
    {
        $production = array_map(fn (array $location): array => [
            'location_id' => $location['location_id'],
            'location' => $location['location_name'],
            'production' => (array) ($location['production'] ?? ['persisted' => false]),
        ], (array) $run['locations']);

        return match ($view) {
            'targets' => [
                'generated_at' => $run['generated_at'],
                'note' => 'Exact authorized targets only; a CTA exists only when the target still exists, belongs to the tenant and location, is actionable and matches the decision.',
                'targets' => array_map(fn (array $row): array => [
                    'location' => $row['location'],
                    'authorized_action_type' => $row['production']['authorized_action_type'] ?? null,
                    'target_type' => $row['production']['target_type'] ?? null,
                    'target_id' => $row['production']['target_id'] ?? null,
                    'cta_url' => $row['production']['cta_url'] ?? null,
                ], $production),
            ],
            'fingerprints' => [
                'generated_at' => $run['generated_at'],
                'note' => 'Unchanged fingerprint reuses the persisted decision: 0 paid calls. A changed fingerprint recomputes asynchronously and the customer sees a safe monitoring state meanwhile.',
                'state' => array_map(fn (array $row): array => [
                    'location' => $row['location'],
                    'context_fingerprint' => $row['production']['context_fingerprint'] ?? null,
                    'current' => (bool) ($row['production']['current'] ?? false),
                    'superseded_at' => $row['production']['superseded_at'] ?? null,
                    'prompt_version' => $row['production']['prompt_version'] ?? null,
                    'playbook_version' => $row['production']['playbook_version'] ?? null,
                    'provider' => $row['production']['provider'] ?? null,
                    'model' => $row['production']['model'] ?? null,
                    'generated_at' => $row['production']['generated_at'] ?? null,
                ], $production),
            ],
            'verification' => [
                'generated_at' => $run['generated_at'],
                'contract' => 'Completion is detected deterministically (campaign genuinely sent, profile issue verified fixed). Greplio then keeps measuring with the same eligible-search contract and reports IMPROVED / UNCHANGED / DECLINED / INSUFFICIENT_DATA. Language always says "after this action", never causation.',
                'recheck_after_cycles' => 1,
                'language' => [
                    'improved' => 'Visibility improved after this action.',
                    'unchanged' => 'Visibility was broadly unchanged after this action.',
                    'declined' => 'Visibility declined after this action.',
                    'insufficient' => 'We do not have enough comparable measurements yet.',
                ],
                'locations' => array_map(fn (array $row): array => [
                    'location' => $row['location'],
                    'action_completed_at' => $row['production']['action_completed_at'] ?? null,
                    'verification_started_at' => $row['production']['verification_started_at'] ?? null,
                    'verification_plan' => $row['production']['verification_plan'] ?? [],
                    'baseline_snapshot' => $row['production']['baseline_snapshot'] ?? [],
                    'result' => $row['production']['verification_result'] ?? [],
                ], $production),
            ],
            'locations' => [
                'generated_at' => $run['generated_at'],
                'tenant' => $run['tenant'],
                'locations' => $production,
            ],
            default => [
                'generated_at' => $run['generated_at'],
                'note' => 'The canonical persisted customer decision per location (single writer: LocalVisibilityCustomerDecisionService).',
                'decisions' => array_map(fn (array $row): array => [
                    'location' => $row['location'],
                    'decision' => $row['production']['decision'] ?? null,
                    'customer_status' => $row['production']['customer_status'] ?? null,
                    'customer_title' => $row['production']['customer_title'] ?? null,
                    'customer_reason' => $row['production']['customer_reason'] ?? null,
                    'secondary_greplio_status' => $row['production']['secondary_greplio_status'] ?? null,
                    'candidate_action_type' => $row['production']['candidate_action_type'] ?? null,
                    'authorized_action_type' => $row['production']['authorized_action_type'] ?? null,
                    'action_relevance_status' => $row['production']['action_relevance_status'] ?? null,
                    'action_relevance_reason' => $row['production']['action_relevance_reason'] ?? null,
                    'action_evidence_refs' => $row['production']['action_evidence_refs'] ?? [],
                    'playbook_basis' => $row['production']['playbook_basis'] ?? null,
                    'target_type' => $row['production']['target_type'] ?? null,
                    'target_id' => $row['production']['target_id'] ?? null,
                    'cta_url' => $row['production']['cta_url'] ?? null,
                    'lifecycle_state' => $row['production']['lifecycle_state'] ?? null,
                ], $production),
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function shadowVsProduction(array $run): string
    {
        $lines = [
            '# Shadow vs production',
            '',
            'Step 31C/31C.1/31C.2 produced the shadow contract; Step 31D made it canonical production',
            'behaviour without a second manager: `LocalVisibilityCustomerDecisionService` runs the same',
            'Action Manager + relevance gate and persists the customer contract, and the page renders',
            'only persisted state (no AI on render, row click or drawer open).',
            '',
            '| Location | Shadow candidate | Production authorized | Customer status | Target |',
            '| --- | --- | --- | --- | --- |',
        ];

        foreach ((array) $run['locations'] as $location) {
            $production = (array) ($location['production'] ?? []);
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s:%s |',
                $location['location_name'],
                (string) ($location['action_before']['title'] ?? 'none'),
                (string) ($production['authorized_action_type'] ?? 'none'),
                (string) ($production['customer_status'] ?? ''),
                (string) ($production['target_type'] ?? 'none'),
                (string) ($production['target_id'] ?? ''),
            );
        }

        $lines[] = '';
        $lines[] = 'All Google Post proposals remain suppressed for Local Visibility; the one surviving';
        $lines[] = 'action is supported by measurable reputation evidence and routes to the exact campaign.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function customerValueSummary(array $run): string
    {
        $supported = 0;
        $monitoring = 0;

        foreach ((array) $run['locations'] as $location) {
            $production = (array) ($location['production'] ?? []);
            ((string) ($production['authorized_action_type'] ?? '') !== '') ? $supported++ : $monitoring++;
        }

        return implode("\n", [
            '# Customer value summary',
            '',
            'Supported customer actions: '.$supported,
            'Monitoring / gathering data: '.$monitoring,
            '',
            'The customer never sees measurement machinery. A location either shows one supported',
            'action with an exact CTA, or plain "nothing to change" monitoring language. Prepared',
            'workflow state is read, never written: no Google writes, no Facebook writes, no',
            'review-request sends.',
            '',
        ]);
    }

    /**
     * Step 31C.2 — the Action Relevance Gate audit for every location.
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function actionRelevanceAudit(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'gate' => 'Deterministic: measured problem + verified condition + action addressing it + playbook basis + existing target + verification plan. Prepared work alone is never sufficient.',
            'locations' => array_map(fn (array $location): array => $this->relevanceRow($location), (array) $run['locations']),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function actionRelevanceReport(array $run): string
    {
        $lines = [
            '# Action relevance audit — human readable',
            '',
            'The Action Manager may propose an action; the deterministic relevance gate authorizes it',
            'before the customer sees it. Prepared work existing elsewhere is never enough.',
            '',
        ];

        foreach ((array) $run['locations'] as $location) {
            $row = $this->relevanceRow($location);

            $lines[] = '## '.$location['location_name'];
            $lines[] = '';
            $lines[] = 'MEASURED_PROBLEM: '.$row['MEASURED_PROBLEM'];
            $lines[] = 'VERIFIED_CONDITION: '.$row['VERIFIED_CONDITION'];
            $lines[] = 'PROPOSED_ACTION (Action Manager): '.$row['PROPOSED_ACTION'];
            $lines[] = 'ACTION_TARGET: '.$row['ACTION_TARGET'];
            $lines[] = 'PLAYBOOK_SUPPORT: '.($row['PLAYBOOK_SUPPORT'] ?: '—');
            $lines[] = 'RELEVANCE_RESULT: '.$row['RELEVANCE_RESULT'];
            $lines[] = 'CUSTOMER_ACTION_AFTER_GATE: '.$row['CUSTOMER_ACTION_AFTER_GATE'];
            $lines[] = 'VERIFICATION_PLAN: recheck after '.(int) ($row['VERIFICATION_PLAN']['recheck_after_cycles'] ?? 1).' weekly cycle(s) · '.(string) ($row['VERIFICATION_PLAN']['what_will_be_compared'] ?? '');
            $lines[] = 'EVIDENCE_REFS: '.json_encode($row['EVIDENCE_REFS'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function customerActionBeforeAfter(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'note' => 'BEFORE is what the Action Manager proposed; AFTER is what the relevance gate authorized for the customer.',
            'locations' => array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'BEFORE' => (string) ($location['action_before']['title'] ?? 'nothing to change yet'),
                'BEFORE_TARGET' => $location['action_before']['target'] ?? null,
                'AFTER' => (string) ($location['action_after']['title'] ?? 'Nothing to change right now'),
                'AFTER_TARGET' => ($location['action_after']['target_type'] ?? null) !== null
                    ? (string) $location['action_after']['target_type'].':'.json_encode($location['action_after']['target_id'])
                    : 'none',
                'RELEVANCE_RESULT' => (string) ($location['action_relevance']['action_relevance_status'] ?? 'NO_CANDIDATE'),
                'CUSTOMER_STATUS' => (string) ($location['customer_status'] ?? ''),
            ], (array) $run['locations']),
        ];
    }

    /**
     * @param  array<string, mixed>  $location
     * @return array<string, mixed>
     */
    private function relevanceRow(array $location): array
    {
        $relevance = (array) ($location['action_relevance'] ?? []);
        $before = (array) ($location['action_before'] ?? []);
        $after = $location['action_after'] ?? null;
        $decision = (array) ($location['payload'] ?? []);

        $status = (string) ($relevance['action_relevance_status']
            ?? (($before['decision'] ?? null) === null ? 'NO_CANDIDATE' : 'UNSUPPORTED'));

        return [
            'location' => $location['location_name'],
            'MEASURED_PROBLEM' => (string) ($location['measured_problem'] ?? ''),
            'VERIFIED_CONDITION' => (string) ($relevance['action_relevance_reason'] ?? ($decision['plain_language_problem'] ?? '')),
            'PROPOSED_ACTION' => trim((string) ($before['title'] ?? '')) !== ''
                ? (string) $before['title'].' ('.(string) ($before['action_type'] ?? '').')'
                : 'none proposed',
            'ACTION_TARGET' => ($relevance['target_type'] ?? null) !== null
                ? (string) $relevance['target_type'].':'.json_encode($relevance['target_id'] ?? null)
                : 'none',
            'PLAYBOOK_SUPPORT' => (string) ($relevance['playbook_basis'] ?? ''),
            'RELEVANCE_RESULT' => $status,
            'CUSTOMER_ACTION_AFTER_GATE' => is_array($after)
                ? (string) ($after['title'] ?? '')
                : 'Nothing to change right now',
            'TARGET_TYPE' => $after['target_type'] ?? ($relevance['target_type'] ?? null),
            'TARGET_ID' => $after['target_id'] ?? ($relevance['target_id'] ?? null),
            'VERIFICATION_PLAN' => (array) ($decision['verification_plan'] ?? []),
            'EVIDENCE_REFS' => (array) ($relevance['action_evidence_refs'] ?? []),
        ];
    }

    private function searchAudit(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'rule' => 'Deterministic quality gate: empty/near-empty phrase, duplicated words, too many words, stale geography, mangled geography, ungrounded category, internal/system wording, unsupported script, duplicate term, maximum count.',
            'locations' => array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'limit' => $location['search_quality_audit']['limit'],
                'tracked' => count($location['search_quality_audit']['valid']) + count($location['search_quality_audit']['rejected']),
                'valid' => $location['search_quality_audit']['valid'],
                'rejected' => $location['search_quality_audit']['rejected'],
            ], (array) $run['locations']),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function rejectedTerms(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'rejected' => array_values(array_filter(array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'terms' => $location['search_quality_audit']['rejected'],
            ], (array) $run['locations']), fn (array $row): bool => $row['terms'] !== [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function proposedSets(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'note' => 'Deterministic repaired sets derived from verified context; Step 31D applies them.',
            'locations' => array_map(fn (array $location): array => [
                'location' => $location['location_name'],
                'current_valid' => $location['search_quality_audit']['valid'],
                'proposed_replacements' => $location['search_quality_audit']['proposed_replacements'],
            ], (array) $run['locations']),
        ];
    }

    private function promptRole(): string
    {
        return implode("\n", [
            '# Role',
            '',
            "You are Greplio's Local Growth Manager.",
            '',
            'You do not describe SEO data. You decide whether the business should do anything now.',
            'Only the supplied measured visibility evidence and verified Greplio business context may',
            'be used. If the evidence is weak you choose NO_ACTION_MONITOR. If a useful intervention is',
            'supported you recommend exactly one highest-value, low-risk experiment that Greplio can',
            'help perform. You never claim that an action caused or will cause a Google ranking change:',
            'local results depend on relevance, distance and prominence, and the exact weighting is',
            'unknown. You never manufacture services, business facts, competitor motives or ranking',
            'causes, and you prefer doing work for the customer over assigning them another task.',
            '',
        ]);
    }

    private function promptText(): string
    {
        /** @var LocalVisibilityActionManager $manager */
        $manager = app(LocalVisibilityActionManager::class);

        $method = new \ReflectionMethod($manager, 'systemPrompt');
        $method->setAccessible(true);

        return (string) $method->invoke($manager, (string) config('services.greplio.local_visibility.language_name', 'English'));
    }

    /**
     * @return array<string, mixed>
     */
    private function promptSchema(): array
    {
        $manager = app(LocalVisibilityActionManager::class);
        $method = new \ReflectionMethod($manager, 'responseSchema');
        $method->setAccessible(true);

        return (array) $method->invoke($manager);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function parsedDecisions(array $run): array
    {
        return [
            'generated_at' => $run['generated_at'],
            'prompt_version' => (string) $run['provider']['prompt_version'],
            'decisions' => array_map(fn (array $location): array => [
                'location_id' => $location['location_id'],
                'location' => $location['location_name'],
                'status' => $location['status'],
                'context_fingerprint' => $location['context_fingerprint'],
                'lifecycle_state' => $location['lifecycle_state'],
                'decision' => $location['payload']['decision'] ?? null,
                'capability' => $location['payload']['recommended_experiment']['capability'] ?? null,
                'headline' => $location['payload']['headline'] ?? null,
                'plain_language_problem' => $location['payload']['plain_language_problem'] ?? null,
                'evidence' => $location['payload']['evidence'] ?? [],
                'recommended_experiment' => $location['payload']['recommended_experiment'] ?? null,
                'greplio_doing_now' => $location['payload']['greplio_doing_now'] ?? [],
                'needs_customer' => $location['payload']['needs_customer'] ?? null,
                'verification_plan' => $location['payload']['verification_plan'] ?? null,
                'confidence_state' => $location['payload']['confidence_state'] ?? null,
                'would_prepare' => $location['would_prepare'],
                'system_work' => $location['system_work'],
                'usage' => $location['usage'],
                'errors' => $location['errors'],
            ], (array) $run['locations']),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function report(array $run): string
    {
        $lines = [
            '# Local Visibility Action Manager — five-location shadow report',
            '',
            'Generated: '.$run['generated_at'].' · model: '.($run['provider']['model'] ?? 'n/a'),
            '',
        ];

        foreach ((array) $run['locations'] as $location) {
            $payload = (array) $location['payload'];
            $experiment = (array) ($payload['recommended_experiment'] ?? []);
            $plan = (array) ($payload['verification_plan'] ?? []);

            $lines[] = '## '.$location['location_name'];
            $lines[] = '';
            $lines[] = 'VISIBILITY_PROBLEM: '.($payload['plain_language_problem'] ?? '—');
            $lines[] = '';
            $lines[] = 'EVIDENCE:';
            foreach ((array) ($payload['evidence'] ?? []) as $item) {
                $lines[] = '- '.$item;
            }
            $lines[] = '';
            $lines[] = 'SYSTEM_WORK_GREPLIO_SHOULD_DO:';
            foreach ((array) $location['system_work'] as $work) {
                $lines[] = '- '.($work['action'] ?? '').' — '.($work['customer_message'] ?? '');
            }
            if ((array) $location['system_work'] === []) {
                $lines[] = '- none';
            }
            $lines[] = '';
            $lines[] = 'CUSTOMER_BUSINESS_ACTION: '.($payload['decision'] ?? '—');
            $lines[] = 'CAPABILITY: '.($experiment['capability'] ?? '—');
            $lines[] = 'WHAT_GREPLIO_WOULD_PREPARE: '.json_encode($location['would_prepare'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'WHY: '.($experiment['why_now'] ?? '—');
            $lines[] = 'VERIFICATION_PLAN: recheck after '.(int) ($plan['recheck_after_cycles'] ?? 1).' cycle(s) · compare '.(string) ($plan['what_will_be_compared'] ?? '').' · baseline '.(string) ($plan['baseline_summary'] ?? '');
            $lines[] = 'CONFIDENCE: '.($payload['confidence_state'] ?? '—').' · lifecycle: '.$location['lifecycle_state'];
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function analysisCurrentVsActionManager(array $run): string
    {
        $rows = array_map(fn (array $location): string => sprintf(
            '| %s | %s | %s | %s |',
            $location['location_name'],
            (string) ($location['next_step_kind'] ?? ''),
            (string) ($location['system_action'] ?? '—'),
            (string) ($location['payload']['decision'] ?? '—'),
        ), (array) $run['locations']);

        return implode("\n", array_merge([
            '# Current surface vs Action Manager',
            '',
            '| Location | Today\'s next-step kind | System action | Action Manager decision |',
            '| --- | --- | --- | --- |',
        ], $rows, [
            '',
            'The current drawer (Step 31B.3) already stops assigning measurement maintenance to the',
            'customer: those rows are SYSTEM_ACTIONs. The Action Manager adds the business layer on top:',
            'whether a real visibility problem exists and which single supported action Greplio could',
            'prepare. Step 31D wires that layer into the customer surface.',
            '',
        ]));
    }

    private function analysisMaintenanceVsBusiness(): string
    {
        return implode("\n", [
            '# Maintenance vs business actions',
            '',
            'SYSTEM_ACTION (Greplio):',
            '- REFRESH_MEASUREMENTS — the weekly cadence already measures automatically.',
            '- REFRESH_ANALYSIS — a changed measurement context invalidates the stored analysis.',
            '- REPLACE_BAD_TRACKED_SEARCH — the deterministic search-quality gate found a malformed search.',
            '- ADD_MISSING_AREA_MEASUREMENT — a wider-area view is missing for a trusted location.',
            '- WAIT_FOR_MORE_DATA — the sample is too small to judge.',
            '- MONITOR_NEXT_CYCLE — nothing to change, keep measuring.',
            '',
            'CUSTOMER_BUSINESS_ACTION (only when supported):',
            '- PREPARE_CONTENT — a grounded content gap exists and no similar content is prepared.',
            '- FIX_PROFILE — an existing verified Profile Health issue overlaps the opportunity.',
            '- START_REVIEW_GROWTH — reputation evidence shows a supported prominence gap.',
            '- CUSTOMER_INFO_REQUIRED — Greplio genuinely cannot act safely without the business.',
            '- NO_ACTION_MONITOR — the honest, successful outcome.',
            '',
            'Step 31C keeps every one of these in shadow: no workflow is created or sent.',
            '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function analysisGrounding(array $run): string
    {
        $lines = ['# Grounding audit', ''];

        foreach ((array) $run['locations'] as $location) {
            $lines[] = '## '.$location['location_name'];
            $lines[] = '- Eligible searches (customer intelligence): '.implode(', ', (array) $location['search_quality_audit']['valid']);
            $lines[] = '- Retired searches (audit only, never in AI context or UI): '.(json_encode($location['search_quality_audit']['rejected'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
            $lines[] = '- Open verified profile issues: '.count((array) $location['evidence']['profile']['open_issues']);
            $lines[] = '- Would prepare: '.json_encode($location['would_prepare'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '- Validation errors: '.(json_encode($location['errors'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
            $lines[] = '';
        }

        $lines[] = 'Every recommendation target is checked against existing Greplio state: profile issues must';
        $lines[] = 'exist in the evidence, content topics must trace to verified context or a measured search,';
        $lines[] = 'and review growth requires a supported prominence gap.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function analysisCausation(array $run): string
    {
        $lines = [
            '# Causation audit',
            '',
            'Deterministic validator rule: any output containing ranking-causation language',
            '("caused", "will raise/improve/boost your ranking", "guarantee", "reviews are why they',
            'rank", "outranks you because", "ranking algorithm") fails validation and is never stored.',
            'Every number in the output must exist in the evidence packet.',
            '',
            '| Location | Validation errors |',
            '| --- | --- |',
        ];

        foreach ((array) $run['locations'] as $location) {
            $errors = array_filter((array) $location['errors'], fn (string $error): bool => str_contains($error, 'causation') || str_contains($error, 'number'));
            $lines[] = '| '.$location['location_name'].' | '.($errors === [] ? 'none' : implode(', ', $errors)).' |';
        }

        $lines[] = '';
        $lines[] = 'Verification wording is "visibility changed after the action", never "the action caused the';
        $lines[] = 'improvement".';
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function analysisStaleContext(): string
    {
        return implode("\n", [
            '# Stale context invalidation',
            '',
            'Root cause of the Berăria Veche "restaurant miami" text: the page rendered the last stored',
            'analysis payload without checking whether its context fingerprint still matched. The stored',
            'analysis was generated before the tracked searches were repaired to Iași.',
            '',
            'Fix: `LocalVisibilityIntelligenceEngine::currentPayload()` only returns a payload while the',
            'fingerprint still matches, and the fingerprint now includes trusted geography, the canonical',
            'tracked-search set (id + term), the invalidated-observation count, measurement failures, the',
            'current dataset, the playbook version and the prompt version. A context change therefore',
            'invalidates the old text and queued Greplio work (REFRESH_ANALYSIS) replaces it.',
            '',
            'The Action Manager fingerprint additionally covers profile-health state, reputation',
            'evidence, content evidence and workflow state, so a Step 31D decision can never reuse',
            'analysis that no longer matches the business.',
            '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function analysisProposedUx(array $run): string
    {
        $lines = [
            '# Proposed Step 31D UX',
            '',
            'Local Visibility stops being a rank report and becomes a loop Greplio runs:',
            '',
            'GREPLIO_MONITORING → READY_FOR_YOU → ACTION_IN_PROGRESS → CHECKING_RESULTS → IMPROVED / NO_CLEAR_CHANGE',
            '',
            '- The drawer keeps today\'s sections; "What to do next" shows the business action only when',
            '  one is supported, always with the exact thing Greplio would prepare.',
            '- Measurement maintenance appears as "Greplio is …" lines, never as customer tasks.',
            '- A single footer CTA appears only for a real customer business action.',
            '- After two weekly measurements Greplio reports whether visibility improved, stayed similar,',
            '  declined, or whether there is not enough evidence — without claiming causality.',
            '',
            'Shadow outputs for this run:',
        ];

        foreach ((array) $run['locations'] as $location) {
            $decision = (string) ($location['payload']['decision'] ?? '');
            $target = json_encode($location['would_prepare'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '- '.$location['location_name'].': '.$decision.' → '.$target.' ('.LocalVisibilityActionManager::class.' · '.$location['lifecycle_state'].')';

            if ($decision === GreplioLocalVisibilityDecision::NO_ACTION_MONITOR) {
                $lines[] = '  - customer sees: monitor/no action needed right now.';
            }
        }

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
            $files[] = [
                'path' => str_replace($base.'/', '', $file->getPathname()),
                'bytes' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getPathname()),
            ];
        }

        return [
            'step' => '31C',
            'label' => self::LABEL,
            'generated_at' => $run['generated_at'],
            'tenant' => $run['tenant'],
            'provider' => $run['provider'],
            'locations' => array_map(fn (array $location): array => [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'decision' => $location['payload']['decision'] ?? null,
                'capability' => $location['payload']['recommended_experiment']['capability'] ?? null,
                'would_prepare' => $location['would_prepare'],
                'lifecycle_state' => $location['lifecycle_state'],
            ], (array) $run['locations']),
            'totals' => $run['totals'],
            'files' => $files,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function sanitize(array $value): array
    {
        $clean = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/(api[_-]?key|secret|token|password|credential)/i', $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($item) ? $this->sanitize($item) : $item;
        }

        return $clean;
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
