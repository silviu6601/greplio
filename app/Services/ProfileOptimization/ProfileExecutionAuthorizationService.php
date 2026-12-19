<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunity;
use App\Models\User;
use App\Services\LocationAccessService;
use LogicException;

class ProfileExecutionAuthorizationService
{
    public function __construct(
        private readonly ProfileChangeValidator $changes,
        private readonly LocationAccessService $access,
    ) {}

    public function approve(BusinessAction $action, User $approver): string
    {
        if (! $this->access->canManage($approver, $action->location)) {
            throw new LogicException('The approving user cannot manage this location.');
        }

        $action->forceFill([
            'approved_by' => $approver->getKey(),
            'authorized_at' => now(),
        ]);

        $fingerprint = $this->fingerprint($action);
        $action->authorization_fingerprint = $fingerprint;

        return $fingerprint;
    }

    public function assertValid(BusinessAction $action): void
    {
        if ($action->status !== 'approved'
            || $action->authorized_at === null
            || $action->approved_by === null
            || ! filled($action->authorization_fingerprint)) {
            throw new ProfileOptimizationException(
                'authorization_invalid',
                'Specific, current customer authorization is required before execution.',
            );
        }

        $approver = User::query()->find($action->approved_by);

        if (! $approver instanceof User || ! $this->access->canManage($approver, $action->location)) {
            throw new ProfileOptimizationException(
                'authorization_revoked',
                'The approving customer no longer has permission to manage this location.',
            );
        }

        if (! hash_equals((string) $action->authorization_fingerprint, $this->fingerprint($action))) {
            throw new ProfileOptimizationException(
                'proposal_modified',
                'The approved proposal changed and must be reviewed again.',
            );
        }

        $this->assertSourceOpportunityCurrent($action);
    }

    public function fingerprint(BusinessAction $action): string
    {
        $payload = [
            'tenant_id' => $action->tenant_id,
            'location_id' => $action->location_id,
            'google_location_id' => (string) $action->location?->google_location_id,
            'action_type' => $action->registry_key,
            'proposed_value' => $this->canonicalize($action->proposed_value),
            'current_value_hash' => (string) $action->current_value_hash,
            'proposal_version' => (int) ($action->proposal_version ?? 1),
            'approver_id' => $action->approved_by,
            'approved_at' => $action->authorized_at?->toIso8601String(),
            'source_opportunity_version' => (string) $action->source_opportunity_version,
            'source_evidence_fingerprint' => (string) $action->source_evidence_fingerprint,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function assertSourceOpportunityCurrent(BusinessAction $action): void
    {
        if ($action->growth_opportunity_id === null) {
            return;
        }

        $opportunity = GrowthOpportunity::query()->find($action->growth_opportunity_id);

        if (! $opportunity instanceof GrowthOpportunity
            || ! $opportunity->isActive()
            || (int) $opportunity->tenant_id !== (int) $action->tenant_id
            || (int) $opportunity->location_id !== (int) $action->location_id
            || (string) $opportunity->snapshot_id !== (string) $action->source_opportunity_version
            || (string) $opportunity->evidence_fingerprint !== (string) $action->source_evidence_fingerprint) {
            throw new ProfileOptimizationException(
                'source_opportunity_stale',
                'The growth opportunity that justified this action has changed. Please prepare a fresh proposal.',
            );
        }
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
}
