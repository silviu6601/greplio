<?php

namespace App\Console\Commands;

use App\Constants\ReviewRiskAlertStatus;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewRiskTriageService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:regenerate-risk-alert-triage
    {--tenant= : Tenant id}
    {--location= : Location id}
    {--force : Overwrite existing triage}
    {--dry-run : Show counts without writing}
    {--limit= : Max alerts to process}
    {--only-open : Only process open alerts (default true)}
    {--use-ai : Use AI for triage generation}')]
#[Description('Regenerate risk alert triage suggestions using deterministic rules and optional AI.')]
class GreplioRegenerateRiskAlertTriageCommand extends Command
{
    public function handle(ReviewRiskTriageService $triageService): int
    {
        $tenantId = $this->option('tenant');
        $locationId = $this->option('location');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $onlyOpen = (bool) ($this->option('only-open') ?? true);
        $useAi = (bool) $this->option('use-ai');

        // Brand voice context
        $brandVoice = null;

        if ($tenantId !== null) {
            $brandVoice = BrandVoiceSetting::query()->where('tenant_id', (int) $tenantId)->first();
        }

        $this->info('=== Risk Alert Triage Regeneration ===');

        $industry = IndustryOnboardingSetting::query()
            ->where('tenant_id', (int) $tenantId)
            ->first();

        $this->info('Business type: '.($industry?->industry ?? 'none'));
        $this->info('Brand voice loaded: '.($brandVoice !== null ? 'yes' : 'no'));

        if ($brandVoice !== null) {
            $this->info('  Tone: '.$brandVoice->tone);

            if ($brandVoice->compliance_notes !== null) {
                $this->info('  Compliance notes: '.$brandVoice->compliance_notes);
            }
        }

        $this->info('Dry run: '.($dryRun ? 'yes' : 'no'));
        $this->info('Force: '.($force ? 'yes' : 'no'));
        $this->info('Use AI: '.($useAi ? 'yes' : 'no'));
        $this->info('');

        $query = ReviewRiskAlert::query()->with(['review', 'tenant', 'location']);

        if ($tenantId !== null) {
            $query->where('tenant_id', (int) $tenantId);
        }

        if ($locationId !== null) {
            $query->where('location_id', (int) $locationId);
        }

        if ($onlyOpen) {
            $query->where('status', ReviewRiskAlertStatus::OPEN);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        $query->orderBy('id');

        $total = 0;
        $written = 0;
        $deterministic = 0;
        $aiSaved = 0;
        $fallbackSaved = 0;
        $skippedExisting = 0;
        $skippedClosed = 0;
        $highCriticalBlocked = 0;

        $query->chunkById(100, function ($alerts) use (
            &$total, &$written, &$deterministic, &$aiSaved, &$fallbackSaved,
            &$skippedExisting, &$skippedClosed, &$highCriticalBlocked,
            $triageService, $force, $dryRun, $useAi
        ): void {
            foreach ($alerts as $alert) {
                $total++;

                if ($alert->status !== ReviewRiskAlertStatus::OPEN) {
                    $skippedClosed++;

                    continue;
                }

                if (! $dryRun) {
                    $result = $triageService->computeTriage($alert, $force, $useAi);

                    if (($result['skipped'] ?? false)) {
                        $skippedExisting++;

                        continue;
                    }

                    $written++;
                    $source = $result['source'] ?? 'deterministic';

                    if ($source === ReviewRiskTriageService::SOURCE_DETERMINISTIC) {
                        $deterministic++;
                    } elseif ($source === ReviewRiskTriageService::SOURCE_AI) {
                        $aiSaved++;
                    } else {
                        $fallbackSaved++;
                    }

                    // Check high/critical public reply blocked
                    $triage = $alert->metadata['risk_alert_triage'] ?? null;

                    if ($triage !== null && in_array('high_or_critical_public_reply_blocked', $triage['quality_flags'] ?? [], true)) {
                        $highCriticalBlocked++;
                    }
                }
            }
        });

        $this->info("Total considered: {$total}");
        $this->info("Total written: {$written}");
        $this->info("  Deterministic saved: {$deterministic}");
        $this->info("  AI saved: {$aiSaved}");
        $this->info("  Fallback saved: {$fallbackSaved}");
        $this->info("Skipped (existing): {$skippedExisting}");
        $this->info("Skipped (closed): {$skippedClosed}");
        $this->info("High/critical public reply blocked: {$highCriticalBlocked}");
        $this->info('');
        $this->info('Export hint: php artisan greplio:export-risk-alert-triage --tenant='.($tenantId ?? '{id}').' --format=jsonl');

        return self::SUCCESS;
    }
}
