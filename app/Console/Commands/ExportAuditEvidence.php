<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use App\Services\Prospects\ProfileReadinessScore;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ExportAuditEvidence extends Command
{
    protected $signature = 'greplio:export-audits
        {--report= : Export one report id; otherwise exports all completed reports}
        {--dir= : Output root directory}';

    protected $description = 'Export completed audits into independent evidence folders';

    public function handle(): int
    {
        $root = (string) ($this->option('dir') ?: '/root/project/dentalpostify-evidence/greplio-audits');
        $query = ProspectReport::query()->whereIn('status', ['completed', 'completed_partial']);

        if ($id = $this->option('report')) {
            $query->whereKey((int) $id);
        }

        $count = 0;

        foreach ($query->orderBy('observed_at')->cursor() as $report) {
            $this->export($root, $report);
            $count++;
        }

        $this->info("Exported {$count} audit(s) to {$root}");

        return self::SUCCESS;
    }

    private function export(string $root, ProspectReport $report): void
    {
        $slug = Str::slug($report->business_name);
        $folder = "{$root}/{$slug}/{$report->uuid}";
        app('files')->ensureDirectoryExists($folder);

        $current = $report->audit_mode === 'connected'
            ? ($report->profile_snapshot ?? [])
            : ($report->business_snapshot ?? []);
        $proposed = $this->proposedProfile($current, (array) $report->opportunities, $report->audit_mode);
        $diff = $this->diff($current, (array) $report->opportunities, $report->audit_mode);
        $readiness = app(ProfileReadinessScore::class)->compute($report);
        $visibility = app(LocalVisibilityService::class)->computeForReport($report);

        $this->json("{$folder}/manifest.json", [
            'audit_id' => $report->uuid,
            'business' => $report->business_name,
            'mode' => $report->audit_mode,
            'status' => $report->status,
            'analysis_status' => $report->analysis_status,
            'place_id' => $report->place_id,
            'cid' => $report->cid,
            'observed_at' => $report->observed_at?->toIso8601String(),
            'identity_verification' => $report->identity_verification,
            'prompt_id' => $report->ai_brain_prompt_id,
            'prompt_version' => $report->prompt_version,
            'knowledge_version' => $report->knowledge_version,
            'readiness_score' => $readiness['score'],
            'readiness_methodology_version' => $readiness['methodology_version'],
            'visibility_score' => $visibility['score'],
            'evidence_coverage' => $readiness['evidence_coverage'],
            'search_demand_status' => data_get($report->search_demand, 'status'),
            'search_intelligence_mode' => data_get($report->search_intelligence, 'mode'),
            'management_plan_weeks' => count((array) $report->management_plan),
        ]);
        $this->json("{$folder}/current-profile.json", $this->fieldSanitize($current));
        $placesSelection = data_get(
            $report->search?->source_metadata ?? [],
            'google_places_selection',
            data_get($report->source_metadata, 'google_places_selection', []),
        );
        $this->json("{$folder}/google-places.json", [
            'place_id' => $report->place_id,
            'cid' => $report->cid,
            'business_name' => $report->business_name,
            'address' => $report->address,
            'source' => data_get($placesSelection, 'source', $report->search?->source_metadata['provider'] ?? 'dataforseo') === 'google_places_autocomplete'
                ? 'google_places_autocomplete'
                : 'benchmark_input',
            'note' => 'Benchmark inputs are the exact business identities supplied for internal validation, not Google Places API observations. Web-generated audits record the actual Google Places autocomplete selection.',
        ]);
        $this->json("{$folder}/dataforseo-profile.json", $this->fieldSanitize([
            'business_snapshot' => $report->business_snapshot,
            'source_metadata' => $report->source_metadata,
        ]));
        if ($report->audit_mode === 'connected') {
            $this->json("{$folder}/connected-profile.json", $this->fieldSanitize($report->profile_snapshot ?? []));
        }
        $this->json("{$folder}/business-evidence.json", $this->fieldSanitize([
            'evidence_graph' => $report->evidence_graph,
            'website_evidence' => $report->website_evidence,
        ]));
        $this->json("{$folder}/source-comparison.json", $this->sourceComparison($report));
        $this->json("{$folder}/business-understanding.json", [
            'business_name' => $report->business_name,
            'category' => $report->category,
            'summary' => $report->summary,
            'strengths' => $report->strengths,
        ]);
        $this->json("{$folder}/capability-assessment.json", [
            'registry_version' => $report->registry_version,
            'coverage_summary' => $report->coverage_summary,
            'section_analysis' => $report->section_analysis,
        ]);
        $this->json("{$folder}/search-demand.json", $this->fieldSanitize((array) ($report->search_demand ?? [])));
        $this->json("{$folder}/search-intelligence.json", $this->fieldSanitize((array) ($report->search_intelligence ?? [])));
        $this->json("{$folder}/growth-opportunities.json", $this->fieldSanitize((array) ($report->growth_opportunities ?? [])));
        $this->json("{$folder}/management-plan.json", $this->fieldSanitize((array) ($report->management_plan ?? [])));
        $this->json("{$folder}/suggested-changes.json", $this->fieldSanitize((array) $report->opportunities));
        $this->json("{$folder}/proposed-profile.json", $this->fieldSanitize($proposed));
        $this->json("{$folder}/profile-diff.json", $diff);
        $prompt = $report->ai_brain_prompt_id ? AiBrainPrompt::query()->find($report->ai_brain_prompt_id) : null;
        $this->json("{$folder}/effective-prompts.json", $prompt ? [
            'prompt_id' => $prompt->getKey(),
            'prompt_key' => $prompt->key,
            'prompt_version' => $prompt->version,
            'system_template' => $prompt->system_template,
            'user_template' => $prompt->user_template,
            'model_settings' => $prompt->model_settings,
            'sanitized_effective_input' => $this->effectivePrompt($report),
            'input_tokens' => $report->input_tokens,
            'output_tokens' => $report->output_tokens,
        ] : [
            'prompt_id' => $report->ai_brain_prompt_id,
            'prompt_version' => $report->prompt_version,
        ]);
        $feature = $this->featureFor($report);
        $this->json("{$folder}/research-sources.json", $feature ? [
            'feature' => $feature->key,
            'research_status' => $feature->research_status,
            'approved_sources' => $feature->approved_sources,
            'last_research_at' => $feature->last_successful_research_at?->toIso8601String(),
        ] : []);
        $this->json("{$folder}/evaluation.json", $this->evaluation($report, $feature));
        $this->json("{$folder}/costs.json", [
            'provider_cost_usd' => $report->actual_provider_cost_usd,
            'ai_cost_usd' => $report->estimated_ai_cost_usd,
            'cost_basis' => $report->cost_basis,
        ]);

        file_put_contents(
            "{$folder}/report.html",
            view('prospects.report', ['report' => $report, 'token' => null])->render(),
        );
        file_put_contents(
            "{$folder}/report.pdf",
            Pdf::loadView('prospects.report-pdf', ['report' => $report])
                ->setPaper('a4')
                ->setOption(['isRemoteEnabled' => false, 'isHtml5ParserEnabled' => true])
                ->output(),
        );
        file_put_contents("{$folder}/SUMMARY.txt", $this->summary($report, $folder));
    }

    private function json(string $path, array $data): void
    {
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function sanitize(array $data): array
    {
        return json_decode(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);
    }

    private function fieldSanitize(array $data): array
    {
        $forbidden = ['api_key', 'api-key', 'apikey', 'token', 'password', 'secret', 'authorization', 'x-api-key', 'private_key'];

        $walk = function ($value, callable $self) use (&$walk, $forbidden) {
            if (is_array($value)) {
                $out = [];
                foreach ($value as $key => $item) {
                    $lower = strtolower((string) $key);
                    if (in_array($lower, $forbidden, true)) {
                        $out[$key] = '[redacted]';

                        continue;
                    }
                    if (is_string($item) && preg_match('#(https?://[^\s"]*(lh3\.googleusercontent\.com|googleusercontent|streetviewpixels|ggpht|googleapis\.com/.*/thumbnail|maps\.googleapis\.com|token=)[^\s"]*)#i', $item)) {
                        $out[$key] = '[redacted-media-url]';

                        continue;
                    }
                    $out[$key] = $self($item, $self);
                }

                return $out;
            }

            return $value;
        };

        return $walk($data, $walk);
    }

    private function proposedProfile(array $current, array $opportunities, string $mode): array
    {
        $proposed = $current;
        $exactChanges = [];
        $unconfirmed = [];
        $preservedServices = $this->existingServiceNames($current);

        foreach ($opportunities as $opportunity) {
            $field = (string) ($opportunity['field'] ?? '');
            $prepared = $opportunity['prepared_value'] ?? null;
            $services = $opportunity['prepared_services'] ?? null;
            $requiresConfirmation = (bool) ($opportunity['requires_confirmation'] ?? true);

            if ($field === 'service_list' && is_array($services) && $services !== []) {
                $merged = array_merge(
                    array_map(fn (string $name): array => ['name' => $name], $preservedServices),
                    $services,
                );
                $entry = [
                    'field' => 'service_list',
                    'path' => 'services',
                    'current' => $preservedServices,
                    'proposed' => $services,
                    'exact_prepared' => true,
                    'requires_confirmation' => $requiresConfirmation,
                ];

                if ($requiresConfirmation) {
                    $unconfirmed[] = $entry;
                } else {
                    data_set($proposed, 'services', $merged);
                    $exactChanges[] = $entry;
                }

                continue;
            }

            $products = $opportunity['prepared_products'] ?? null;

            if ($field === 'products' && is_array($products) && $products !== []) {
                $entry = [
                    'field' => 'products',
                    'path' => 'products',
                    'current' => null,
                    'proposed' => $products,
                    'exact_prepared' => true,
                    'requires_confirmation' => $requiresConfirmation,
                ];

                if ($requiresConfirmation) {
                    $unconfirmed[] = $entry;
                } else {
                    data_set($proposed, 'products', $products);
                    $exactChanges[] = $entry;
                }

                continue;
            }

            $path = $this->proposedFieldPath($field);

            if ($path === null || $prepared === null || is_array($prepared) || $prepared === '') {
                continue;
            }

            $entry = [
                'field' => $field,
                'path' => $path,
                'current' => data_get($current, $path, $opportunity['observed'] ?? null),
                'proposed' => $prepared,
                'exact_prepared' => true,
                'requires_confirmation' => $requiresConfirmation,
            ];

            if ($requiresConfirmation) {
                $unconfirmed[] = $entry;
            } else {
                data_set($proposed, $path, $prepared);
                $exactChanges[] = $entry;
            }
        }

        return [
            'basis' => 'current-profile.json',
            'business_name' => data_get($current, 'business_name', data_get($current, 'title')),
            'mode' => $mode,
            'preserved_existing_services' => $preservedServices,
            'proposed_profile' => $proposed,
            'exact_prepared_changes' => $exactChanges,
            'unconfirmed_candidates' => $unconfirmed,
        ];
    }

    private function diff(array $current, array $opportunities, string $mode): array
    {
        return collect($opportunities)->map(function (array $o) use ($current): array {
            $field = (string) ($o['field'] ?? '');
            $prepared = $o['prepared_value'] ?? null;
            $services = $o['prepared_services'] ?? null;
            $products = $o['prepared_products'] ?? null;
            $proposed = $prepared ?? $services ?? $products ?? null;

            return [
                'field' => $field,
                'title' => $o['title'] ?? null,
                'current' => $o['observed'] ?? data_get($current, $this->proposedFieldPath($field) ?? $field),
                'proposed' => $proposed,
                'operation_type' => $o['action_key'] ?? null,
                'evidence' => $o['evidence_keys'] ?? null,
                'confirmation_required' => (bool) ($o['requires_confirmation'] ?? true),
                'why_it_matters' => $o['why_it_matters'] ?? null,
            ];
        })->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function existingServiceNames(array $profile): array
    {
        return collect((array) data_get($profile, 'services', data_get($profile, 'service_items', [])))
            ->map(fn (mixed $service): string => trim((string) (is_array($service) ? ($service['name'] ?? '') : $service)))
            ->filter(fn (string $name): bool => $name !== '')
            ->values()
            ->all();
    }

    private function proposedFieldPath(string $field): ?string
    {
        return match ($field) {
            'business_description', 'description' => 'description',
            'primary_phone' => 'phone',
            'website' => 'website',
            'primary_category' => 'category',
            default => null,
        };
    }

    private function sourceComparison(ProspectReport $report): array
    {
        $snapshot = $report->business_snapshot ?? [];
        $profile = $report->profile_snapshot ?? [];
        $placesSelection = data_get(
            $report->search?->source_metadata ?? [],
            'google_places_selection',
            data_get($report->source_metadata, 'google_places_selection', []),
        );
        $places = [
            'business_name' => data_get($placesSelection, 'name'),
            'address' => data_get($placesSelection, 'address'),
            'city' => data_get($placesSelection, 'city'),
            'place_id' => data_get($placesSelection, 'place_id', $report->place_id),
            'source' => data_get($placesSelection, 'source', 'google_places_autocomplete'),
            'observed_at' => data_get($placesSelection, 'observed_at'),
        ];
        $dataforseo = [
            'business_name' => data_get($snapshot, 'business_name'),
            'category' => data_get($snapshot, 'category'),
            'address' => data_get($snapshot, 'address'),
            'rating' => data_get($snapshot, 'rating'),
            'review_count' => data_get($snapshot, 'review_count'),
            'website' => data_get($snapshot, 'website'),
            'phone' => data_get($snapshot, 'phone'),
            'description' => data_get($snapshot, 'description'),
            'work_hours' => data_get($snapshot, 'work_hours'),
            'services' => data_get($snapshot, 'services'),
            'place_id' => data_get($snapshot, 'place_id', $report->place_id),
        ];
        $fieldComparisons = [];

        foreach (['business_name', 'address', 'place_id'] as $field) {
            $fieldComparisons[] = $this->fieldComparison($places[$field] ?? null, $dataforseo[$field] ?? null, $field);
        }

        $connectedComparison = [];
        if ($report->audit_mode === 'connected') {
            foreach (['business_name', 'primary_phone', 'website', 'description', 'regular_hours'] as $field) {
                $publicValue = match ($field) {
                    'business_name' => $dataforseo['business_name'],
                    'primary_phone' => $dataforseo['phone'],
                    default => $dataforseo[$field] ?? null,
                };
                $connectedComparison[] = $this->fieldComparison($publicValue, data_get($profile, $field), $field);
            }
        }

        return [
            'identity_verification' => $report->identity_verification,
            'sources' => [
                $places['source'] === 'google_places_autocomplete'
                    ? ['name' => 'Google Places autocomplete', 'role' => 'exact business identity', 'status' => 'selected', ...$places]
                    : ['name' => 'Benchmark business identity input', 'role' => 'exact business identity supplied for internal validation', 'status' => 'configured', ...$places],
                ['name' => 'DataForSEO public profile', 'role' => 'public business evidence and local market research', 'status' => 'collected', ...$dataforseo],
                ...($report->audit_mode === 'connected' ? [[
                    'name' => 'Connected Google Business Profile',
                    'role' => 'authorized private profile read',
                    'status' => 'collected',
                    'business_name' => data_get($profile, 'business_name', $report->business_name),
                    'primary_phone' => data_get($profile, 'primary_phone'),
                    'website' => data_get($profile, 'website'),
                    'description' => data_get($profile, 'description'),
                    'regular_hours' => data_get($profile, 'regular_hours'),
                ]] : []),
            ],
            'google_places_vs_dataforseo' => $fieldComparisons,
            'public_vs_connected' => $connectedComparison,
            'note' => 'Collected values are preserved exactly; null means the source did not provide the value rather than a confirmed empty state.',
        ];
    }

    private function fieldComparison(mixed $public, mixed $connected, string $field): array
    {
        $publicScalar = is_array($public) ? json_encode($public, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_scalar($public) ? $public : null);
        $connectedScalar = is_array($connected) ? json_encode($connected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_scalar($connected) ? $connected : null);
        $same = $publicScalar === $connectedScalar;

        return [
            'field' => $field,
            'public' => $public,
            'connected' => $connected,
            'matches' => $same,
            'conflict' => ! $same && $publicScalar !== null && $connectedScalar !== null,
        ];
    }

    private function evaluation(ProspectReport $report, ?AiBrainFeature $feature): array
    {
        $execution = $report->ai_execution_id
            ? AiExecution::query()->find($report->ai_execution_id)
            : null;
        $evaluation = $execution?->ai_evaluation_id
            ? AiEvaluation::query()->find($execution->ai_evaluation_id)
            : null;

        return [
            'feature' => $feature?->key,
            'feature_evaluation_status' => $feature?->evaluation_status,
            'feature_research_status' => $feature?->research_status,
            'execution' => $execution ? [
                'status' => $execution->status,
                'operation' => $execution->operation,
                'provider' => $execution->provider,
                'model' => $execution->model,
                'output_summary' => $execution->output_summary,
                'input_tokens' => $execution->input_tokens,
                'output_tokens' => $execution->output_tokens,
                'estimated_cost' => $execution->estimated_cost,
            ] : null,
            'evaluation' => $evaluation ? [
                'status' => $evaluation->status,
                'passed' => $evaluation->passed,
                'summary' => $evaluation->summary,
                'deterministic_results' => $evaluation->deterministic_results,
                'ai_results' => $evaluation->ai_results,
            ] : null,
        ];
    }

    private function effectivePrompt(ProspectReport $report): ?array
    {
        $effective = data_get($report->source_metadata, 'effective_prompt');

        if (! is_array($effective)) {
            return null;
        }

        return [
            'system' => $this->fieldSanitizeText((string) ($effective['system'] ?? '')),
            'user' => $this->fieldSanitizeText((string) ($effective['user'] ?? '')),
        ];
    }

    private function fieldSanitizeText(string $text): string
    {
        $text = (string) preg_replace(
            '#(sk-[A-Za-z0-9_-]{8,}|[A-Za-z0-9]{20,}_[A-Za-z0-9]{8,})#',
            '[redacted-credential]',
            $text,
        );

        return (string) preg_replace(
            '#(https?://[^\s"]*(lh3\.googleusercontent\.com|googleusercontent|streetviewpixels|ggpht|googleapis\.com/.*/thumbnail|maps\.googleapis\.com|token=)[^\s"]*)#i',
            '[redacted-media-url]',
            $text,
        );
    }

    private function featureFor(ProspectReport $report): ?AiBrainFeature
    {
        if ($report->ai_brain_prompt_id) {
            $prompt = AiBrainPrompt::query()->find($report->ai_brain_prompt_id);
            if ($prompt) {
                return $prompt->feature;
            }
        }

        return AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
    }

    private function summary(ProspectReport $report, string $folder): string
    {
        return "Audit: {$report->business_name} ({$report->audit_mode})\n"
            ."ID: {$report->uuid}\n"
            ."Status: {$report->status} ({$report->analysis_status})\n"
            ."Observed: {$report->observed_at?->toIso8601String()}\n"
            ."Summary: {$report->summary}\n"
            .'Opportunities: '.count((array) $report->opportunities)."\n"
            ."Folder: {$folder}\n";
    }
}
