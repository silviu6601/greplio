<?php

namespace App\Console\Commands;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\LocalVisibilityStep31cArtifact;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManager;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionManagerEvidence;
use App\Services\Greplio\LocalVisibility\LocalVisibilityCustomerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityGrowthPlaybook;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySearchQuality;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 31C — shadow Local Visibility Action Manager for one tenant.
 *
 * Presentation and business behaviour are untouched: this command only
 * inspects the deterministic context, asks the configured model for the one
 * customer-value decision per location (unless --no-ai), and writes the
 * forensic artifact describing what Greplio WOULD prepare and where.
 */
#[Signature('greplio:local-visibility:step31c
    {--tenant-id=2 : Tenant to analyse}
    {--label=greplio-local-visibility-step31c : Artifact directory name}
    {--location-id=* : Optional location ids (repeatable)}
    {--refresh : Force a paid decision even when the fingerprint is unchanged}
    {--no-ai : Deterministic context only (no model calls)}')]
#[Description('Step 31C — shadow Local Visibility Action Manager + forensic artifact (0 Google writes).')]
class GreplioLocalVisibilityStep31cCommand extends Command
{
    public function handle(
        LocalVisibilityActionManager $manager,
        LocalVisibilityActionManagerEvidence $evidence,
        LocalVisibilityPortfolioService $portfolio,
        LocalVisibilitySearchQuality $searchQuality,
        LocalVisibilityStep31cArtifact $artifact,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('intval', (array) $this->option('location-id'))));

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('id')
            ->get();

        if ($locations->isEmpty()) {
            $this->error('No locations found for tenant '.$tenant->id.'.');

            return self::FAILURE;
        }

        $rows = [];
        $inputTokens = $outputTokens = $reasoningTokens = $latencyMs = $aiCalls = 0;

        $this->info('Step 31C shadow run — '.$locations->count().' location(s), model '.$this->configuredModel().'.');

        foreach ($locations as $location) {
            $row = $portfolio->row($location);
            $audit = $searchQuality->auditLocation($location);
            $packet = $evidence->packet($location);

            if ((bool) $this->option('no-ai')) {
                $decision = $this->deterministicDecision($location, $row, $audit);
            } else {
                $decision = $manager->decide($location, ['refresh' => (bool) $this->option('refresh')]);
            }

            $usage = (array) ($decision['usage'] ?? []);
            $aiCalls += (int) ($decision['ai_calls'] ?? 0);
            $inputTokens += (int) ($usage['input_tokens'] ?? 0);
            $outputTokens += (int) ($usage['output_tokens'] ?? 0);
            $reasoningTokens += (int) ($usage['reasoning_tokens'] ?? 0);
            $latencyMs += (int) ($usage['latency_ms'] ?? 0);

            $rows[] = [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'status' => (string) $decision['status'],
                'ai_calls' => (int) ($decision['ai_calls'] ?? 0),
                'context_fingerprint' => (string) $decision['context_fingerprint'],
                'payload' => (array) $decision['payload'],
                /* Customer-facing maintenance list (shared with the drawer). */
                'system_work' => (array) $row['system_work'],
                'would_prepare' => (array) $decision['would_prepare'],
                'lifecycle_state' => (string) $decision['lifecycle_state'],
                'usage' => $usage,
                'errors' => (array) ($decision['errors'] ?? []),
                'raw_output' => $decision['raw_output'] ?? null,
                'next_step_kind' => (string) ($row['next_step']['kind'] ?? ''),
                'system_action' => $row['next_step']['system_action'] ?? null,
                /* Step 31C.1 — the four separated customer concepts. */
                'customer_status' => (string) ($row['customer_status'] ?? ''),
                'business_decision' => $row['business_decision'] ?? null,
                'business_action' => $row['business_action'] ?? null,
                'primary_customer_message' => (string) ($row['primary_customer_message'] ?? ''),
                'secondary_greplio_status' => $row['secondary_greplio_status'] ?? null,
                'customer_next_step' => [
                    'title' => (string) ($row['next_step']['title'] ?? ''),
                    'why' => (string) ($row['next_step']['why'] ?? ''),
                    'url' => $row['next_step']['url'] ?? null,
                ],
                /*
                 * Step 31C.2 — what the Action Manager proposed, what the
                 * deterministic relevance gate authorized, and the target the
                 * customer would see.
                 */
                'action_before' => [
                    'decision' => $decision['payload']['decision'] ?? null,
                    'action_type' => $decision['payload']['recommended_experiment']['action_type'] ?? null,
                    'title' => $decision['payload']['recommended_experiment']['title'] ?? null,
                    'target' => $decision['would_prepare'] ?? null,
                ],
                'action_after' => $row['business_action'] ?? null,
                'action_relevance' => $row['action_relevance'] ?? null,
                'measured_problem' => $this->measuredProblemSummary($row),
                /* Step 31D — the persisted production decision for this location. */
                'production' => $this->productionState($location),
                /* Raw audit only: the AI evidence packet never carries a retired phrase. */
                'search_quality_audit' => [
                    'limit' => (int) $audit['limit'],
                    'valid' => array_column($audit['valid'], 'term'),
                    'rejected' => array_map(
                        fn (array $term): array => ['term' => $term['term'], 'reasons' => $term['reasons']],
                        $audit['rejected'],
                    ),
                    'proposed_replacements' => array_column($audit['proposed'], 'term'),
                ],
                'evidence' => $packet + ['visibility' => $packet['visibility'] + [
                    'next_step_title' => (string) ($row['next_step']['title'] ?? ''),
                ]],
            ];

            $this->line(sprintf(
                '  · %-30s %-22s %-22s %s',
                (string) $location->name,
                (string) ($decision['payload']['decision'] ?? '—'),
                (string) ($decision['payload']['recommended_experiment']['capability'] ?? '—'),
                json_encode($decision['would_prepare'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ));
        }

        $run = [
            'step' => '31C',
            'generated_at' => now()->toIso8601String(),
            'tenant' => [
                'id' => (int) $tenant->id,
                'uuid' => (string) $tenant->uuid,
                'name' => (string) $tenant->name,
            ],
            'provider' => [
                'prompt_version' => LocalVisibilityActionManager::PROMPT_VERSION,
                'playbook_version' => LocalVisibilityGrowthPlaybook::VERSION,
                'provider' => (string) config('services.greplio.ai_manager.provider', 'deepseek'),
                'model' => $this->configuredModel(),
            ],
            'locations' => $rows,
            'totals' => [
                'locations' => count($rows),
                /*
                 * ai_calls counts the paid calls in THIS run; the token and
                 * latency totals cover the decisions behind the artifact (a
                 * reused decision reports the usage it was generated with).
                 */
                'ai_calls' => $aiCalls,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'reasoning_tokens' => $reasoningTokens,
                'latency_ms' => $latencyMs,
                'reused_decisions' => count(array_filter($rows, fn (array $row): bool => (int) $row['ai_calls'] === 0)),
                'estimated_cost_usd' => $this->estimatedCost($inputTokens, $outputTokens),
                'by_decision' => $this->countBy($rows, 'decision'),
                'by_capability' => $this->countBy($rows, 'capability'),
            ],
        ];

        $base = storage_path('app/greplio/local-visibility/'.(string) $this->option('label'));
        $built = $artifact->build($run, $base);

        $this->newLine();
        $this->info('AI calls: '.$aiCalls.' · tokens in/out: '.$inputTokens.'/'.$outputTokens.' · latency: '.$latencyMs.' ms');
        $this->info('Artifact: '.$built['path']);
        $this->line('SHA256: '.$built['sha256']);
        $this->line('Secret scan clean: '.(($built['secret_scan']['clean'] ?? false) ? 'yes' : 'NO — inspect secret-scan.json'));

        return self::SUCCESS;
    }

    /**
     * --no-ai keeps the report deterministic: Greplio's own work plus the
     * monitor decision, never a fabricated business action.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    private function deterministicDecision(Location $location, array $row, array $audit): array
    {
        $systemWork = [];

        if ((string) ($row['next_step']['kind'] ?? '') === GreplioLocalVisibilityActionKind::SYSTEM_ACTION) {
            $systemWork[] = [
                'action' => (string) $row['next_step']['system_action'],
                'why' => (string) $row['next_step']['why'],
                'customer_message' => (string) $row['next_step']['title'],
            ];
        }

        if (($audit['rejected'] ?? []) !== []) {
            $systemWork[] = [
                'action' => GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH,
                'why' => __('Tracked searches that are not natural customer queries are replaced.'),
                'customer_message' => GreplioLocalVisibilitySystemAction::customerMessage(GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH),
            ];
        }

        $payload = [
            'decision' => GreplioLocalVisibilityDecision::NO_ACTION_MONITOR,
            'capability' => GreplioLocalVisibilityCapability::NO_ACTION,
            'headline' => (string) __('Deterministic shadow context (no AI requested).'),
            'recommended_experiment' => ['action_type' => 'NONE', 'capability' => GreplioLocalVisibilityCapability::NO_ACTION],
            'verification_plan' => ['recheck_after_cycles' => 1],
        ];

        return [
            'status' => 'deterministic',
            'ai_calls' => 0,
            'payload' => $payload,
            'system_work' => $systemWork,
            'would_prepare' => ['target' => 'NO_ACTION', 'value' => null],
            'lifecycle_state' => 'GREPLIO_MONITORING',
            'context_fingerprint' => hash('sha256', (string) json_encode([$location->id, $row['intelligence_state'] ?? null])),
            'usage' => null,
            'errors' => [],
            'raw_output' => null,
        ];
    }

    /**
     * Step 31D — the persisted production state for one location.
     *
     * @return array<string, mixed>
     */
    private function productionState(Location $location): array
    {
        $service = app(LocalVisibilityCustomerDecisionService::class);
        $stored = $service->stored($location);
        $current = $service->current($location);

        if ($stored === null) {
            return ['persisted' => false];
        }

        return [
            'persisted' => true,
            'current' => $current !== null,
            'context_fingerprint' => (string) $stored->context_fingerprint,
            'decision' => $stored->decision,
            'customer_status' => $stored->customer_status,
            'customer_title' => $stored->customer_title,
            'customer_reason' => $stored->customer_reason,
            'secondary_greplio_status' => $stored->secondary_greplio_status,
            'candidate_action_type' => $stored->candidate_action_type,
            'authorized_action_type' => $stored->authorized_action_type,
            'action_relevance_status' => $stored->action_relevance_status,
            'action_relevance_reason' => $stored->action_relevance_reason,
            'action_evidence_refs' => (array) $stored->action_evidence_refs,
            'playbook_basis' => $stored->playbook_basis,
            'target_type' => $stored->target_type,
            'target_id' => $stored->target_id,
            'cta_url' => $stored->cta_url,
            'verification_plan' => (array) $stored->verification_plan,
            'baseline_snapshot' => (array) $stored->baseline_snapshot,
            'lifecycle_state' => $stored->lifecycle_state,
            'superseded_at' => $stored->superseded_at?->toIso8601String(),
            'action_completed_at' => $stored->action_completed_at?->toIso8601String(),
            'verification_started_at' => $stored->verification_started_at?->toIso8601String(),
            'verification_result' => (array) $stored->verification_result,
            'provider' => $stored->provider,
            'model' => $stored->model,
            'prompt_version' => $stored->prompt_version,
            'playbook_version' => $stored->playbook_version,
            'generated_at' => $stored->generated_at?->toIso8601String(),
        ];
    }

    /**
     * Plain-language summary of the measured problem for the audit artifact.
     *
     * @param  array<string, mixed>  $row
     */
    private function measuredProblemSummary(array $row): string
    {
        $parts = array_filter([
            $row['weakest_search'] !== null
                ? __('Weakest measured search: ":term".', ['term' => (string) $row['weakest_search']])
                : null,
            $row['strongest_search'] !== null
                ? __('Strongest measured search: ":term".', ['term' => (string) $row['strongest_search']])
                : null,
            __('Near your business: :state · across your area: :area · trend: :trend.', [
                'state' => (string) $row['near_label'],
                'area' => (string) $row['area_label'],
                'trend' => (string) $row['trend_label'],
            ]),
            (bool) ($row['comparison_available'] ?? false)
                ? null
                : __('No broader search comparison is available yet.'),
        ]);

        return implode(' ', $parts);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function countBy(array $rows, string $key): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $value = match ($key) {
                'decision' => (string) ($row['payload']['decision'] ?? 'unknown'),
                'capability' => (string) ($row['payload']['recommended_experiment']['capability'] ?? 'unknown'),
                default => 'unknown',
            };

            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }

    private function configuredModel(): string
    {
        $taskModel = config('services.greplio.ai_manager.tasks.local_visibility_action_manager.model');

        return (string) (is_string($taskModel) && $taskModel !== ''
            ? $taskModel
            : config('services.greplio.ai_manager.providers.deepseek.model', 'deepseek-v4-flash'));
    }

    private function estimatedCost(int $inputTokens, int $outputTokens): ?float
    {
        $inputPrice = config('services.greplio.ai_manager.tasks.local_visibility_action_manager.input_price_per_1m');
        $outputPrice = config('services.greplio.ai_manager.tasks.local_visibility_action_manager.output_price_per_1m');

        if (! is_numeric($inputPrice) || ! is_numeric($outputPrice)) {
            return null;
        }

        return round((($inputTokens / 1_000_000) * (float) $inputPrice) + (($outputTokens / 1_000_000) * (float) $outputPrice), 6);
    }
}
