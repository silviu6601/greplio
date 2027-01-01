<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\ServiceIdentity;
use App\Services\LocationAccessService;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a qualified Growth Opportunity into one reviewable profile action.
 *
 * The bridge deliberately supports only opportunities whose business facts are
 * confirmed and whose improvement maps to an existing, safe profile update.
 * Measurement and research opportunities stay in the Growth Opportunity record;
 * they are never fabricated into profile writes.
 */
class GrowthActionBridge
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly BusinessActionRegistry $registry,
        private readonly ProfileOpportunityService $opportunities,
        private readonly ProfileChangeValidator $validator,
        private readonly ProfileChangePayloadBuilder $payloads,
        private readonly ProfileValueFormatter $formatter,
        private readonly ServiceDescriptionDrafter $drafter,
    ) {}

    /**
     * @return Collection<int, GrowthOpportunity>
     */
    public function actionable(Location $location): Collection
    {
        $openStatuses = [
            'awaiting_approval',
            'approved',
            'applying',
            'submitted_awaiting_google_review',
            'applied_verified',
            'applied_verified_simulated',
        ];
        $openServiceKeys = GrowthOpportunity::query()
            ->whereIn('id', BusinessAction::query()
                ->where('location_id', $location->getKey())
                ->whereIn('status', $openStatuses)
                ->whereNotNull('growth_opportunity_id')
                ->pluck('growth_opportunity_id'))
            ->get()
            ->map(fn (GrowthOpportunity $opportunity): string => ServiceIdentity::canonical((string) $opportunity->offering))
            ->filter()
            ->unique()
            ->all();

        return GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->whereNull('superseded_at')
            ->where('lifecycle_state', 'confirmed')
            ->whereIn('type', [
                GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
                GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
                GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
            ])
            ->latest('generated_at')
            ->get()
            ->reject(fn (GrowthOpportunity $opportunity): bool => data_get($opportunity->evidence, 'source') === 'category')
            ->reject(fn (GrowthOpportunity $opportunity): bool => in_array(
                ServiceIdentity::canonical((string) $opportunity->offering),
                $openServiceKeys,
                true,
            ))
            ->unique(fn (GrowthOpportunity $opportunity): string => $opportunity->type.'|'.ServiceIdentity::canonical((string) $opportunity->offering))
            ->values();
    }

    public function prepareService(Location $location, User $user, GrowthOpportunity $opportunity, string $notes = ''): BusinessAction
    {
        $this->authorizeManager($location, $user);
        $this->assertServiceEligible($location, $opportunity);
        $this->assertNoConflictingDecision($location, $opportunity);

        $snapshot = $this->opportunities->snapshot($location);
        $plan = $this->activePlan($location);

        if ($snapshot === null || $plan === null) {
            throw new ProfileOptimizationException('unavailable', 'I need a current Google profile review before preparing this service.');
        }

        $name = trim((string) $opportunity->offering);
        $existing = collect((array) data_get($snapshot->normalized, 'service_items', []));
        $already = $existing->contains(fn (mixed $item): bool => mb_strtolower($this->formatter->serviceName($item)) === mb_strtolower($name));

        if ($already) {
            throw new ProfileOptimizationException('already_listed', 'That service is already on the Google profile.');
        }

        $dedupeKey = hash('sha256', $location->getKey().'|update_service_list|'.$opportunity->getKey().'|'.$plan->getKey());
        $pending = $location->businessActions()->where('dedupe_key', $dedupeKey)->first();
        $regenerateStale = false;

        if ($pending instanceof BusinessAction) {
            if ($pending->status === 'needs_confirmation' && $pending->failure_code === 'stale_proposal') {
                $currentHash = $this->validator->currentValueHash($existing->values()->all());

                if (hash_equals((string) $pending->current_value_hash, $currentHash)) {
                    throw new ProfileOptimizationException('duplicate_action', 'This improvement is still out of date. Please prepare it again only when the evidence changes.');
                }

                // The managed profile changed since the stale proposal was
                // prepared, so regeneration against the fresh evidence is both
                // allowed and expected.
                $regenerateStale = true;
            } elseif (in_array($pending->status, ['declined', 'failed', 'needs_confirmation'], true)) {
                throw new ProfileOptimizationException('duplicate_action', 'This improvement was already reviewed. Please prepare it again only when the evidence changes.');
            } else {
                return $pending;
            }
        }

        $description = $this->drafter->draft($snapshot, $name, $notes);
        $primary = (string) data_get($snapshot->normalized, 'primary_category.name');
        $serviceTypeId = $this->serviceTypeIdFor($snapshot, $name);
        $newItem = $serviceTypeId === null
            ? ['freeFormServiceItem' => ['category' => $primary, 'label' => array_filter([
                'displayName' => $name,
                'description' => $description ?? '',
            ])]]
            : ['structuredServiceItem' => array_filter([
                'serviceTypeId' => $serviceTypeId,
                'description' => $description ?? '',
            ])];
        $proposed = ['serviceItems' => [...$existing->values()->all(), $newItem]];

        if ($regenerateStale && $pending instanceof BusinessAction) {
            $pending->forceFill([
                'current_value' => is_array($snapshot->normalized['service_items'] ?? null)
                    ? $snapshot->normalized['service_items']
                    : ['value' => $snapshot->normalized['service_items'] ?? []],
                'proposed_value' => $proposed,
                'current_value_hash' => $this->validator->currentValueHash($existing->values()->all()),
                'proposal_version' => (int) $pending->proposal_version + 1,
                'status' => 'awaiting_approval',
                'execution_status' => 'awaiting_approval',
                'approved_by' => null,
                'authorized_at' => null,
                'authorization_fingerprint' => null,
                'failure_code' => null,
                'failure_message' => null,
            ]);
            $this->validator->validate($pending);
            $pending->save();

            return $pending;
        }

        $action = $this->newAction(
            $location,
            $plan,
            $opportunity,
            'update_service_list',
            $proposed,
            $snapshot->normalized['service_items'] ?? [],
            $dedupeKey,
        );
        $this->validator->validate($action);
        $action->save();

        return $action;
    }

    private function newAction(
        Location $location,
        BusinessGrowthPlan $plan,
        GrowthOpportunity $opportunity,
        string $registryKey,
        array $proposed,
        mixed $current,
        string $dedupeKey,
    ): BusinessAction {
        $definition = $this->registry->get($registryKey);

        return new BusinessAction([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_growth_plan_id' => $plan->getKey(),
            'growth_opportunity_id' => $opportunity->getKey(),
            'source_opportunity_version' => $opportunity->snapshot_id,
            'source_evidence_fingerprint' => $opportunity->evidence_fingerprint,
            'registry_key' => $registryKey,
            'field_key' => (string) data_get($definition, 'execution_contract.field'),
            'proposal_version' => 1,
            'title' => $definition['title'],
            'purpose' => $opportunity->why_it_matters ?: $definition['purpose'],
            'current_value' => is_array($current) ? $current : ['value' => $current],
            'proposed_value' => $proposed,
            'current_value_hash' => $this->validator->currentValueHash($current),
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'priority' => 1,
            'risk_level' => $definition['risk_level'],
            'approval_requirement' => $definition['approval_requirement'],
            'allowed_operation' => $definition['allowed_operation'],
            'execution_contract' => $definition['execution_contract'],
            'required_facts' => $definition['required_facts'],
            'evidence' => [
                'opportunity' => $opportunity->opportunity_key,
                'offering' => $opportunity->offering,
                'keyword_cluster' => $opportunity->keyword_cluster,
                'generated_from' => 'growth_opportunity',
            ],
            'expected_result' => $definition['expected_result'],
            'completion_criteria' => $definition['completion_criteria'],
            'failure_handling' => $definition['failure_handling'],
            'dedupe_key' => $dedupeKey,
            'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
        ]);
    }

    private function assertServiceEligible(Location $location, GrowthOpportunity $opportunity): void
    {
        if ((int) $opportunity->location_id !== (int) $location->getKey()
            || (int) $opportunity->tenant_id !== (int) $location->tenant_id) {
            throw new ProfileOptimizationException('tenant_scope_error', 'This opportunity belongs to another location.');
        }

        if (! $location->isGoogleConnected() || blank($location->bundle_team_id)) {
            throw new ProfileOptimizationException('location_disconnected', 'The Google business is not connected.');
        }

        if (! in_array($opportunity->type, [
            GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
            GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
        ], true)) {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity is not a service improvement.');
        }

        if (data_get($opportunity->evidence, 'source') === 'category') {
            throw new ProfileOptimizationException('unsupported_opportunity', 'A business category is not added as a service.');
        }

        if (! $opportunity->isActive()) {
            throw new ProfileOptimizationException('superseded_opportunity', 'This opportunity was superseded by newer evidence.');
        }

        if ($opportunity->lifecycle_state !== 'confirmed') {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity is no longer eligible for preparation.');
        }

        $evidence = (array) $opportunity->evidence;
        $positiveEvidence = ($evidence['service_available'] ?? false) === true
            || ($evidence['decision'] ?? null) === GrowthOpportunityDecision::YES
            || ($evidence['decision'] ?? null) === GrowthOpportunityDecision::YES_BUSINESS_HOURS
            || ($evidence['decision'] ?? null) === GrowthOpportunityDecision::YES_247;

        if (! $positiveEvidence && $opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE) {
            throw new ProfileOptimizationException('service_unconfirmed', 'Greplio needs positive owner confirmation before preparing this service.');
        }

        if (blank($opportunity->offering)) {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity has no service to prepare.');
        }
    }

    private function assertNoConflictingDecision(Location $location, GrowthOpportunity $opportunity): void
    {
        $decision = GrowthOpportunityDecision::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'service')
            ->whereNull('superseded_at')
            ->whereRaw('LOWER(subject_key) = ?', [mb_strtolower((string) $opportunity->offering)])
            ->latest('decided_at')
            ->first();

        if ($decision !== null && $decision->declinesService()) {
            throw new ProfileOptimizationException('service_declined', 'The owner declined this service, so Greplio will not prepare it again.');
        }
    }

    private function activePlan(Location $location): ?BusinessGrowthPlan
    {
        return $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
    }

    /**
     * A verified Google service type for the business's own category stays a
     * structured identity instead of being written back as free-form text.
     */
    private function serviceTypeIdFor(ProfileSnapshot $snapshot, string $name): ?string
    {
        $types = (array) data_get($snapshot->normalized, 'primary_category.serviceTypes', []);
        foreach ($types as $type) {
            $display = trim((string) data_get($type, 'displayName', ''));
            if ($display !== '' && mb_strtolower($display) === mb_strtolower($name)) {
                $id = (string) data_get($type, 'serviceTypeId', '');

                return $id === '' ? null : $id;
            }
        }

        return null;
    }

    private function authorizeManager(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }
}
