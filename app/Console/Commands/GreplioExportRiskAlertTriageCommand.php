<?php

namespace App\Console\Commands;

use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReviewRiskAlert;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Signature('greplio:export-risk-alert-triage
    {--tenant= : Tenant id (required)}
    {--format=jsonl : Export format: jsonl or csv}
    {--all : Export all including resolved/dismissed}
    {--raw-alerts : Export one row per alert record (debug only)}')]
#[Description('Export risk alert triage suggestions as JSONL or CSV, grouped by review by default.')]
class GreplioExportRiskAlertTriageCommand extends Command
{
    public function handle(): int
    {
        $tenantId = (int) $this->option('tenant');
        $format = $this->option('format') === 'csv' ? 'csv' : 'jsonl';
        $all = (bool) $this->option('all');
        $rawAlerts = (bool) $this->option('raw-alerts');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }

        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $tenantId)->first();
        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $tenantId)->first();

        $timestamp = now()->format('Ymd-His');
        $mode = $rawAlerts ? 'raw' : 'grouped';
        $filename = "greplio/exports/tenant-{$tenantId}-risk-alert-triage-{$mode}-{$timestamp}.{$format}";

        if ($rawAlerts) {
            return $this->exportRawAlerts($tenantId, $all, $format, $filename, $brandVoice, $industry);
        }

        return $this->exportGroupedByReview($tenantId, $all, $format, $filename, $brandVoice, $industry);
    }

    private function exportGroupedByReview(
        int $tenantId,
        bool $all,
        string $format,
        string $filename,
        ?BrandVoiceSetting $brandVoice,
        ?IndustryOnboardingSetting $industry
    ): int {
        // Get distinct review_ids with open alerts (or all if --all)
        $statusFilter = $all ? [] : ['open'];

        $reviewIds = ReviewRiskAlert::query()
            ->where('tenant_id', $tenantId)
            ->when($statusFilter !== [], fn ($q) => $q->whereIn('status', $statusFilter))
            ->distinct('review_id')
            ->pluck('review_id');

        $count = 0;
        $handle = fopen('php://temp', 'r+');
        $headerWritten = false;

        foreach ($reviewIds as $reviewId) {
            $alerts = ReviewRiskAlert::query()
                ->with(['review', 'location'])
                ->where('tenant_id', $tenantId)
                ->where('review_id', $reviewId)
                ->when($statusFilter !== [], fn ($q) => $q->whereIn('status', $statusFilter))
                ->get();

            if ($alerts->isEmpty()) {
                continue;
            }

            $representative = $alerts->first();
            $row = $this->buildGroupedRow($representative, $alerts, $brandVoice, $industry);

            if ($format === 'csv') {
                if (! $headerWritten) {
                    fputcsv($handle, array_keys($row));
                    $headerWritten = true;
                }
                fputcsv($handle, array_values(array_map(function ($v) {
                    return is_array($v) ? json_encode($v) : (string) ($v ?? '');
                }, $row)));
            } else {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            }

            $count++;
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        Storage::disk('local')->put($filename, $content);
        $this->info("Exported {$count} grouped review rows to storage/app/{$filename}");

        return self::SUCCESS;
    }

    private function exportRawAlerts(
        int $tenantId,
        bool $all,
        string $format,
        string $filename,
        ?BrandVoiceSetting $brandVoice,
        ?IndustryOnboardingSetting $industry
    ): int {
        $query = ReviewRiskAlert::query()
            ->with(['review', 'location'])
            ->where('tenant_id', $tenantId);

        if (! $all) {
            $query->where('status', 'open');
        }

        $query->orderBy('id');

        $count = 0;
        $handle = fopen('php://temp', 'r+');
        $headerWritten = false;

        $query->chunkById(100, function ($alerts) use (&$count, $handle, &$headerWritten, $format, $brandVoice, $industry): void {
            foreach ($alerts as $alert) {
                $row = $this->buildRawRow($alert, $brandVoice, $industry);

                if ($format === 'csv') {
                    if (! $headerWritten) {
                        fputcsv($handle, array_keys($row));
                        $headerWritten = true;
                    }
                    fputcsv($handle, array_values(array_map(function ($v) {
                        return is_array($v) ? json_encode($v) : (string) ($v ?? '');
                    }, $row)));
                } else {
                    fwrite($handle, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
                }

                $count++;
            }
        });

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        Storage::disk('local')->put($filename, $content);
        $this->info("Exported {$count} raw alert rows to storage/app/{$filename}");

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, ReviewRiskAlert>  $alerts
     * @return array<string, mixed>
     */
    private function buildGroupedRow(
        ReviewRiskAlert $representative,
        $alerts,
        ?BrandVoiceSetting $brandVoice,
        ?IndustryOnboardingSetting $industry
    ): array {
        $triage = $this->safeTriage($representative);

        // Collect all signals from all alerts, deduplicated
        $allSignals = [];
        foreach ($alerts as $a) {
            foreach ($a->getRiskSignalsAttribute() as $s) {
                if (! in_array($s, $allSignals, true)) {
                    $allSignals[] = $s;
                }
            }
        }

        return [
            'review_id' => $representative->review_id,
            'alert_ids' => $alerts->pluck('id')->toArray(),
            'grouped_alert_count' => $alerts->count(),
            'location_name' => $representative->location?->name ?? '',
            'rating' => $representative->review?->rating,
            'review_text' => Str::limit((string) $representative->review?->review_text, 500),
            'review_language' => $representative->review?->original_language ?? '',
            'received_at' => $representative->review?->reviewed_at?->toIso8601String() ?? '',
            'status' => $representative->status,
            'biggest_risk_label' => $representative->getBiggestRiskAttribute(),
            'severity' => $representative->getCompositeSeverityAttribute(),
            'recommended_next_step' => $representative->getRecommendedNextStepAttribute(),
            'why_this_alert_exists' => $representative->getEvidenceAttribute(),
            'secondary_signals' => $allSignals,
            'risk_signal_count' => count($allSignals),
            'brand_voice_business_type' => $industry?->industry ?? '',
            'brand_voice_business_type_label' => $this->businessTypeLabel($industry?->industry),
            'brand_voice_tone' => $brandVoice?->tone ?? '',
            'brand_voice_approved_phrases' => $brandVoice?->approved_phrases ?? [],
            'brand_voice_forbidden_phrases' => $brandVoice?->forbidden_phrases ?? [],
            'brand_voice_compliance_notes' => $brandVoice?->compliance_notes ?? '',
            'brand_voice_default_apology_style' => $brandVoice?->default_apology_style ?? '',
            'ai_draft_replies_enabled' => $triage['ai_reply_snapshot']['enabled'] ?? false,
            'ai_approval_mode' => $triage['ai_reply_snapshot']['approval_mode'] ?? '',
            'ai_require_approval_for_rating_lte' => $triage['ai_reply_snapshot']['require_approval_for_rating_lte'] ?? '',
            'ai_allow_high_risk' => $triage['ai_reply_snapshot']['allow_ai_for_high_risk'] ?? '',
            'ai_allow_critical_risk' => $triage['ai_reply_snapshot']['allow_ai_for_critical_risk'] ?? '',
            'public_reply_allowed' => $triage['public_reply_allowed'] ?? false,
            'human_review_required' => $triage['human_review_required'] ?? false,
            'triage_source' => $triage['source'] ?? 'missing',
            'triage_mode' => $triage['triage_mode'] ?? 'missing',
            'triage_model' => $triage['model'] ?? null,
            'triage_reasoning_effort' => $triage['reasoning_effort'] ?? null,
            'triage_max_output_tokens' => $triage['max_output_tokens'] ?? null,
            'triage_version' => $triage['version'] ?? '',
            'provider_attempted' => $triage['provider_attempted'] ?? false,
            'provider_succeeded' => $triage['provider_succeeded'] ?? false,
            'ai_enabled_resolved' => $triage['ai_enabled_resolved'] ?? null,
            'ai_enabled_source' => $triage['ai_enabled_source'] ?? null,
            'ai_disabled_reason' => $triage['ai_disabled_reason'] ?? null,
            'fallback_used' => (bool) ($triage['fallback_used'] ?? false),
            'fallback_reason' => $triage['fallback_reason'] ?? null,
            'quality_flags' => $triage['quality_flags'] ?? [],
            'urgency' => $triage['urgency'] ?? '',
            'confidence' => $triage['confidence'] ?? '',
            'incident_cluster_name' => $triage['incident_cluster']['name'] ?? null,
            'incident_cluster_reason' => $triage['incident_cluster']['reason'] ?? null,
            'what_happened' => $triage['manager_playbook']['what_happened'] ?? '',
            'why_it_matters' => $triage['manager_playbook']['why_it_matters'] ?? '',
            'recommended_owner_action' => $triage['manager_playbook']['recommended_owner_action'] ?? '',
            'immediate_next_steps' => $triage['manager_playbook']['immediate_next_steps'] ?? [],
            'evidence_to_collect' => $triage['manager_playbook']['evidence_to_collect'] ?? [],
            'public_reply_guidance' => $triage['manager_playbook']['public_reply_guidance'] ?? '',
            'do_not_do' => $triage['manager_playbook']['do_not_do'] ?? [],
            'sla' => $triage['manager_playbook']['sla'] ?? '',
            'assigned_team_hint' => $triage['manager_playbook']['assigned_team_hint'] ?? '',
            // New owner-facing accessors
            'manager_summary' => $representative->getManagerSummaryAttribute(),
            'business_impact' => $representative->getBusinessImpactAttribute(),
            'owner_action_label' => $representative->getOwnerActionLabelAttribute(),
            'internal_next_steps' => $representative->getInternalNextStepsAttribute(),
            'evidence_to_collect_list' => $representative->getEvidenceToCollectAttribute(),
            'public_reply_guidance_display' => $representative->getPublicReplyGuidanceAttribute(),
            'avoid_doing' => $representative->getAvoidDoingAttribute(),
            'due_label' => $representative->getDueLabelAttribute(),
            'assigned_team_label' => $representative->getAssignedTeamLabelAttribute(),
            'triage_quality_label' => $representative->getTriageQualityLabelAttribute(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRawRow(ReviewRiskAlert $alert, ?BrandVoiceSetting $brandVoice, ?IndustryOnboardingSetting $industry): array
    {
        $triage = $this->safeTriage($alert);

        return [
            'alert_id' => $alert->id,
            'review_id' => $alert->review_id,
            'location_name' => $alert->location?->name ?? '',
            'rating' => $alert->review?->rating,
            'review_text' => Str::limit((string) $alert->review?->review_text, 500),
            'status' => $alert->status,
            'biggest_risk_label' => $triage['biggest_risk_label'] ?? $alert->getBiggestRiskAttribute(),
            'severity' => $triage['severity'] ?? $alert->getCompositeSeverityAttribute(),
            'recommended_next_step' => $triage['recommended_next_step'] ?? $alert->getRecommendedNextStepAttribute(),
            'why_this_alert_exists' => $triage['why_this_alert_exists'] ?? $alert->getEvidenceAttribute(),
            'secondary_signals' => $triage['secondary_signals'] ?? $alert->getRiskSignalsAttribute(),
            'brand_voice_business_type' => $industry?->industry ?? '',
            'brand_voice_business_type_label' => $this->businessTypeLabel($industry?->industry),
            'brand_voice_tone' => $brandVoice?->tone ?? '',
            'public_reply_allowed' => $triage['public_reply_allowed'] ?? false,
            'human_review_required' => $triage['human_review_required'] ?? false,
            'triage_source' => $triage['source'] ?? 'missing',
            'triage_mode' => $triage['triage_mode'] ?? 'missing',
            'triage_model' => $triage['model'] ?? null,
            'triage_reasoning_effort' => $triage['reasoning_effort'] ?? null,
            'triage_max_output_tokens' => $triage['max_output_tokens'] ?? null,
            'triage_version' => $triage['version'] ?? '',
            'provider_attempted' => $triage['provider_attempted'] ?? false,
            'provider_succeeded' => $triage['provider_succeeded'] ?? false,
            'ai_enabled_resolved' => $triage['ai_enabled_resolved'] ?? null,
            'ai_enabled_source' => $triage['ai_enabled_source'] ?? null,
            'ai_disabled_reason' => $triage['ai_disabled_reason'] ?? null,
            'fallback_used' => (bool) ($triage['fallback_used'] ?? false),
            'fallback_reason' => $triage['fallback_reason'] ?? null,
            'quality_flags' => $triage['quality_flags'] ?? [],
            'urgency' => $triage['urgency'] ?? '',
            'confidence' => $triage['confidence'] ?? '',
            'incident_cluster_name' => $triage['incident_cluster']['name'] ?? null,
        ];
    }

    private function businessTypeLabel(?string $industry): string
    {
        return match ($industry) {
            'bar_pub' => 'Bar / Pub',
            'restaurant' => 'Restaurant',
            'cafe' => 'Cafe',
            'hotel' => 'Hotel',
            'healthcare' => 'Healthcare',
            'dental' => 'Dental',
            default => (string) ($industry ?? ''),
        };
    }

    /**
     * Return a safe triage array from an alert, never null.
     * When triage metadata is missing, returns defaults that mark the row as missing.
     *
     * @return array<string, mixed>
     */
    private function safeTriage(ReviewRiskAlert $alert): array
    {
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        if (is_array($triage)) {
            return $triage;
        }

        return [
            'source' => 'missing',
            'triage_mode' => 'missing',
            'model' => null,
            'reasoning_effort' => null,
            'max_output_tokens' => null,
            'version' => '',
            'provider_attempted' => false,
            'provider_succeeded' => false,
            'ai_enabled_resolved' => (bool) config('services.greplio.risk_triage_ai_enabled', false),
            'ai_enabled_source' => 'env',
            'ai_disabled_reason' => 'missing_triage_metadata',
            'fallback_used' => true,
            'fallback_reason' => 'missing_triage_metadata',
            'public_reply_allowed' => false,
            'human_review_required' => false,
            'quality_flags' => [],
            'urgency' => '',
            'confidence' => '',
            'incident_cluster' => null,
            'manager_playbook' => null,
            'ai_reply_snapshot' => null,
            'biggest_risk_label' => $alert->getBiggestRiskAttribute(),
            'severity' => $alert->getCompositeSeverityAttribute(),
            'recommended_next_step' => $alert->getRecommendedNextStepAttribute(),
            'why_this_alert_exists' => $alert->getEvidenceAttribute(),
            'secondary_signals' => $alert->getRiskSignalsAttribute(),
        ];
    }
}
