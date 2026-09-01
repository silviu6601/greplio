<?php

namespace App\Services\Greplio\Outcomes;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioTrustRecord;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;

/**
 * Step 17A — bounded trust transitions for outcome intelligence.
 *
 * Only material state transitions are recorded (sustained improvement
 * observed, issue relapsed), and only once per issue/state. No analytics
 * spam; Trust Record remains lifecycle facts.
 */
class GreplioOutcomeTrustService
{
    public function __construct(
        private GreplioTrustRecordService $trust,
    ) {}

    /**
     * @param  array<string, mixed>  $outcomes
     */
    public function recordTransitions(Tenant $tenant, array $outcomes): int
    {
        $recorded = 0;
        foreach ($outcomes['sustained_improvements'] ?? [] as $issue) {
            if ($this->alreadyRecorded($tenant, (int) $issue['issue_id'], GreplioTrustEventType::SUSTAINED_IMPROVEMENT_OBSERVED)) {
                continue;
            }
            $this->record($tenant, $issue, GreplioTrustEventType::SUSTAINED_IMPROVEMENT_OBSERVED, 'Sustained improvement observed after resolution; same durable issue lineage stable.');
            $recorded++;
        }

        foreach ($outcomes['reopened_issues'] ?? [] as $issue) {
            if ($this->alreadyRecorded($tenant, (int) $issue['issue_id'], GreplioTrustEventType::ISSUE_RELAPSED)) {
                continue;
            }
            $this->record($tenant, $issue, GreplioTrustEventType::ISSUE_RELAPSED, 'Resolved issue relapsed with fresh evidence; same durable issue lineage reopened.');
            $recorded++;
        }

        return $recorded;
    }

    private function alreadyRecorded(Tenant $tenant, int $issueId, string $eventType): bool
    {
        return GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', $eventType)
            ->where('resource_type', 'business_issue')
            ->where('resource_id', $issueId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $issue
     */
    private function record(Tenant $tenant, array $issue, string $eventType, string $reason): void
    {
        $this->trust->record(
            $tenant,
            'outcome_intelligence',
            $eventType,
            (int) $issue['location_id'],
            'outcome_intelligence',
            'business_issue',
            (int) $issue['issue_id'],
            null,
            null,
            GreplioTrustActorType::GREPLIO,
            null,
            $reason,
            null,
            null,
            null,
            [
                'issue_type' => $issue['issue_type'],
                'stability_class' => $issue['stability_class'] ?? $issue['current_state'] ?? null,
                'resolved_at' => $issue['resolved_at'] ?? null,
                'causality' => 'not_claimed',
            ],
            now(),
        );
    }
}
