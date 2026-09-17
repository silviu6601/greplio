<?php

namespace App\Console\Commands;

use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueContextFingerprint;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueMaterializer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 26B — build the customer-facing Customer Issues workflow rows from the
 * canonical analyses. Read-only with respect to the analyses, 0 AI calls: it
 * also backfills the review/context fingerprint so a later sync can skip the
 * paid call for a review whose analysis already answers the same question.
 */
#[Signature('greplio:customer-issues:materialize {--tenant-id=} {--location-id=} {--all-tenants} {--skip-fingerprints}')]
#[Description('Materialize Customer Issues rows from the canonical Customer Issue analyses (0 AI calls).')]
class GreplioCustomerIssuesMaterializeCommand extends Command
{
    public function handle(
        CustomerIssueMaterializer $materializer,
        CustomerIssueContextFingerprint $fingerprint,
    ): int {
        $tenantIds = $this->tenantIds();

        if ($tenantIds === []) {
            $this->error('Pass --tenant-id=<id> or --all-tenants.');

            return self::FAILURE;
        }

        $locationId = filled($this->option('location-id')) ? (int) $this->option('location-id') : null;

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $fingerprints = 0;

        foreach ($tenantIds as $tenantId) {
            $result = $materializer->materializeTenant($tenantId, $locationId);
            $created += $result['created'];
            $updated += $result['updated'];
            $skipped += $result['skipped'];

            if (! $this->option('skip-fingerprints')) {
                $fingerprints += $this->backfillFingerprints($fingerprint, $tenantId, $locationId);
            }
        }

        $this->table(['Key', 'Value'], [
            ['tenants', (string) count($tenantIds)],
            ['issues created', (string) $created],
            ['issues updated', (string) $updated],
            ['reviews skipped', (string) $skipped],
            ['fingerprints backfilled', (string) $fingerprints],
            ['ai calls', '0'],
        ]);

        return self::SUCCESS;
    }

    /**
     * @return array<int, int>
     */
    private function tenantIds(): array
    {
        if (filled($this->option('tenant-id'))) {
            return [(int) $this->option('tenant-id')];
        }

        if ($this->option('all-tenants')) {
            return Tenant::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return [];
    }

    private function backfillFingerprints(
        CustomerIssueContextFingerprint $fingerprint,
        int $tenantId,
        ?int $locationId,
    ): int {
        $query = CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->whereNull('context_fingerprint')
            ->orderBy('id');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        $backfilled = 0;

        foreach ($query->cursor() as $analysis) {
            $review = Review::query()->find($analysis->review_id);

            if ($review === null) {
                continue;
            }

            $analysis->forceFill([
                'context_fingerprint' => $fingerprint->for($review, $analysis->playbook_version),
            ])->save();

            $backfilled++;
        }

        return $backfilled;
    }
}
