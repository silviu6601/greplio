<?php

namespace App\Services\ProfileOptimization;

use App\Jobs\RunProfileOptimizationAudit;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\AiExecution;
use App\Models\AiKnowledgeVersion;
use App\Models\BusinessAction;
use App\Models\BusinessAiState;
use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessManagerEvent;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessActionValidator;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProfileOptimizationService
{
    public function __construct(
        private readonly GoogleProfileReadService $profiles,
        private readonly PublicBusinessObservationService $publicObservations,
        private readonly BusinessContextService $context,
        private readonly BusinessActionRegistry $actions,
        private readonly BusinessActionValidator $actionValidator,
        private readonly ProfileChangeValidator $changeValidator,
        private readonly PromptRegistryService $prompts,
        private readonly ProfileAnalysisEngine $analysisEngine,
        private readonly ComprehensiveProfileAuditService $comprehensiveAudit,
        private readonly BudgetGuard $budgets,
        private readonly BusinessRequestService $requests,
    ) {}

    public function requestAudit(Location $location, string $trigger = 'manual', bool $dispatch = true): ProfileAudit
    {
        if (! config('services.profile_optimization.enabled', true)) {
            throw new ProfileOptimizationException('disabled', 'Profile optimization is disabled.');
        }

        $state = $this->context->state($location);

        if (! $location->isGoogleConnected()) {
            throw new ProfileOptimizationException('location_disconnected', 'The Google business is not connected.');
        }

        if ($state->isPaused()) {
            throw new ProfileOptimizationException('location_paused', 'The Business AI Manager is paused.');
        }

        return Cache::lock('profile-audit-request:'.$location->getKey(), 10)->block(5, function () use ($location, $state, $dispatch): ProfileAudit {
            $existing = $location->profileAudits()->whereIn('status', ['queued', 'running'])->latest()->first();

            if ($existing instanceof ProfileAudit) {
                return $existing;
            }

            $audit = $location->profileAudits()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'status' => 'queued',
            ]);
            $state->forceFill([
                'profile_audit_status' => 'queued',
                'next_profile_audit_at' => $state->next_profile_audit_at ?? now(),
            ])->save();

            if ($dispatch && config('queue.default') !== 'sync') {
                RunProfileOptimizationAudit::dispatch($audit->getKey())->onQueue('ai');
            }

            return $audit;
        });
    }

    public function run(ProfileAudit $audit): ProfileAudit
    {
        $location = $audit->location;
        $state = $this->context->state($location);

        if (! $location->isGoogleConnected() || $state->isPaused()) {
            return $audit->forceFill([
                'status' => 'cancelled',
                'error_code' => $location->isGoogleConnected() ? 'location_paused' : 'location_disconnected',
                'error_message' => 'Profile optimization stopped because the location is not active.',
                'finished_at' => now(),
            ]);
        }

        $lock = Cache::lock('profile-audit:'.$location->getKey(), 300);

        if (! $lock->get()) {
            throw new ProfileOptimizationException('overlapping_audit', 'A profile review is already running.');
        }

        $reservation = null;

        try {
            $audit->forceFill(['status' => 'running', 'started_at' => now()])->save();
            $state->forceFill(['profile_audit_status' => 'running'])->save();
            $authorized = $this->profiles->freshSnapshot($location);

            if ($authorized->status === 'failed') {
                throw new ProfileOptimizationException('profile_read_failed', 'The authorized Google profile could not be read.');
            }

            $public = $this->publicObservations->observe($location, $authorized);
            $facts = [...$this->context->snapshot($location), ...$this->ownerServiceFacts($location)];
            $comprehensive = $this->comprehensiveAudit->connected($authorized, $facts, $public);
            $compactAudit = $this->compactComprehensiveAudit($comprehensive);
            $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
            $prompt = $this->prompts->activeFor($feature, 'profile_optimization_audit');

            if ($prompt === null) {
                throw new ProfileOptimizationException('prompt_missing', 'The profile optimization prompt is not active.');
            }

            $knowledge = $feature->activeKnowledgeVersion();
            $context = new ProfileAnalysisContext(
                mode: ProfileAnalysisContext::CONNECTED,
                businessName: (string) data_get($authorized->normalized, 'business_name'),
                authorizedProfile: $this->authorizedProfileForAi($authorized),
                publicObservation: $public->identity_match_status === 'matched' ? $public->normalized : null,
                facts: $facts,
                capabilityMatrix: $authorized->capability_matrix,
                actionRegistry: $this->profileActions(),
                approvedKnowledge: $knowledge?->content ?? [],
                operation: 'profile_optimization_audit',
                promptKey: 'profile_optimization_audit',
                projectedInputTokens: (int) config('services.profile_optimization.audit_projected_input_tokens', 7000),
                maxOutputTokens: (int) config('services.profile_optimization.audit_max_output_tokens', 6000),
                operationCostCap: (float) config('services.profile_optimization.audit_cost_limit_usd', 0.10),
                allowedFields: ProfileAnalysisContext::connectedAllowedFields(),
                sourceEvidenceKeys: ProfileAnalysisContext::connectedEvidenceKeys(),
                comprehensiveAudit: $compactAudit,
                previousDecisions: $this->previousDecisions($location),
            );

            try {
                $analysis = $this->analysisEngine->analyze($feature, $prompt, $knowledge, $context);
            } catch (ProfileOptimizationException $exception) {
                $reservation = $exception->reservation;

                // A blocked AI step reserves nothing; the rule-based audit still completes.
                if (! $reservation instanceof AiCostReservation && $exception->category !== 'processor_not_eligible') {
                    throw $exception;
                }

                $comparison = $this->analysisEngine->compare($context);
                $fallback = $this->deterministicOutput($authorized, $public, $facts, $comparison, $comprehensive);
                $fallbackResult = new AiProviderResult(
                    provider: 'deterministic',
                    model: 'rule_based_profile_audit',
                    protocol: 'internal',
                    content: '{}',
                    structured: $fallback,
                    inputTokens: 0,
                    outputTokens: 0,
                    durationMs: 0,
                    estimatedCost: 0,
                );
                $this->persist(
                    $audit,
                    $authorized,
                    $public,
                    $feature,
                    $prompt,
                    $knowledge,
                    $fallbackResult,
                    $reservation,
                    $comparison,
                    $fallback,
                    $comprehensive,
                );
                $audit->forceFill([
                    'status' => 'completed_partial',
                    'estimated_cost_usd' => $reservation?->estimated_cost_usd ?? 0,
                    'cost_basis' => $reservation?->cost_basis ?? 'unavailable',
                    'limitations' => $fallback['limitations'],
                ])->save();
                $this->recordExecution(
                    $audit,
                    $feature,
                    $prompt,
                    $knowledge,
                    null,
                    $reservation,
                    'failed',
                    $exception,
                );
                $this->recordDeterministicFallback($audit, $feature, $prompt, $knowledge);

                return $audit->refresh();
            }

            $output = $this->mergeOpportunities($analysis->output, $comprehensive['opportunities']);
            $this->validateConnectedActions($location, $output);
            $this->persist(
                $audit,
                $authorized,
                $public,
                $feature,
                $prompt,
                $knowledge,
                $analysis->providerResult,
                $analysis->reservation,
                $analysis->comparison,
                $output,
                $comprehensive,
            );
            $this->budgets->recordResearch($feature, $analysis->providerResult->estimatedCost);
            $this->recordExecution($audit, $feature, $prompt, $knowledge, $analysis->providerResult, $analysis->reservation, 'success');

            return $audit->refresh();
        } catch (Throwable $exception) {
            if ($reservation instanceof AiCostReservation && $reservation->status === 'reserved') {
                $this->budgets->settleFailure($reservation, $exception);
            }

            $audit->forceFill([
                'status' => 'failed',
                'error_code' => $exception instanceof ProfileOptimizationException
                    ? $exception->category
                    : ($exception instanceof AiBrainException ? $exception->category : 'unknown_error'),
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'ai_cost_reservation_id' => $reservation?->getKey(),
                'cost_basis' => $reservation?->cost_basis,
                'finished_at' => now(),
            ])->save();
            $state->forceFill([
                'profile_audit_status' => 'failed',
                'next_profile_audit_at' => now()->addDay(),
            ])->save();
            $this->recordExecution(
                $audit,
                AiBrainFeature::query()->where('key', 'profile_optimisation')->first(),
                null,
                null,
                null,
                $reservation,
                'failed',
                $exception,
            );

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /** @return array<int, array<string, mixed>> the owner's service answers, from the shared business context */
    private function ownerServiceFacts(Location $location): array
    {
        $services = app(BusinessIntelligenceContext::class)->build($location)['services'];

        return collect(['owner_confirmed_services' => $services['owner_confirmed'], 'owner_declined_services' => $services['owner_declined'], 'website_supported_services' => $services['website_supported']])
            ->filter()->map(fn (array $value, string $key): array => ['key' => $key, 'category' => 'derived', 'value' => $value, 'source_type' => 'derived', 'verification_status' => 'derived'])
            ->values()->all();
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function validateConnectedActions(Location $location, array $output): void
    {
        foreach ((array) ($output['findings'] ?? []) as $finding) {
            $actionKey = $finding['action_key'] ?? null;

            if ($actionKey === null) {
                continue;
            }

            $this->actionValidator->validateAssessmentAction(
                $location,
                (string) $actionKey,
                array_values((array) ($finding['evidence_keys'] ?? [])),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $comprehensive
     */
    private function persist(
        ProfileAudit $audit,
        ProfileSnapshot $authorized,
        ProfileSnapshot $public,
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        ?AiKnowledgeVersion $knowledge,
        AiProviderResult $result,
        ?AiCostReservation $reservation,
        array $comparison,
        array $output,
        array $comprehensive,
    ): void {
        DB::transaction(function () use ($audit, $authorized, $public, $prompt, $knowledge, $result, $reservation, $comparison, $output, $comprehensive): void {
            $location = Location::query()->whereKey($audit->location_id)->lockForUpdate()->firstOrFail();
            $state = BusinessAiState::query()->where('location_id', $location->getKey())->lockForUpdate()->firstOrFail();

            if (! $location->isGoogleConnected() || $state->isPaused()) {
                throw new ProfileOptimizationException(
                    $location->isGoogleConnected() ? 'location_paused' : 'location_disconnected',
                    'The location changed state before the profile audit could be saved.',
                );
            }

            $audit->forceFill([
                'authorized_snapshot_id' => $authorized->getKey(),
                'public_snapshot_id' => $public->getKey(),
                'status' => 'completed',
                'summary' => $output['summary'],
                'findings' => $output['findings'],
                'capability_matrix' => $authorized->capability_matrix,
                'registry_version' => $comprehensive['registry_version'] ?? null,
                'coverage_summary' => $comprehensive['coverage_summary'] ?? null,
                'service_inventory' => $comprehensive['service_inventory'] ?? null,
                'profile_field_matrix' => $comprehensive['profile_field_matrix'] ?? null,
                'coverage_ledger' => $comprehensive['coverage_ledger'] ?? null,
                'section_analysis' => $comprehensive['section_analysis'] ?? null,
                'semantic_opportunities' => collect($output['findings'])
                    ->filter(fn (array $finding): bool => filled($finding['capability_id'] ?? null)
                        || filled($finding['confidence'] ?? null)
                        || filled($finding['impact_category'] ?? null))
                    ->values()
                    ->all(),
                'service_opportunities' => $comprehensive['service_opportunities'] ?? null,
                'attribute_opportunities' => $comprehensive['attribute_opportunities'] ?? null,
                'evidence_graph' => $comprehensive['evidence_graph'] ?? null,
                'website_evidence' => $comprehensive['website_evidence'] ?? null,
                'limitations' => $output['limitations'] ?? [],
                'ai_cost_reservation_id' => $reservation?->getKey(),
                'prompt_version' => $prompt->version,
                'knowledge_version' => $knowledge?->version,
                'estimated_cost_usd' => $result->estimatedCost,
                'provider_confirmed_cost_usd' => null,
                'cost_basis' => $reservation?->cost_basis,
                'finished_at' => now(),
                'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
            ])->save();

            $assessment = BusinessAssessment::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'trigger' => 'profile_optimization',
                'dedupe_key' => 'profile-audit:'.$audit->uuid,
                'status' => 'completed',
                'provider' => $result->provider,
                'model' => $result->model,
                'ai_brain_prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'ai_knowledge_version_id' => $knowledge?->getKey(),
                'knowledge_version' => $knowledge?->version,
                'ai_cost_reservation_id' => $reservation?->getKey(),
                'source_snapshot' => $comparison,
                'findings' => $output,
                'opportunities' => collect($output['findings'])->where('status', 'improvement_identified')->values()->all(),
                'summary' => $output['summary'],
                'estimated_cost_usd' => $result->estimatedCost,
                'cost_basis' => $reservation?->cost_basis,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'started_at' => $audit->started_at,
                'finished_at' => now(),
                'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
            ]);
            $audit->forceFill(['ai_execution_id' => null])->save();
            $version = (int) $location->businessGrowthPlans()->max('version') + 1;
            $location->businessGrowthPlans()->where('status', 'active')->update([
                'status' => 'superseded',
                'superseded_at' => now(),
            ]);
            $actionFindings = collect($output['findings'])->filter(fn (array $finding): bool => filled($finding['action_key'] ?? null));
            $plan = BusinessGrowthPlan::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'business_assessment_id' => $assessment->getKey(),
                'version' => $version,
                'status' => 'active',
                'summary' => $output['summary'],
                'business_understanding' => ['summary' => $output['summary']],
                'working_signals' => collect($output['findings'])->where('status', 'already_optimized')->pluck('field')->values()->all(),
                'attention_items' => collect($output['findings'])->where('status', 'needs_confirmation')->values()->all(),
                'opportunities' => $actionFindings->values()->all(),
                'next_action' => $actionFindings->first(),
                'evidence' => $comparison,
                'needs_customer_input' => $actionFindings->contains(fn (array $finding): bool => (bool) ($finding['requires_customer_input'] ?? false)),
                'activated_at' => now(),
                'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
            ]);
            $createdActions = [];

            foreach ($actionFindings->values() as $actionIndex => $finding) {
                $definition = $this->actions->get((string) $finding['action_key']);
                $currentValue = $finding['current_value'] ?? $this->currentFieldValue($authorized, (string) $finding['field']);

                if ($definition['allowed_operation'] === 'request_information'
                    && $definition['key'] === 'confirm_attribute') {
                    $currentValue = [
                        'attribute_id' => data_get($finding, 'metadata.attribute_id'),
                        'question' => $finding['question'] ?? null,
                    ];
                }

                $action = BusinessAction::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->getKey(),
                    'business_growth_plan_id' => $plan->getKey(),
                    'registry_key' => $definition['key'],
                    'field_key' => $finding['field'],
                    'title' => $definition['title'],
                    'purpose' => (string) $finding['why_it_matters'],
                    'current_value' => is_array($currentValue) ? $currentValue : ['value' => $currentValue],
                    'proposed_value' => is_array($finding['proposed_value'] ?? null) ? $finding['proposed_value'] : null,
                    'status' => $definition['allowed_operation'] === 'profile_update' ? 'awaiting_approval' : 'awaiting_customer',
                    'execution_status' => $definition['allowed_operation'] === 'profile_update' ? 'awaiting_approval' : null,
                    'current_value_hash' => $finding['current_value_hash'] ?? (
                        $definition['allowed_operation'] === 'profile_update'
                            ? $this->changeValidator->currentValueHash($currentValue)
                            : null
                    ),
                    'priority' => $actionIndex + 1,
                    'risk_level' => $definition['risk_level'],
                    'approval_requirement' => $definition['approval_requirement'],
                    'allowed_operation' => $definition['allowed_operation'],
                    'execution_contract' => $definition['execution_contract'] ?? null,
                    'required_facts' => $definition['required_facts'],
                    'evidence' => $finding['evidence_keys'],
                    'expected_result' => $definition['expected_result'],
                    'completion_criteria' => $definition['completion_criteria'],
                    'failure_handling' => $definition['failure_handling'],
                    'dedupe_key' => hash('sha256', $location->getKey().'|'.$definition['key'].'|'.$plan->getKey()),
                    'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
                ]);
                $createdActions[] = ['action' => $action, 'finding' => $finding];
            }

            if (count($createdActions) === 1) {
                $created = $createdActions[0];
                $this->createAuthorizationRequest($location, $plan, $created['action'], $created['finding']);
            } elseif (count($createdActions) > 1) {
                $this->createAdaptiveAuthorizationRequest($location, $plan, $createdActions, (string) $output['summary']);
            }

            $state->forceFill([
                'profile_audit_status' => 'completed',
                'last_profile_audit_at' => now(),
                'next_profile_audit_at' => now()->addDays(max(1, (int) config('services.profile_optimization.audit_frequency_days', 7))),
            ])->save();
            BusinessManagerEvent::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'event' => 'profile_audit_completed',
                'subject_type' => $audit->getMorphClass(),
                'subject_id' => $audit->getKey(),
                'data' => ['plan_id' => $plan->getKey(), 'plan_version' => $version],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function createAuthorizationRequest(Location $location, BusinessGrowthPlan $plan, BusinessAction $action, array $finding): bool
    {
        if ($action->allowed_operation === 'profile_update') {
            $request = $this->requests->create(
                $location,
                'profile_change_approval',
                'I found one profile change that needs your approval.',
                [
                    'fields' => ['decision', 'comment'],
                    'input_type' => 'profile_change_approval',
                    'question' => 'Approve this exact Google Business Profile change?',
                    'details' => $finding['why_it_matters'],
                    'current_display' => $this->displayValue($action->registry_key, $action->current_value),
                    'proposed_display' => $this->displayValue($action->registry_key, $action->proposed_value),
                    'action_uuid' => $action->uuid,
                ],
                $plan,
                $action,
                riskLevel: $action->risk_level,
            );
            $action->forceFill(['authorization_request_id' => $request->getKey()])->save();

            return true;
        }

        $fields = match ($action->registry_key) {
            'confirm_primary_category' => ['primary_category'],
            'confirm_services' => ['services'],
            'confirm_attribute' => ['decision', 'comment'],
            'confirm_opening_hours' => ['opening_hours'],
            'confirm_business_description' => ['business_description'],
            'confirm_primary_phone' => ['primary_phone'],
            'confirm_website' => ['website'],
            'upload_business_photo' => ['media'],
            default => [],
        };

        if ($fields !== []) {
            $requestedInformation = [
                'fields' => $fields,
                'input_type' => match ($action->registry_key) {
                    'confirm_opening_hours' => 'hours_confirmation',
                    'confirm_attribute' => 'yes_no_not_sure',
                    'confirm_services' => 'yes_no_not_sure',
                    default => 'text',
                },
                'question' => $finding['question'] ?? match ($action->registry_key) {
                    'confirm_attribute' => 'Is this profile attribute accurate for your business?',
                    'confirm_services' => 'Do these services accurately describe what you currently offer?',
                    default => null,
                },
                'details' => $finding['why_it_matters'] ?? null,
                'proposed_display' => $this->displayValue($action->registry_key, $finding['proposed_value'] ?? null),
            ];

            if ($action->registry_key === 'confirm_opening_hours') {
                $requestedInformation['fields'] = ['decision', 'opening_hours'];
                $requestedInformation['current_display'] = $this->displayHours($action->current_value);
                $requestedInformation['question'] = 'Are these your regular opening hours?';
            }

            $request = $this->requests->create(
                $location,
                'profile_information_confirmation',
                'I need one detail to complete the profile review.',
                $requestedInformation,
                $plan,
                $action,
                riskLevel: $action->risk_level,
            );
            $action->forceFill(['authorization_request_id' => $request->getKey()])->save();

            return true;
        }

        return false;
    }

    /**
     * @param  array<int, array{action: BusinessAction, finding: array<string, mixed>}>  $createdActions
     */
    private function createAdaptiveAuthorizationRequest(
        Location $location,
        BusinessGrowthPlan $plan,
        array $createdActions,
        string $auditSummary,
    ): void {
        $items = [];
        $riskLevel = 'low';

        foreach ($createdActions as $created) {
            $action = $created['action'];
            $finding = $created['finding'];
            $isProfileChange = $action->allowed_operation === 'profile_update';
            $options = match ($action->registry_key) {
                'confirm_attribute', 'confirm_services' => ['yes', 'no', 'not_sure', 'defer'],
                'confirm_opening_hours' => ['confirm', 'correct', 'defer'],
                'upload_business_photo' => ['yes', 'not_sure', 'defer'],
                default => $isProfileChange
                    ? ['approve', 'request_changes', 'defer']
                    : ['yes', 'no', 'not_sure', 'defer'],
            };
            $riskLevel = match (true) {
                $riskLevel === 'high', $action->risk_level === 'high' => 'high',
                $riskLevel === 'medium', $action->risk_level === 'medium' => 'medium',
                default => 'low',
            };
            $fact = $this->adaptiveFactDefinition($action, $finding);
            $items[] = [
                'id' => 'action:'.$action->getKey().':v'.max(1, (int) $action->proposal_version),
                'kind' => $isProfileChange ? 'profile_change' : 'fact_confirmation',
                'action_id' => $action->getKey(),
                'field' => $action->field_key,
                'title' => $action->title,
                'question' => $fact['question'] ?? 'What would you like me to do?',
                'details' => $action->purpose,
                'current_display' => $this->displayValue($action->registry_key, $action->current_value),
                'proposed_display' => $this->displayValue($action->registry_key, $action->proposed_value),
                'options' => $options,
                'risk_level' => $action->risk_level,
                'evidence_keys' => array_values((array) $action->evidence),
                ...$fact,
            ];
        }

        $request = $this->requests->create(
            $location,
            'adaptive_profile_review',
            'I prepared profile improvements for your review.',
            [
                'input_type' => 'adaptive_review',
                'version' => 1,
                'details' => $auditSummary,
                'items' => $items,
            ],
            $plan,
            riskLevel: $riskLevel,
        );

        BusinessAction::query()
            ->whereIn('id', collect($items)->pluck('action_id')->all())
            ->update(['authorization_request_id' => $request->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $finding
     * @return array{question: string, fact_key?: string, yes_value?: array<string, mixed>, no_value?: array<string, mixed>}
     */
    private function adaptiveFactDefinition(BusinessAction $action, array $finding): array
    {
        if ($action->allowed_operation === 'profile_update') {
            return ['question' => 'Approve this exact profile change?'];
        }

        return match ($action->registry_key) {
            'confirm_attribute' => [
                'question' => (string) ($finding['question'] ?? 'Is this profile attribute accurate for your business?'),
                'fact_key' => 'attribute:'.(string) data_get($action->current_value, 'attribute_id'),
                'yes_value' => ['confirmed_state' => true],
                'no_value' => ['confirmed_state' => false],
                'input_type' => data_get($finding, 'metadata.value_type', 'boolean'),
                'allowed_values' => data_get($finding, 'metadata.options', []),
            ],
            'confirm_services' => [
                'question' => 'Do you currently offer these services?',
                'fact_key' => 'services',
                'yes_value' => ['value' => $action->proposed_value],
                'no_value' => ['provided' => false],
                'input_type' => 'services',
            ],
            'confirm_opening_hours' => [
                'question' => 'Are these your regular opening hours?',
                'fact_key' => 'opening_hours',
                'yes_value' => ['value' => $action->current_value],
                'input_type' => 'hours',
            ],
            'confirm_primary_category' => [
                'question' => 'Is this the main category for your business?',
                'fact_key' => 'primary_category',
                'yes_value' => ['value' => $action->proposed_value],
                'no_value' => ['provided' => false],
                'input_type' => 'category',
            ],
            'confirm_business_description' => [
                'question' => 'Is this description accurate for your business?',
                'fact_key' => 'business_description',
                'yes_value' => ['value' => $action->proposed_value],
                'input_type' => 'description',
            ],
            'confirm_primary_phone' => [
                'question' => 'Is this the best public phone number for this location?',
                'fact_key' => 'primary_phone',
                'yes_value' => ['value' => $action->proposed_value],
                'no_value' => ['provided' => false],
                'input_type' => 'phone',
            ],
            'confirm_website' => [
                'question' => 'Is this the correct website for this location?',
                'fact_key' => 'website',
                'yes_value' => ['value' => $action->proposed_value],
                'no_value' => ['provided' => false],
                'input_type' => 'url',
            ],
            'upload_business_photo' => [
                'question' => 'Could you send me a real photo of your business that you are authorized to use?',
                'fact_key' => 'media',
                'yes_value' => ['provided' => true],
                'no_value' => ['provided' => false],
                'input_type' => 'media',
            ],
            default => ['question' => 'Can you confirm this detail?'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function profileActions(): array
    {
        return collect($this->actions->all())
            ->filter(fn (array $definition): bool => in_array($definition['allowed_operation'], ['profile_update', 'request_information'], true))
            ->all();
    }

    private function currentFieldValue(ProfileSnapshot $snapshot, string $field): mixed
    {
        return match ($field) {
            'business_description' => data_get($snapshot->normalized, 'description'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'service_list' => data_get($snapshot->normalized, 'service_items'),
            'attributes' => data_get($snapshot->normalized, 'current_attributes'),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours'),
            'website' => data_get($snapshot->normalized, 'website'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            default => null,
        };
    }

    private function displayValue(string $actionKey, mixed $value): string
    {
        $area = collect(ProfileOpportunityService::AREAS)->search(fn (array $area): bool => $area['action'] === str_replace('confirm_', 'update_', $actionKey))
            ?: match ($actionKey) {
                'confirm_services' => 'services',
                'confirm_opening_hours' => 'regular_hours',
                'confirm_business_description' => 'description',
                default => 'other',
            };
        $lines = app(ProfileValueFormatter::class)->lines($area, $value);

        return $lines === [] ? 'Not currently set' : implode("\n", $lines);
    }

    private function displayHours(mixed $value): string
    {
        $periods = (array) data_get($value, 'periods', data_get($value, 'value.periods', []));

        if ($periods === []) {
            return 'No regular hours are currently set';
        }

        return collect($periods)->map(function (array $period): string {
            $day = ucfirst(mb_strtolower((string) ($period['openDay'] ?? 'Day')));
            $open = data_get($period, 'openTime.hours', $period['openTime'] ?? null);
            $close = data_get($period, 'closeTime.hours', $period['closeTime'] ?? null);

            return "{$day}: {$open}–{$close}";
        })->implode("\n");
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizedProfileForAi(ProfileSnapshot $snapshot): array
    {
        $availableAttributes = collect((array) data_get($snapshot->normalized, 'available_attributes', []));

        return [
            'business_name' => data_get($snapshot->normalized, 'business_name'),
            'description' => data_get($snapshot->normalized, 'description'),
            'website' => data_get($snapshot->normalized, 'website'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            'address' => data_get($snapshot->normalized, 'address'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'secondary_categories' => data_get($snapshot->normalized, 'secondary_categories'),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours'),
            'special_hours' => data_get($snapshot->normalized, 'special_hours'),
            'service_items' => data_get($snapshot->normalized, 'service_items'),
            'media_count' => data_get($snapshot->normalized, 'media_count'),
            'media_categories' => collect((array) data_get($snapshot->normalized, 'media_items', []))
                ->pluck('locationAssociation.category')
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'food_menu_count' => count((array) data_get($snapshot->normalized, 'food_menus', [])),
            'current_attributes' => data_get($snapshot->normalized, 'current_attributes'),
            'available_attribute_count' => $availableAttributes->count(),
            'available_attribute_groups' => $availableAttributes
                ->pluck('groupDisplayName')
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'available_attribute_names' => $availableAttributes
                ->pluck('parent')
                ->filter()
                ->values()
                ->all(),
            'category_validation' => data_get($snapshot->normalized, 'category_validation'),
            'search_keyword_sample' => collect((array) data_get($snapshot->normalized, 'search_keywords', []))->take(20)->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function previousDecisions(Location $location): array
    {
        return $location->businessActions()
            ->whereNotIn('status', ['awaiting_approval', 'awaiting_customer', 'needs_confirmation'])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (BusinessAction $action): array => [
                'action_key' => $action->registry_key,
                'field' => $action->field_key,
                'status' => $action->status,
                'execution_status' => $action->execution_status,
                'updated_at' => $action->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Keep the AI request focused on decisions while the full ledger remains
     * inspectable in the audit record.
     *
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    private function compactComprehensiveAudit(array $comprehensive): array
    {
        $coverage = collect((array) ($comprehensive['coverage_ledger'] ?? []))
            ->filter(fn (array $row): bool => ! in_array($row['evaluation'] ?? null, ['already_appropriate', 'no_meaningful_action_required'], true)
                || ! in_array($row['capability_state'] ?? null, ['supported'], true))
            ->map(fn (array $row): array => [
                'capability_id' => $row['capability_id'] ?? null,
                'section' => $row['section'] ?? null,
                'observed_state' => $row['observed_state'] ?? null,
                'capability_state' => $row['capability_state'] ?? null,
                'evaluation' => $row['evaluation'] ?? null,
                'reason' => $row['reason'] ?? null,
            ])
            ->values()
            ->all();
        $website = (array) ($comprehensive['website_evidence'] ?? []);
        $website['pages'] = collect((array) ($website['pages'] ?? []))
            ->take(4)
            ->map(fn (array $page): array => [
                'url' => $page['url'] ?? null,
                'title' => $page['title'] ?? null,
                'headings' => $page['headings'] ?? [],
                'text' => mb_substr((string) ($page['text'] ?? ''), 0, 1800),
                'evidence_key' => $page['evidence_key'] ?? null,
                'observed_at' => $page['observed_at'] ?? null,
            ])
            ->all();

        return [
            'registry_version' => $comprehensive['registry_version'] ?? null,
            'coverage_summary' => $comprehensive['coverage_summary'] ?? [],
            'section_analysis' => $comprehensive['section_analysis'] ?? [],
            'coverage_ledger' => $coverage,
            'coverage_exceptions' => $coverage,
            'deterministic_opportunities' => $comprehensive['opportunities'] ?? [],
            'service_opportunities' => $comprehensive['service_opportunities'] ?? [],
            'service_inventory' => $comprehensive['service_inventory'] ?? [],
            'field_capability_matrix' => $comprehensive['profile_field_matrix'] ?? [],
            'attribute_opportunities' => $comprehensive['attribute_opportunities'] ?? [],
            'evidence_graph' => $this->compactEvidenceGraph((array) ($comprehensive['evidence_graph'] ?? [])),
            'website_evidence' => $website,
            'limitations' => $comprehensive['limitations'] ?? [],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $graph
     * @return array<string, array<string, mixed>>
     */
    private function compactEvidenceGraph(array $graph): array
    {
        return collect($graph)
            ->map(function (array $item): array {
                $key = (string) ($item['evidence_key'] ?? '');
                $value = $item['value'] ?? null;

                if ($key === 'authorized_profile.available_attributes') {
                    $value = ['definition_count' => is_array($value) ? count($value) : 0];
                } elseif ($key === 'authorized_profile.media_items' && is_array($value)) {
                    $value = collect($value)
                        ->groupBy(fn (array $media): string => (string) data_get($media, 'locationAssociation.category', 'UNSPECIFIED'))
                        ->map->count()
                        ->all();
                } elseif (! str_starts_with($key, 'website.') && ! str_starts_with($key, 'business_fact.')) {
                    if (is_array($value)) {
                        $value = mb_substr(json_encode($value, JSON_THROW_ON_ERROR), 0, 700);
                    } elseif (is_string($value)) {
                        $value = mb_substr($value, 0, 500);
                    }
                }

                return [
                    'evidence_id' => $item['evidence_id'] ?? null,
                    'evidence_key' => $key,
                    'state' => $item['state'] ?? 'unknown',
                    'value' => $value,
                    'source_class' => $item['source_class'] ?? null,
                ];
            })
            ->all();
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<string, mixed>
     */
    private function mergeOpportunities(array $output, array $opportunities): array
    {
        $findings = collect((array) ($output['findings'] ?? []));

        foreach ($opportunities as $opportunity) {
            $duplicate = $findings->contains(fn (array $finding): bool => ($finding['field'] ?? null) === ($opportunity['field'] ?? null)
                && ($finding['action_key'] ?? null) === ($opportunity['action_key'] ?? null));

            if (! $duplicate) {
                $findings->push($opportunity);
            }
        }

        $output['findings'] = $findings->values()->all();
        $output['no_action'] = $findings->every(fn (array $finding): bool => blank($finding['action_key'] ?? null));

        return $output;
    }

    /**
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $comparison
     * @return array<string, mixed>
     */
    private function deterministicOutput(
        ProfileSnapshot $authorized,
        ProfileSnapshot $public,
        array $facts,
        array $comparison,
        array $comprehensive,
    ): array {
        $facts = collect($facts)->keyBy('key');
        $findings = [];
        $description = data_get($authorized->normalized, 'description');
        $descriptionFact = $facts->get('business_description');
        $descriptionValue = (string) data_get($descriptionFact, 'value.text', '');

        if (blank($description) && $descriptionValue !== '') {
            $findings[] = [
                'field' => 'business_description',
                'status' => 'improvement_identified',
                'current_value' => null,
                'proposed_value' => ['text' => $descriptionValue],
                'why_it_matters' => 'Your Google profile has no description, and you already confirmed factual wording I can use.',
                'evidence_keys' => ['business_description', 'primary_category'],
                'action_key' => 'update_profile_description',
                'risk_level' => 'medium',
                'requires_customer_input' => true,
            ];
        }

        $findings[] = [
            'field' => 'primary_category',
            'status' => 'already_optimized',
            'current_value' => data_get($authorized->normalized, 'primary_category'),
            'proposed_value' => data_get($authorized->normalized, 'primary_category'),
            'why_it_matters' => 'The primary category matches the customer-confirmed core business category.',
            'evidence_keys' => ['primary_category'],
            'action_key' => null,
            'risk_level' => 'low',
            'requires_customer_input' => false,
        ];

        if ($facts->has('opening_hours')) {
            $findings[] = [
                'field' => 'regular_hours',
                'status' => 'needs_confirmation',
                'current_value' => data_get($authorized->normalized, 'regular_hours'),
                'proposed_value' => null,
                'why_it_matters' => 'I need to confirm how Google is displaying your regular hours before preparing any change.',
                'evidence_keys' => ['opening_hours', 'deterministic_comparison.authorized.regular_hours'],
                'action_key' => 'confirm_opening_hours',
                'risk_level' => 'medium',
                'requires_customer_input' => true,
            ];
        }

        foreach ([
            'primary_phone' => ['confirm_primary_phone', 'The profile has no primary phone. I need the exact public number before any change.'],
            'website' => ['confirm_website', 'The profile has no website. I need the exact official URL before any change.'],
        ] as $field => [$actionKey, $reason]) {
            if (blank(data_get($authorized->normalized, $field))) {
                $findings[] = [
                    'field' => $field,
                    'status' => 'needs_confirmation',
                    'current_value' => null,
                    'proposed_value' => null,
                    'why_it_matters' => $reason,
                    'evidence_keys' => [$field],
                    'action_key' => $actionKey,
                    'risk_level' => 'high',
                    'requires_customer_input' => true,
                ];
            }
        }

        if ($public->identity_match_status !== 'matched') {
            $findings[] = [
                'field' => 'public_profile',
                'status' => 'unsupported',
                'current_value' => null,
                'proposed_value' => null,
                'why_it_matters' => 'I could not independently match a public Google result, so I am not treating public information as verified.',
                'evidence_keys' => [],
                'action_key' => null,
                'risk_level' => 'low',
                'requires_customer_input' => false,
            ];
        }

        $output = $this->mergeOpportunities([
            'summary' => '',
            'findings' => $findings,
            'limitations' => [
                'I kept uncertain fields unchanged while the detailed recommendation check was unavailable.',
                ...collect((array) ($comparison['conflicts'] ?? []))
                    ->map(fn (array $conflict): string => "{$conflict['field']}: authorized and public values differ and require review.")
                    ->values()
                    ->all(),
            ],
            'no_action' => true,
        ], (array) ($comprehensive['opportunities'] ?? []));
        $hasActions = collect($output['findings'])->contains(fn (array $finding): bool => filled($finding['action_key'] ?? null));
        $output['summary'] = $hasActions
            ? 'I reviewed your authorized Google profile and prepared only changes supported by confirmed business information. I kept uncertain fields unchanged.'
            : 'I reviewed your authorized Google profile. The available information is internally consistent, so I am not proposing a change.';
        $output['no_action'] = ! $hasActions;

        return $output;
    }

    private function recordDeterministicFallback(
        ProfileAudit $audit,
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        ?AiKnowledgeVersion $knowledge,
    ): void {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $knowledge?->getKey(),
            'operation' => 'profile_optimization_deterministic_fallback',
            'provider' => 'deterministic',
            'model' => 'rule_based_profile_audit',
            'status' => 'success',
            'input_summary' => ['audit_uuid' => $audit->uuid],
            'output_summary' => ['summary' => $audit->summary],
            'estimated_cost' => 0,
            'cost_basis' => 'no_charge',
            'duration_ms' => 0,
        ]);
    }

    private function recordExecution(
        ProfileAudit $audit,
        ?AiBrainFeature $feature,
        ?AiBrainPrompt $prompt,
        ?AiKnowledgeVersion $knowledge,
        ?AiProviderResult $result,
        ?AiCostReservation $reservation,
        string $status,
        ?Throwable $exception = null,
    ): void {
        $execution = AiExecution::query()->create([
            'ai_brain_feature_id' => $feature?->getKey(),
            'ai_brain_prompt_id' => $prompt?->getKey(),
            'ai_knowledge_version_id' => $knowledge?->getKey(),
            'ai_cost_reservation_id' => $reservation?->getKey(),
            'operation' => 'profile_optimization_audit',
            'provider' => $result?->provider ?? app(AiTaskResolver::class)->route('profile_optimization_audit')->provider,
            'model' => $result?->model ?? (string) app(AiTaskResolver::class)->route('profile_optimization_audit')->model,
            'status' => $status,
            'input_summary' => [
                'location_id' => $audit->location_id,
                'audit_uuid' => $audit->uuid,
                'snapshot_versions' => [
                    'authorized' => $audit->authorized_snapshot_id,
                    'public' => $audit->public_snapshot_id,
                ],
            ],
            'output_summary' => ['summary' => $audit->summary],
            'duration_ms' => $result?->durationMs,
            'input_tokens' => $result?->inputTokens,
            'output_tokens' => $result?->outputTokens,
            'estimated_cost' => $result?->estimatedCost ?? $reservation?->estimated_cost_usd,
            'cost_basis' => $reservation?->cost_basis ?? 'unavailable',
            'error_category' => $exception ? 'audit_failed' : null,
            'error_message' => $exception ? mb_substr($exception->getMessage(), 0, 1000) : null,
        ]);

        if ($status === 'success') {
            $audit->forceFill(['ai_execution_id' => $execution->getKey()])->save();
        }
    }
}
