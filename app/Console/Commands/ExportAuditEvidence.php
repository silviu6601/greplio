<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\ProspectReport;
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
        $proposed = $this->proposedProfile($current, (array) $report->opportunities);
        $diff = $this->diff($current, (array) $report->opportunities);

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
        ]);
        $this->json("{$folder}/current-profile.json", $this->sanitize($current));
        $this->json("{$folder}/google-places.json", [
            'place_id' => $report->place_id,
            'cid' => $report->cid,
            'business_name' => $report->business_name,
            'address' => $report->address,
            'source' => 'google_places_autocomplete_selection',
        ]);
        $this->json("{$folder}/dataforseo-profile.json", $this->sanitize([
            'business_snapshot' => $report->business_snapshot,
            'source_metadata' => $report->source_metadata,
        ]));
        $this->json("{$folder}/business-evidence.json", $this->sanitize([
            'evidence_graph' => $report->evidence_graph,
            'website_evidence' => $report->website_evidence,
        ]));
        $this->json("{$folder}/source-comparison.json", $report->source_comparison ?: [
            'sources' => [
                ['name' => 'Google Places selection', 'status' => 'selected', 'identity' => $report->identity_verification],
                ['name' => 'DataForSEO', 'status' => 'collected', 'provider' => 'dataforseo'],
            ],
        ]);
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
        $this->json("{$folder}/suggested-changes.json", $this->sanitize($report->opportunities));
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
        $this->json("{$folder}/evaluation.json", $feature ? [
            'feature' => $feature->key,
            'evaluation_status' => $feature->evaluation_status,
            'research_status' => $feature->research_status,
        ] : []);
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
                    if (is_string($item) && preg_match('#(https?://[^\s"]*(lh3\.googleusercontent\.com|googleusercontent|token=)[^\s"]*)#i', $item)) {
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

    private function proposedProfile(array $current, array $opportunities): array
    {
        $proposed = $current;

        foreach ($opportunities as $opportunity) {
            $field = $opportunity['field'] ?? null;
            $prepared = $opportunity['prepared_value'] ?? null;
            $services = $opportunity['prepared_services'] ?? null;
            $requiresConfirmation = (bool) ($opportunity['requires_confirmation'] ?? true);

            if ($requiresConfirmation) {
                continue;
            }

            if ($field && $prepared !== null && ! is_array($prepared)) {
                data_set($proposed, $field, $prepared);
            } elseif ($field === 'service_list' && is_array($services)) {
                data_set($proposed, $field, $services);
            }
        }

        return $proposed;
    }

    private function diff(array $current, array $opportunities): array
    {
        return collect($opportunities)->map(function (array $o) use ($current): array {
            $field = $o['field'] ?? null;
            $prepared = $o['prepared_value'] ?? null;
            $services = $o['prepared_services'] ?? null;
            $proposed = $prepared ?? $services ?? null;

            return [
                'field' => $field,
                'title' => $o['title'] ?? null,
                'current' => $o['observed'] ?? data_get($current, (string) $field),
                'proposed' => $proposed,
                'operation_type' => $o['action_key'] ?? null,
                'evidence' => $o['evidence_keys'] ?? null,
                'confirmation_required' => (bool) ($o['requires_confirmation'] ?? true),
                'why_it_matters' => $o['why_it_matters'] ?? null,
            ];
        })->values()->all();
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
