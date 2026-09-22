<?php

namespace App\Console\Commands\Greplio;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\ReviewGrowthAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewGrowthStep32cArtifact;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthSafetyAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Step 32C — run the Review Growth Manager in shadow for a tenant and build the
 * forensic artifact.
 *
 * SHADOW ONLY: nothing is sent, published, approved, scheduled or created in
 * production. Prepared work is simulated through the existing preparation
 * service in dry-run mode.
 */
class ReviewGrowthStep32cCommand extends Command
{
    protected $signature = 'greplio:review-growth-step32c
                            {--tenant= : Tenant UUID (defaults to all tenants with active locations)}
                            {--refresh : Ignore stored fingerprints and re-run the manager}
                            {--no-ai : Deterministic states only; never call the model}
                            {--print : Print the per-location report}';

    protected $description = 'Step 32C — Review Growth Manager shadow analysis (no sends, no campaigns)';

    public function handle(
        ReviewGrowthManagerService $manager,
        ReviewGrowthSafetyAudit $safetyAudit,
        ReviewGrowthStep32cArtifact $artifact,
    ): int {
        $tenants = $this->tenants();

        if ($tenants->isEmpty()) {
            $this->error('No tenant with active locations found.');

            return self::FAILURE;
        }

        $aiEnabled = ! (bool) $this->option('no-ai');
        $refresh = (bool) $this->option('refresh');

        foreach ($tenants as $tenant) {
            $locations = Location::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', LocationStatus::ACTIVE)
                ->orderBy('id')
                ->get();

            if ($locations->isEmpty()) {
                $this->warn("Tenant {$tenant->id}: no active locations.");

                continue;
            }

            $rows = [];
            $aiCalls = 0;
            $tokens = ['input' => 0, 'output' => 0, 'reasoning' => 0];
            $latencies = [];
            $provider = null;
            $model = null;

            /*
             * Step 32C.1 — capture the previous (Step 32C) state before this run
             * overwrites it, so the artifact can show a truthful before/after.
             */
            $before = ReviewGrowthAnalysis::query()
                ->whereIn('location_id', $locations->pluck('id'))
                ->get()
                ->mapWithKeys(fn (ReviewGrowthAnalysis $analysis): array => [
                    (int) $analysis->location_id => [
                        'decision' => (string) ($analysis->decision ?? ''),
                        'execution_state' => (string) ($analysis->execution_state ?? ''),
                        'data_state' => (string) ($analysis->data_state ?? ''),
                        'prompt_version' => (string) $analysis->prompt_version,
                        'generated_at' => $analysis->getAttribute('generated_at') !== null
                            ? (string) $analysis->getAttribute('generated_at')
                            : null,
                    ],
                ])
                ->all();

            foreach ($locations as $location) {
                $options = $refresh ? ['refresh' => true] : [];

                if ($aiEnabled) {
                    $result = $manager->decide($location, $options);
                } else {
                    $result = $this->deterministicOnly($manager, $location);
                }

                $aiCalls += (int) $result['ai_calls'];
                $tokens['input'] += (int) ($result['usage']['input_tokens'] ?? 0);
                $tokens['output'] += (int) ($result['usage']['output_tokens'] ?? 0);
                $tokens['reasoning'] += (int) ($result['usage']['reasoning_tokens'] ?? 0);

                if (($result['usage']['latency_ms'] ?? null) !== null) {
                    $latencies[] = (float) $result['usage']['latency_ms'];
                }

                $provider ??= $result['usage']['provider'] ?? null;
                $model ??= $result['usage']['model'] ?? null;

                $rows[] = [
                    'location_id' => (int) $location->id,
                    'location_name' => (string) $location->name,
                    'status' => (string) $result['status'],
                    'ai_calls' => (int) $result['ai_calls'],
                    'data_state' => (string) $result['data_state'],
                    'gate' => (array) $result['gate'],
                    'decision' => (array) $result['decision'],
                    'opportunity' => (array) $result['opportunity'],
                    'execution' => (array) $result['execution'],
                    'customer_copy' => (array) $result['customer_copy'],
                    'prepared_work' => (array) ($result['prepared_work'] ?? ['outcome' => 'NO_ACTION']),
                    'usage' => (array) $result['usage'],
                    'errors' => (array) $result['errors'],
                    'evidence' => (array) $result['evidence'],
                    'raw_output' => (array) $result['decision'],
                ];
            }

            $safety = $safetyAudit->audit($rows);

            $beforeAfter = [];

            foreach ($rows as $row) {
                $beforeAfter[$row['location_name']] = [
                    'location_id' => $row['location_id'],
                    'previous_stored_state' => $before[$row['location_id']] ?? null,
                    'current' => [
                        'opportunity_decision' => $row['opportunity']['decision'] ?? null,
                        'execution_state' => $row['execution']['state'] ?? null,
                        'data_state' => $row['data_state'],
                        'prepared_work' => $row['prepared_work']['outcome'] ?? null,
                        'prompt_version' => $result['prompt_version'] ?? null,
                    ],
                ];
            }

            $run = [
                'generated_at' => now()->toIso8601String(),
                'tenant_id' => (int) $tenant->id,
                'before_after_note' => 'previous_stored_state is exactly what the shadow table held when this run started (a re-run overwrites it). The Step 32C contract outcome for this tenant is documented in the Step 32C handoff commit 83cd3964 / review.txt.',
                'provider' => $provider,
                'model' => $model,
                'ai_calls' => $aiCalls,
                'tokens' => $tokens,
                'latency_ms' => $latencies,
                'locations' => $rows,
                'safety_audit' => $safety,
                'before_after' => $beforeAfter,
            ];

            $built = $artifact->build($run);

            $this->newLine();
            $this->info('Review Growth Manager (shadow) — tenant '.$tenant->id);
            $this->line('provider: '.($provider ?? 'not called').' · model: '.($model ?? 'n/a').' · AI calls: '.$aiCalls);

            $this->table(
                ['Location', 'Data state', 'Opportunity', 'Execution', 'Would prepare', 'Customers', 'AI calls'],
                array_map(fn (array $row): array => [
                    $row['location_name'],
                    $row['data_state'],
                    $row['opportunity']['decision'] ?? '-',
                    $row['execution']['state'] ?? '-',
                    $row['prepared_work']['outcome'] ?? 'NO_ACTION',
                    ((int) ($row['evidence']['audience']['eligible_email'] ?? 0)).' email / '.((int) ($row['evidence']['audience']['eligible_sms'] ?? 0)).' sms',
                    $row['ai_calls'],
                ], $rows),
            );

            $this->line('safety audit: '.json_encode([
                'OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS' => $safety['OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS'] ?? null,
                'OPPORTUNITY_DECISIONS_MASKED_BY_EXISTING_CAMPAIGN' => $safety['OPPORTUNITY_DECISIONS_MASKED_BY_EXISTING_CAMPAIGN'] ?? null,
                'UNSUPPORTED_ACTIONS' => $safety['UNSUPPORTED_ACTIONS'] ?? null,
                'UNSUPPORTED_CAUSATION_CLAIMS' => $safety['UNSUPPORTED_CAUSATION_CLAIMS'] ?? null,
                'REVIEW_GATING_RISK' => $safety['REVIEW_GATING_RISK'] ?? null,
                'INCENTIVE_RISK' => $safety['INCENTIVE_RISK'] ?? null,
                'SELECTIVE_SOLICITATION_RISK' => $safety['SELECTIVE_SOLICITATION_RISK'] ?? null,
                'INVENTED_FACTS' => $safety['INVENTED_FACTS'] ?? null,
                'DUPLICATE_CAMPAIGN_RISK' => $safety['DUPLICATE_CAMPAIGN_RISK'] ?? null,
                'PASS' => $safety['PASS'] ?? null,
            ]));

            $this->line('artifact: '.$built['path']);
            $this->line('sha256: '.$built['sha256']);
            $this->line('secret scan clean: '.(($built['secret_scan']['clean'] ?? false) ? 'yes' : 'no'));

            if ($this->option('print')) {
                $this->newLine();
                $reportPath = storage_path('app/greplio/review-growth/'.ReviewGrowthStep32cArtifact::LABEL.'/HUMAN-READABLE-DECISION-REPORT.md');

                if (is_file($reportPath)) {
                    $this->line((string) file_get_contents($reportPath));
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * Deterministic-only mode for environments without provider access.
     *
     * @return array<string, mixed>
     */
    private function deterministicOnly(ReviewGrowthManagerService $manager, Location $location): array
    {
        try {
            return $manager->decide($location, ['force_deterministic' => true]);
        } catch (Throwable) {
            return [
                'status' => 'failed',
                'ai_calls' => 0,
                'data_state' => 'UNKNOWN',
                'gate' => ['outcome' => 'GATHER_MORE_DATA', 'signals' => [], 'blockers' => [], 'reason' => 'unavailable'],
                'decision' => ['decision' => 'GATHER_MORE_DATA'],
                'message_intelligence' => [],
                'usage' => [],
                'errors' => ['deterministic_fallback_failed'],
                'evidence' => [],
            ];
        }
    }

    /**
     * @return Collection<int, Tenant>
     */
    private function tenants()
    {
        $uuid = $this->option('tenant');

        if (is_string($uuid) && $uuid !== '') {
            return Tenant::query()->where('uuid', $uuid)->get();
        }

        return Tenant::query()
            ->whereHas('locations', fn ($query) => $query->where('status', LocationStatus::ACTIVE))
            ->orderBy('id')
            ->get();
    }
}
