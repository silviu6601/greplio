<?php

namespace App\Console\Commands;

use App\Services\Greplio\Reportability\ReportabilityPolicyPackService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 27A.1 — refresh the official Google policy sources once and freeze the
 * structured policy pack a benchmark will use.
 *
 * The frozen row is immutable, so every review of a calibration run reads the
 * same POLICY_PACK_VERSION / POLICY_PACK_HASH / REFRESHED_AT even if caches are
 * cleared or tests run in between.
 */
#[Signature('greplio:reportability-policy-pack:pin {--no-refresh : Freeze the current snapshot without fetching the official pages again}')]
#[Description('Freeze one immutable official Google reportability policy pack for a benchmark run.')]
class GreplioReportabilityPolicyPackPinCommand extends Command
{
    public function handle(ReportabilityPolicyPackService $policyPack): int
    {
        $pack = $policyPack->pinOfficialSnapshot(refresh: ! (bool) $this->option('no-refresh'));

        $this->table(['Key', 'Value'], [
            ['POLICY_PACK_VERSION', $pack->version],
            ['POLICY_PACK_HASH', $pack->hash],
            ['CATEGORY_VERSION', $pack->category_version],
            ['REFRESHED_AT', (string) ($pack->refreshed_at?->toIso8601String() ?? '')],
            ['FROZEN_AT', $pack->frozen_at?->toIso8601String()],
            ['SOURCE_STATUS', $pack->source_status],
            ['OFFICIAL_SOURCES', (string) count((array) $pack->official_sources)],
            ['CATEGORIES', (string) count((array) $pack->categories)],
        ]);

        foreach ((array) $pack->official_sources as $source) {
            $this->line(sprintf(
                'source: %s [%s] http=%s checked=%s',
                (string) ($source['url'] ?? ''),
                (string) ($source['type'] ?? ''),
                (string) ($source['http_status'] ?? '—'),
                (string) ($source['last_checked_at'] ?? '—'),
            ));
        }

        return self::SUCCESS;
    }
}
