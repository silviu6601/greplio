<?php

namespace App\Console\Commands;

use App\Constants\GoogleProfileManager;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Step 28A — shadow-run Google Profile Manager Intelligence for every real
 * location of a tenant and report CURRENT vs VNEXT.
 *
 * Shadow only: it writes google_profile_manager_analyses rows. The production
 * Profile Health page, profile data and Google are never touched.
 */
#[Signature('greplio:google-profile-manager:shadow
    {--tenant-id= : Tenant to analyze}
    {--location-id= : Optional single location id}
    {--skip-analyzed : Reuse a stored plan when the fingerprint and prompt version are current}
    {--output= : Directory for the JSON summary}')]
#[Description('Shadow-run Google Profile Manager Intelligence per location (0 profile writes, 0 Google writes).')]
class GreplioGoogleProfileManagerShadowCommand extends Command
{
    public function handle(
        GoogleProfileManagerIntelligenceEngine $engine,
        GoogleProfileFactsBuilder $facts,
        GoogleProfileHealthService $currentHealth,
        GoogleProfilePlaybookService $playbook,
    ): int {
        $tenantId = (int) $this->option('tenant-id');
        $tenant = $tenantId > 0 ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            $this->error('--tenant-id is required and must exist.');

            return self::FAILURE;
        }

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when((int) $this->option('location-id') > 0, fn ($query) => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id')
            ->get();

        if ($locations->isEmpty()) {
            $this->error('No locations found for tenant '.$tenant->id.'.');

            return self::FAILURE;
        }

        $playbookSummary = $playbook->summary();
        $currentIssues = $currentHealth->issuesForTenant($tenant->id);
        $perLocation = [];
        $aiCalls = 0;
        $inputTokens = 0;
        $outputTokens = 0;
        $latencyMs = 0;

        foreach ($locations as $location) {
            $context = $facts->build($location, $playbookSummary['hash'], GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
            $reused = false;
            $analysis = null;

            if ((bool) $this->option('skip-analyzed')) {
                $stored = GoogleProfileManagerAnalysis::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
                    ->where('context_fingerprint', $context['fingerprint'])
                    ->where('contract_valid', true)
                    ->latest('analyzed_at')
                    ->first();

                if ($stored !== null) {
                    $analysis = $stored;
                    $reused = true;
                }
            }

            if ($analysis === null) {
                $engine->analyze($location, true);
                $aiCalls++;

                $analysis = GoogleProfileManagerAnalysis::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
                    ->latest('analyzed_at')
                    ->first();
            }

            if ($analysis === null) {
                continue;
            }

            $inputTokens += (int) ($analysis->input_tokens ?? 0);
            $outputTokens += (int) ($analysis->output_tokens ?? 0);
            $latencyMs += (int) ($analysis->latency_ms ?? 0);

            $perLocation[] = [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'reused' => $reused,
                'current_issues' => $currentIssues
                    ->where('location_id', $location->id)
                    ->map(fn (array $issue): array => Arr::only($issue, ['code', 'title', 'why', 'action', 'action_type']))
                    ->values()
                    ->all(),
                'vnext' => [
                    'profile_state' => (string) $analysis->profile_state,
                    'contract_valid' => (bool) $analysis->contract_valid,
                    'failure_reason' => $analysis->failure_reason,
                    'top_action' => $analysis->top_action,
                    'other_actions' => $analysis->other_actions,
                    'deferred_actions' => $analysis->deferred_actions,
                    'context_signals' => $analysis->context_signals,
                    'what_is_good' => $analysis->what_is_good,
                    'warnings' => $analysis->warnings,
                    'capability_audit' => $analysis->capability_audit,
                    'input_tokens' => $analysis->input_tokens,
                    'output_tokens' => $analysis->output_tokens,
                    'latency_ms' => $analysis->latency_ms,
                    'provider' => $analysis->provider,
                    'model' => $analysis->model,
                    'playbook_version' => $analysis->playbook_version,
                ],
            ];
        }

        $metrics = $this->metrics($tenant, $perLocation, $currentIssues, $playbookSummary, [
            'ai_calls' => $aiCalls,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'latency_ms' => $latencyMs,
        ]);

        $summary = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->id,
            'playbook' => $playbookSummary,
            'metrics' => $metrics,
            'locations' => $perLocation,
        ];

        $output = (string) ($this->option('output') ?: storage_path('app/greplio/google-profile-manager/private'));
        File::ensureDirectoryExists($output);
        File::put($output.'/latest-shadow-run.json', (string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->line('locations_analyzed: '.$metrics['locations_analyzed']);
        $this->line('profile_states: '.json_encode($metrics['profile_states']));
        $this->line('current_issue_count: '.$metrics['current_issue_count']);
        $this->line('vnext_action_count: '.$metrics['vnext_action_count']);
        $this->line('actions_before_step28a: '.$metrics['actions_before_step28a']);
        $this->line('customer_actions: '.$metrics['customer_actions']);
        $this->line('deferred_actions: '.$metrics['deferred_actions']);
        $this->line('context_signals: '.$metrics['context_signals']);
        $this->line('generic_reasons_current: '.$metrics['generic_reasons_current']);
        $this->line('generic_reasons_vnext: '.$metrics['generic_reasons_vnext']);
        $this->line('capabilities: '.json_encode($metrics['capabilities']));
        $this->line('unsupported_actions: '.$metrics['unsupported_actions']);
        $this->line('unsupported_ranking_claims: '.$metrics['unsupported_ranking_claims']);
        $this->line('unsupported_claim_statements: '.$metrics['unsupported_claim_statements']);
        $this->line('context_conflicts: '.$metrics['context_conflicts']);
        $this->line('ai_calls: '.$metrics['ai_calls']);
        $this->line('tokens: '.$metrics['input_tokens'].' in / '.$metrics['output_tokens'].' out');
        $this->line('estimated_cost_usd: '.($metrics['estimated_cost_usd'] ?? 'null'));
        $this->line('latency_ms_total: '.$metrics['latency_ms_total']);
        $this->line('summary: '.$output.'/latest-shadow-run.json');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $perLocation
     * @param  Collection<int, array<string, mixed>>  $currentIssues
     * @param  array<string, mixed>  $playbook
     * @param  array<string, int>  $ai
     * @return array<string, mixed>
     */
    private function metrics(Tenant $tenant, array $perLocation, Collection $currentIssues, array $playbook, array $ai): array
    {
        $states = [GoogleProfileManager::STATE_FIX_FIRST => 0, GoogleProfileManager::STATE_IMPROVE => 0, GoogleProfileManager::STATE_UP_TO_DATE => 0];
        $topActions = [];
        $capabilities = [
            GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO => 0,
            GoogleProfileManager::CAPABILITY_OPEN_GOOGLE => 0,
            GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO => 0,
        ];
        $vnextActions = 0;
        $unsupportedActions = 0;
        $rankingClaims = 0;
        $claimOverstatements = 0;
        $deferredActions = 0;
        $contextSignals = 0;
        $failedLocations = [];
        $vnextReasonsByLocation = [];
        $currentReasons = [];

        foreach ($perLocation as $location) {
            $state = (string) ($location['vnext']['profile_state'] ?? GoogleProfileManager::STATE_IMPROVE);
            $states[$state] = ($states[$state] ?? 0) + 1;

            $top = $location['vnext']['top_action'] ?? null;

            if (is_array($top)) {
                $code = (string) ($top['issue_code'] ?? 'unknown');
                $topActions[$code] = ($topActions[$code] ?? 0) + 1;
            }

            foreach (array_merge(
                is_array($top) ? [$top] : [],
                array_values(array_filter((array) ($location['vnext']['other_actions'] ?? []), 'is_array')),
            ) as $action) {
                $vnextActions++;
                $capability = (string) ($action['action_capability'] ?? GoogleProfileManager::CAPABILITY_OPEN_GOOGLE);
                $capabilities[$capability] = ($capabilities[$capability] ?? 0) + 1;
                $vnextReasonsByLocation[$location['location_id']][] = (string) ($action['why_it_matters'] ?? '');
            }

            $audit = (array) ($location['vnext']['capability_audit'] ?? []);
            $unsupportedActions += (int) ($audit['corrected'] ?? 0);
            $rankingClaims += count((array) ($audit['ranking_claims'] ?? []));
            $claimOverstatements += count((array) ($audit['claim_overstatements'] ?? []));
            $deferredActions += (int) ($audit['deferred_actions'] ?? 0);
            $contextSignals += count((array) ($location['vnext']['context_signals'] ?? []));

            if (($location['vnext']['contract_valid'] ?? false) !== true) {
                $failedLocations[] = [
                    'location_id' => (int) $location['location_id'],
                    'reason' => (string) ($location['vnext']['failure_reason'] ?? 'unknown'),
                ];
            }

            foreach ((array) ($location['current_issues'] ?? []) as $issue) {
                $currentReasons[] = (string) ($issue['why'] ?? '');
            }
        }

        $conflicts = collect($perLocation)
            ->flatMap(fn (array $location): array => (array) ($location['vnext']['warnings'] ?? []))
            ->filter(fn ($warning): bool => is_array($warning)
                && str_starts_with((string) ($warning['code'] ?? ''), 'stored_vs_verified_'))
            ->count();

        arsort($topActions);

        return [
            'locations_analyzed' => count($perLocation),
            'profile_states' => $states,
            'top_action_distribution' => $topActions,
            'current_issue_count' => $currentIssues->count(),
            'vnext_action_count' => $vnextActions,
            'customer_actions' => $vnextActions,
            'deferred_actions' => $deferredActions,
            'context_signals' => $contextSignals,
            'actions_before_step28a' => $this->previousPlanActionCount($tenant),
            /*
             * Current Health repeats one boilerplate sentence for many
             * different rows, so cross-row repetition counts there. A vNext
             * plan only counts as generic when one location's plan repeats
             * itself or the wording is vague/short; two locations sharing the
             * same real gap is not boilerplate.
             */
            'generic_reasons_current' => $this->genericCount($currentReasons),
            'generic_reasons_vnext' => array_sum(array_map(
                fn (array $reasons): int => $this->genericCount($reasons),
                $vnextReasonsByLocation,
            )),
            'capabilities' => $capabilities,
            'unsupported_actions' => $unsupportedActions,
            'unsupported_ranking_claims' => $rankingClaims,
            'unsupported_claim_statements' => $claimOverstatements,
            'context_conflicts' => $conflicts,
            'ai_failures' => count($failedLocations),
            'failed_locations' => $failedLocations,
            'ai_calls' => $ai['ai_calls'],
            'input_tokens' => $ai['input_tokens'],
            'output_tokens' => $ai['output_tokens'],
            'latency_ms_total' => $ai['latency_ms'],
            'latency_ms_avg' => $ai['ai_calls'] > 0 ? (int) round($ai['latency_ms'] / $ai['ai_calls']) : null,
            'estimated_cost_usd' => $this->estimatedCost($ai['input_tokens'], $ai['output_tokens']),
            'playbook_version' => $playbook['version'] ?? null,
            'playbook_source_status' => $playbook['source_status'] ?? null,
            'prompt_version' => GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
            'tenant_id' => (int) $tenant->id,
        ];
    }

    /**
     * Generic = the same wording reused across rows, or a known boilerplate
     * phrase instead of a specific explanation.
     *
     * @param  array<int, string>  $reasons
     */
    private function genericCount(array $reasons): int
    {
        $counts = [];

        foreach ($reasons as $reason) {
            $normalized = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $reason)));

            if ($normalized === '') {
                continue;
            }

            $counts[$normalized] = ($counts[$normalized] ?? 0) + 1;
        }

        $generic = 0;

        foreach ($counts as $normalized => $count) {
            if ($count > 1) {
                $generic += $count;

                continue;
            }

            if (mb_strlen($normalized) < 45 || preg_match('/\b(rank|ranking|seo)\b/', $normalized) === 1) {
                $generic++;
            }
        }

        return $generic;
    }

    private function estimatedCost(int $inputTokens, int $outputTokens): ?float
    {
        $inputPrice = config('services.greplio.ai_manager.tasks.google_profile_manager.input_price_per_1m');
        $outputPrice = config('services.greplio.ai_manager.tasks.google_profile_manager.output_price_per_1m');

        if (! is_numeric($inputPrice) || ! is_numeric($outputPrice)) {
            return null;
        }

        return round((($inputTokens / 1_000_000) * (float) $inputPrice) + (($outputTokens / 1_000_000) * (float) $outputPrice), 6);
    }

    /**
     * The Step 28A (v1) plan size, kept in the shadow store so the calibration
     * report can compare before/after without a second paid run.
     */
    private function previousPlanActionCount(Tenant $tenant): int
    {
        $rows = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', '!=', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->where('contract_valid', true)
            ->get(['top_action', 'other_actions']);

        $count = 0;

        foreach ($rows as $row) {
            $count += count(array_filter(array_merge([$row->top_action], (array) $row->other_actions), 'is_array'));
        }

        return $count;
    }
}
