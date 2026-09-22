<?php

namespace App\Console\Commands\Greplio;

use App\Constants\LocationStatus;
use App\Models\Location;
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
                    'prepared_work' => (array) ($result['decision']['prepared_work'] ?? ['outcome' => 'NO_ACTION']),
                    'usage' => (array) $result['usage'],
                    'errors' => (array) $result['errors'],
                    'evidence' => (array) $result['evidence'],
                    'raw_output' => (array) $result['decision'],
                ];
            }

            $safety = $safetyAudit->audit($rows);

            $run = [
                'generated_at' => now()->toIso8601String(),
                'tenant_id' => (int) $tenant->id,
                'provider' => $provider,
                'model' => $model,
                'ai_calls' => $aiCalls,
                'tokens' => $tokens,
                'latency_ms' => $latencies,
                'locations' => $rows,
                'safety_audit' => $safety,
            ];

            $built = $artifact->build($run);

            $this->newLine();
            $this->info('Review Growth Manager (shadow) — tenant '.$tenant->id);
            $this->line('provider: '.($provider ?? 'not called').' · model: '.($model ?? 'n/a').' · AI calls: '.$aiCalls);

            $this->table(
                ['Location', 'Data state', 'Decision', 'Would prepare', 'Customers', 'AI calls'],
                array_map(fn (array $row): array => [
                    $row['location_name'],
                    $row['data_state'],
                    $row['decision']['decision'] ?? '-',
                    $row['prepared_work']['outcome'] ?? 'NO_ACTION',
                    ((int) ($row['evidence']['audience']['eligible_email'] ?? 0)).' email / '.((int) ($row['evidence']['audience']['eligible_sms'] ?? 0)).' sms',
                    $row['ai_calls'],
                ], $rows),
            );

            $this->line('safety audit: '.json_encode([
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
