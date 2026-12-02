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
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessActionValidator;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessManager\BusinessRequestService;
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
        private readonly AiProviderRouter $router,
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
            $facts = $this->context->snapshot($location);
            $comparison = $this->compare($authorized, $public, $facts);
            $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
            $prompt = $this->prompts->activeFor($feature, 'profile_optimization_audit');

            if ($prompt === null) {
                throw new ProfileOptimizationException('prompt_missing', 'The profile optimization prompt is not active.');
            }

            $knowledge = $feature->activeKnowledgeVersion();
            $provider = (string) config('services.ai_brain.generation_provider', 'deepseek');
            $model = config('services.ai_brain.generation_model');
            $maxOutputTokens = 6000;
            $parts = $this->prompts->composeParts($prompt, [
                'business_name' => (string) data_get($authorized->normalized, 'business_name'),
                'authorized_profile' => $this->authorizedProfileForAi($authorized),
                'public_observation' => $public->identity_match_status === 'matched' ? $public->normalized : null,
                'business_facts' => $facts,
                'deterministic_comparison' => $comparison,
                'capability_matrix' => $authorized->capability_matrix,
                'action_registry' => $this->profileActions(),
                'approved_knowledge' => $knowledge?->content ?? [],
            ]);
            $reservation = $this->budgets->reserve(
                $feature,
                'profile_optimization_audit',
                $provider,
                is_string($model) ? $model : null,
                $maxOutputTokens,
                projectedInputTokens: 10000,
                operationCap: (float) config('services.profile_optimization.audit_cost_limit_usd', 0.10),
            );

            try {
                $result = $this->router->run(
                    $provider,
                    is_string($model) ? $model : null,
                    ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                    [
                        'schema' => ProfileOptimizationSchemas::audit(),
                        'schema_name' => 'profile_optimization_audit',
                        'max_output_tokens' => $maxOutputTokens,
                        'reasoning_effort' => 'low',
                        'timeout' => 120,
                    ],
                );
            } catch (Throwable $exception) {
                $this->budgets->settleFailure($reservation, $exception);
                $fallback = $this->deterministicOutput($authorized, $public, $facts, $comparison);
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
                );
                $audit->forceFill([
                    'status' => 'completed_partial',
                    'estimated_cost_usd' => $reservation->estimated_cost_usd,
                    'cost_basis' => $reservation->cost_basis,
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

            $this->budgets->settleSuccess($reservation, $result);
            $output = $this->validatedOutput((array) $result->structured, $authorized, $facts);
            $this->persist($audit, $authorized, $public, $feature, $prompt, $knowledge, $result, $reservation, $comparison, $output);
            $this->budgets->recordResearch($feature, $result->estimatedCost);
            $this->recordExecution($audit, $feature, $prompt, $knowledge, $result, $reservation, 'success');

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

    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    private function validatedOutput(array $output, ProfileSnapshot $snapshot, array $facts): array
    {
        $summary = trim((string) ($output['summary'] ?? ''));

        if ($summary === '' || ! is_array($output['findings'] ?? null)) {
            throw new ProfileOptimizationException('invalid_audit', 'The profile audit is incomplete.');
        }

        $factKeys = array_column($facts, 'key');
        $authorizedEvidenceKeys = [
            'description',
            'primary_phone',
            'website',
            'regular_hours',
            'special_hours',
            'service_list',
            'media',
            'search_keywords',
            'available_attributes',
        ];
        $allowedFields = [
            'business_description',
            'primary_category',
            'secondary_categories',
            'service_list',
            'attributes',
            'regular_hours',
            'special_hours',
            'website',
            'primary_phone',
            'media',
            'search_keywords',
            'review_summary',
            'open_status',
            'business_name',
            'address',
            'service_area',
            'food_menus',
            'current_attributes',
            'available_attributes',
            'media_items',
        ];
        $actionFieldMap = [
            'update_profile_description' => 'business_description',
            'update_primary_category' => 'primary_category',
            'update_service_list' => 'service_list',
            'update_regular_hours' => 'regular_hours',
            'update_primary_phone' => 'primary_phone',
            'update_website' => 'website',
            'update_verified_attribute' => 'attributes',
        ];
        $findings = [];

        foreach ($output['findings'] as $finding) {
            if (! is_array($finding) || ! in_array($finding['field'] ?? null, $allowedFields, true)) {
                $field = is_array($finding) ? (string) ($finding['field'] ?? 'missing') : 'invalid';
                throw new ProfileOptimizationException('invalid_field', "The profile audit referenced an unsupported field [{$field}].");
            }

            $actionKey = $finding['action_key'] ?? null;

            if (($finding['status'] ?? null) === 'needs_confirmation'
                && blank($finding['proposed_value'] ?? null)) {
                $actionKey = match ($finding['field']) {
                    'primary_phone' => 'confirm_primary_phone',
                    'website' => 'confirm_website',
                    default => $actionKey,
                };
                $finding['action_key'] = $actionKey;
            }

            if ($actionKey !== null && ! in_array($actionKey, $this->actions->keys(), true)) {
                throw new ProfileOptimizationException('invalid_action', 'The profile audit proposed an unregistered action.');
            }

            foreach ((array) ($finding['evidence_keys'] ?? []) as $evidenceKey) {
                if (! in_array($evidenceKey, $factKeys, true)
                    && ! in_array($evidenceKey, $authorizedEvidenceKeys, true)
                    && ! str_starts_with($evidenceKey, 'deterministic_comparison.')
                    && ! str_starts_with($evidenceKey, 'authorized_profile.')
                    && ! str_starts_with($evidenceKey, 'capability_matrix.')) {
                    throw new ProfileOptimizationException('invalid_evidence', "The profile audit referenced missing evidence [{$evidenceKey}].");
                }
            }

            if ($actionKey !== null) {
                $definition = $this->actionValidator->validateAssessmentAction(
                    $snapshot->location,
                    $actionKey,
                    array_values((array) ($finding['evidence_keys'] ?? [])),
                );

                if (($actionFieldMap[$actionKey] ?? null) !== null
                    && ($actionFieldMap[$actionKey] ?? null) !== $finding['field']) {
                    throw new ProfileOptimizationException('action_field_mismatch', 'The action does not match the audited field.');
                }

                if ($definition['allowed_operation'] === 'profile_update') {
                    $current = $this->currentFieldValue($snapshot, (string) $finding['field']);
                    $proposed = $this->normalizeProposedValue(
                        $actionKey,
                        $finding['proposed_value'] ?? null,
                    );
                    $candidate = new BusinessAction([
                        'registry_key' => $actionKey,
                        'proposed_value' => $proposed,
                    ]);

                    try {
                        $this->changeValidator->validate($candidate);
                        $finding['proposed_value'] = $proposed;
                        $finding['current_value'] = is_array($current) ? $current : ['value' => $current];
                        $finding['current_value_hash'] = $this->changeValidator->currentValueHash($current);
                    } catch (\InvalidArgumentException) {
                        $finding['status'] = 'needs_confirmation';
                        $finding['action_key'] = null;
                        $finding['proposed_value'] = null;
                        $finding['why_it_matters'] = rtrim((string) $finding['why_it_matters'])
                            .' The proposed value requires review before a safe change can be prepared.';
                    }
                }
            }

            $findings[] = $finding;
        }

        if ((bool) ($output['no_action'] ?? false) && collect($findings)->contains(fn (array $finding): bool => filled($finding['action_key'] ?? null))) {
            throw new ProfileOptimizationException('invalid_audit', 'A no-action audit cannot contain proposed actions.');
        }

        $output['findings'] = $findings;

        return $output;
    }

    /**
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $output
     */
    private function persist(
        ProfileAudit $audit,
        ProfileSnapshot $authorized,
        ProfileSnapshot $public,
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        ?AiKnowledgeVersion $knowledge,
        AiProviderResult $result,
        AiCostReservation $reservation,
        array $comparison,
        array $output,
    ): void {
        DB::transaction(function () use ($audit, $authorized, $public, $prompt, $knowledge, $result, $reservation, $comparison, $output): void {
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
                'limitations' => $output['limitations'] ?? [],
                'ai_cost_reservation_id' => $reservation->getKey(),
                'prompt_version' => $prompt->version,
                'knowledge_version' => $knowledge?->version,
                'estimated_cost_usd' => $result->estimatedCost,
                'provider_confirmed_cost_usd' => null,
                'cost_basis' => $reservation->cost_basis,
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
                'ai_cost_reservation_id' => $reservation->getKey(),
                'source_snapshot' => $comparison,
                'findings' => $output,
                'opportunities' => collect($output['findings'])->where('status', 'improvement_identified')->values()->all(),
                'summary' => $output['summary'],
                'estimated_cost_usd' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'started_at' => $audit->started_at,
                'finished_at' => now(),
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
            ]);
            $authorizationRequestCreated = false;

            foreach ($actionFindings->values() as $actionIndex => $finding) {
                $definition = $this->actions->get((string) $finding['action_key']);
                $currentValue = $finding['current_value'] ?? $this->currentFieldValue($authorized, (string) $finding['field']);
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
                ]);
                $requestCreated = ! $authorizationRequestCreated
                    ? $this->createAuthorizationRequest($location, $plan, $action, $finding)
                    : false;
                $authorizationRequestCreated = $authorizationRequestCreated || $requestCreated;

                if (! $requestCreated && (bool) ($finding['requires_customer_input'] ?? false)) {
                    $action->forceFill([
                        'status' => 'needs_confirmation',
                        'execution_status' => 'not_started',
                    ])->save();
                }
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
                    'current_display' => $this->displayValue($action->current_value),
                    'proposed_display' => $this->displayValue($action->proposed_value),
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
                'input_type' => $action->registry_key === 'confirm_opening_hours' ? 'hours_confirmation' : 'text',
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
     * @return array<string, mixed>
     */
    private function compare(ProfileSnapshot $authorized, ProfileSnapshot $public, array $facts): array
    {
        $authorizedFields = [
            'business_description' => data_get($authorized->normalized, 'description'),
            'primary_category' => data_get($authorized->normalized, 'primary_category.displayName'),
            'primary_phone' => data_get($authorized->normalized, 'primary_phone'),
            'website' => data_get($authorized->normalized, 'website'),
            'regular_hours' => data_get($authorized->normalized, 'regular_hours.periods'),
            'service_list' => data_get($authorized->normalized, 'service_items'),
            'media' => data_get($authorized->normalized, 'media_items'),
        ];

        if ($public->identity_match_status !== 'matched') {
            return [
                'authorized' => $authorizedFields,
                'public' => null,
                'conflicts' => [],
                'missing' => collect($authorized->capability_matrix)->filter(fn ($status) => $status === 'not_set')->keys()->values()->all(),
                'unsupported' => collect($authorized->capability_matrix)->filter(fn ($status) => in_array($status, ['unsupported', 'restricted'], true))->keys()->values()->all(),
                'public_identity_status' => $public->identity_match_status,
                'facts' => collect($facts)->pluck('verification_status', 'key')->all(),
            ];
        }

        $publicFields = [
            'business_description' => data_get($public->normalized, 'description'),
            'primary_category' => data_get($public->normalized, 'category'),
            'primary_phone' => data_get($public->normalized, 'phone'),
            'website' => data_get($public->normalized, 'website'),
            'regular_hours' => data_get($public->normalized, 'work_hours'),
            'service_list' => data_get($public->normalized, 'services'),
            'rating' => data_get($public->normalized, 'rating'),
            'review_count' => data_get($public->normalized, 'rating.votes_count'),
        ];
        $conflicts = [];

        foreach (['primary_category', 'primary_phone', 'website'] as $field) {
            if (filled($authorizedFields[$field] ?? null)
                && filled($publicFields[$field] ?? null)
                && $this->normalizeComparable($authorizedFields[$field]) !== $this->normalizeComparable($publicFields[$field])) {
                $conflicts[] = [
                    'field' => $field,
                    'authorized' => $authorizedFields[$field],
                    'public' => $publicFields[$field],
                    'resolution' => 'Needs review; public observation never overwrites authorized data.',
                ];
            }
        }

        return [
            'authorized' => $authorizedFields,
            'public' => $publicFields,
            'conflicts' => $conflicts,
            'missing' => collect($authorized->capability_matrix)->filter(fn ($status) => $status === 'not_set')->keys()->values()->all(),
            'unsupported' => collect($authorized->capability_matrix)->filter(fn ($status) => in_array($status, ['unsupported', 'restricted'], true))->keys()->values()->all(),
            'public_identity_status' => 'matched',
            'facts' => collect($facts)->pluck('verification_status', 'key')->all(),
        ];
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

    /**
     * @return array<string, mixed>
     */
    private function normalizeProposedValue(string $actionKey, mixed $value): array
    {
        return match ($actionKey) {
            'update_profile_description' => is_array($value)
                ? $value
                : ['text' => (string) $value],
            'update_primary_category' => is_array($value)
                ? $value
                : ['name' => (string) $value],
            'update_primary_phone' => is_array($value)
                ? $value
                : ['primaryPhone' => (string) $value],
            'update_website' => is_array($value)
                ? $value
                : ['uri' => (string) $value],
            'update_service_list' => array_is_list((array) $value)
                ? ['serviceItems' => array_values((array) $value)]
                : (array) $value,
            'update_regular_hours' => array_is_list((array) $value)
                ? ['periods' => array_values((array) $value)]
                : (array) $value,
            'update_verified_attribute' => (array) $value,
            default => throw new ProfileOptimizationException('unsupported_action', 'Unsupported profile action.'),
        };
    }

    private function displayValue(mixed $value): string
    {
        if ($value === null
            || $value === ''
            || (is_array($value) && count($value) === 1 && array_key_exists('value', $value) && $value['value'] === null)) {
            return 'Not currently set';
        }

        if (is_array($value) && count($value) === 1 && is_scalar($value['text'] ?? null)) {
            return (string) $value['text'];
        }

        return is_string($value) ? $value : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

    private function normalizeComparable(mixed $value): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', is_array($value) ? json_encode($value) : (string) $value) ?? ''));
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
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $comparison
     * @return array<string, mixed>
     */
    private function deterministicOutput(
        ProfileSnapshot $authorized,
        ProfileSnapshot $public,
        array $facts,
        array $comparison,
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

        $actionCount = collect($findings)->whereNotNull('action_key')->count();

        return [
            'summary' => $actionCount > 0
                ? 'I reviewed your authorized Google profile and prepared only changes supported by confirmed business information. I kept uncertain fields unchanged.'
                : 'I reviewed your authorized Google profile. The available information is internally consistent, so I am not proposing a change.',
            'findings' => $findings,
            'limitations' => [
                'I kept uncertain fields unchanged while the detailed recommendation check was unavailable.',
                ...collect((array) ($comparison['conflicts'] ?? []))
                    ->map(fn (array $conflict): string => "{$conflict['field']}: authorized and public values differ and require review.")
                    ->values()
                    ->all(),
            ],
            'no_action' => $actionCount === 0,
        ];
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
            'provider' => $result?->provider ?? (string) config('services.ai_brain.generation_provider', 'deepseek'),
            'model' => $result?->model ?? (string) config('services.ai_brain.generation_model', ''),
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
