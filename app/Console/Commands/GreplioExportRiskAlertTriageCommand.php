<?php

namespace App\Console\Commands;

use App\Models\BrandVoiceSetting;
use App\Models\ReviewRiskAlert;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Signature('greplio:export-risk-alert-triage
    {--tenant= : Tenant id (required)}
    {--format=jsonl : Export format: jsonl or csv}
    {--all : Export all including resolved/dismissed}')]
#[Description('Export risk alert triage suggestions as JSONL or CSV.')]
class GreplioExportRiskAlertTriageCommand extends Command
{
    public function handle(): int
    {
        $tenantId = (int) $this->option('tenant');
        $format = $this->option('format') === 'csv' ? 'csv' : 'jsonl';
        $all = (bool) $this->option('all');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }

        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $tenantId)->first();

        $query = ReviewRiskAlert::query()
            ->with(['review', 'location'])
            ->where('tenant_id', $tenantId);

        if (! $all) {
            $query->where('status', 'open');
        }

        $query->orderBy('id');

        $timestamp = now()->format('Ymd-His');
        $filename = "greplio/exports/tenant-{$tenantId}-risk-alert-triage-{$timestamp}.{$format}";

        if ($format === 'csv') {
            return $this->exportCsv($query, $filename, $brandVoice);
        }

        return $this->exportJsonl($query, $filename, $brandVoice);
    }

    private function exportJsonl($query, string $filename, ?BrandVoiceSetting $brandVoice): int
    {
        $count = 0;
        $handle = fopen('php://temp', 'r+');

        $query->chunkById(100, function ($alerts) use (&$count, $handle, $brandVoice): void {
            foreach ($alerts as $alert) {
                $row = $this->buildExportRow($alert, $brandVoice);
                fwrite($handle, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
                $count++;
            }
        });

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        Storage::disk('local')->put($filename, $content);
        $this->info("Exported {$count} rows to storage/app/{$filename}");

        return self::SUCCESS;
    }

    private function exportCsv($query, string $filename, ?BrandVoiceSetting $brandVoice): int
    {
        $count = 0;
        $handle = fopen('php://temp', 'r+');
        $headerWritten = false;

        $query->chunkById(100, function ($alerts) use (&$count, $handle, &$headerWritten, $brandVoice): void {
            foreach ($alerts as $alert) {
                $row = $this->buildExportRow($alert, $brandVoice);

                if (! $headerWritten) {
                    fputcsv($handle, array_keys($row));
                    $headerWritten = true;
                }

                $values = array_map(function ($v) {
                    return is_array($v) ? json_encode($v) : (string) ($v ?? '');
                }, $row);

                fputcsv($handle, array_values($values));
                $count++;
            }
        });

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        Storage::disk('local')->put($filename, $content);
        $this->info("Exported {$count} rows to storage/app/{$filename}");

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildExportRow(ReviewRiskAlert $alert, ?BrandVoiceSetting $brandVoice): array
    {
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        return [
            'tenant_id' => $alert->tenant_id,
            'location_id' => $alert->location_id,
            'location_name' => $alert->location?->name ?? '',
            'review_id' => $alert->review_id,
            'alert_id' => $alert->id,
            'rating' => $alert->review?->rating,
            'review_text' => Str::limit((string) $alert->review?->review_text, 500),
            'review_language' => $alert->review?->original_language ?? '',
            'received_at' => $alert->review?->reviewed_at?->toIso8601String() ?? '',
            'status' => $alert->status,
            'biggest_risk_label' => $triage['biggest_risk_label'] ?? $alert->getBiggestRiskAttribute(),
            'severity' => $triage['severity'] ?? $alert->getCompositeSeverityAttribute(),
            'recommended_next_step' => $triage['recommended_next_step'] ?? $alert->getRecommendedNextStepAttribute(),
            'why_this_alert_exists' => $triage['why_this_alert_exists'] ?? $alert->getEvidenceAttribute(),
            'secondary_signals' => $triage['secondary_signals'] ?? $alert->getRiskSignalsAttribute(),
            'public_reply_allowed' => $triage['public_reply_allowed'] ?? true,
            'internal_manager_guidance' => $triage['internal_manager_guidance'] ?? '',
            'brand_voice_business_type' => '',
            'brand_voice_tone' => $brandVoice?->tone ?? '',
            'brand_voice_approval_mode' => $triage['ai_reply_snapshot']['approval_mode'] ?? '',
            'brand_voice_require_approval_rating_lte' => $triage['ai_reply_snapshot']['require_approval_for_rating_lte'] ?? '',
            'brand_voice_allow_high_risk_ai' => $triage['ai_reply_snapshot']['allow_ai_for_high_risk'] ?? '',
            'brand_voice_allow_critical_risk_ai' => $triage['ai_reply_snapshot']['allow_ai_for_critical_risk'] ?? '',
            'triage_source' => $triage['source'] ?? 'live',
            'triage_model' => $triage['model'] ?? '',
            'triage_version' => $triage['version'] ?? '',
            'quality_flags' => $triage['quality_flags'] ?? [],
        ];
    }
}
