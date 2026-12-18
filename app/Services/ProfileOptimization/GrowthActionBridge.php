<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\BusinessActionRegistry;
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
        return GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->whereNull('superseded_at')
            ->whereIn('lifecycle_state', ['detected', 'confirmed'])
            ->whereIn('type', [
                GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
                GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING,
                GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
                GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
            ])
            ->latest('generated_at')
            ->get();
    }

    public function prepareService(Location $location, User $user, GrowthOpportunity $opportunity, string $notes = ''): BusinessAction
    {
        $this->authorizeManager($location, $user);
        $this->assertServiceEligible($location, $opportunity);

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

        $description = $this->drafter->draft($snapshot, $name, $notes);
        $primary = (string) data_get($snapshot->normalized, 'primary_category.name');
        $newItem = ['freeFormServiceItem' => ['category' => $primary, 'label' => array_filter([
            'displayName' => $name,
            'description' => $description ?? '',
        ])]];
        $proposed = ['serviceItems' => [...$existing->values()->all(), $newItem]];

        return $this->store(
            $location,
            $plan,
            $opportunity,
            'update_service_list',
            $proposed,
            $snapshot->normalized['service_items'] ?? [],
        );
    }

    private function store(
        Location $location,
        BusinessGrowthPlan $plan,
        GrowthOpportunity $opportunity,
        string $registryKey,
        array $proposed,
        mixed $current,
    ): BusinessAction {
        $definition = $this->registry->get($registryKey);
        $action = new BusinessAction([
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
            'dedupe_key' => hash('sha256', $location->getKey().'|'.$registryKey.'|'.$opportunity->getKey().'|'.$plan->getKey()),
            'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
        ]);
        $this->validator->validate($action);
        $action->save();

        return $action;
    }

    private function assertServiceEligible(Location $location, GrowthOpportunity $opportunity): void
    {
        if (! $location->isGoogleConnected() || blank($location->bundle_team_id)) {
            throw new ProfileOptimizationException('location_disconnected', 'The Google business is not connected.');
        }

        if (! in_array($opportunity->type, [
            GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
            GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING,
            GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
        ], true)) {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity is not a service improvement.');
        }

        if (! in_array($opportunity->lifecycle_state, ['detected', 'confirmed'], true)) {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity is no longer eligible for preparation.');
        }

        if ($opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE
            && $opportunity->lifecycle_state !== 'confirmed') {
            throw new ProfileOptimizationException('service_unconfirmed', 'Greplio needs the owner to confirm this service before preparing it.');
        }

        if (blank($opportunity->offering)) {
            throw new ProfileOptimizationException('unsupported_opportunity', 'This opportunity has no service to prepare.');
        }
    }

    private function activePlan(Location $location): ?BusinessGrowthPlan
    {
        return $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
    }

    private function authorizeManager(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }
}
