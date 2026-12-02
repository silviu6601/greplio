<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiKnowledgeVersion;
use App\Models\BusinessAction;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Throwable;

class ProfileAnalysisEngine
{
    public function __construct(
        private readonly PromptRegistryService $prompts,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly ProfileChangeValidator $changes,
    ) {}

    public function analyze(
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        ?AiKnowledgeVersion $knowledge,
        ProfileAnalysisContext $context,
    ): ProfileAnalysisResult {
        $comparison = $this->compare($context);
        $variables = [
            'business_name' => $context->businessName,
            'authorized_profile' => $context->authorizedProfile,
            'public_observation' => $context->publicObservation,
            'business_facts' => $context->facts,
            'deterministic_comparison' => $comparison,
            'capability_matrix' => $context->capabilityMatrix,
            'action_registry' => $context->actionRegistry,
            'approved_knowledge' => $context->approvedKnowledge,
            ...$context->additionalVariables,
        ];
        $parts = $this->prompts->composeParts($prompt, $variables);
        $provider = (string) config('services.ai_brain.generation_provider', 'deepseek');
        $model = config('services.ai_brain.generation_model');
        $reservation = $this->budgets->reserve(
            $feature,
            $context->operation,
            $provider,
            is_string($model) ? $model : null,
            $context->maxOutputTokens,
            projectedInputTokens: $context->projectedInputTokens,
            operationCap: $context->operationCostCap,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => ProfileOptimizationSchemas::audit(),
                    'schema_name' => 'profile_analysis',
                    'max_output_tokens' => $context->maxOutputTokens,
                    'reasoning_effort' => 'low',
                    'timeout' => 120,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw new ProfileOptimizationException(
                $exception instanceof AiBrainException ? $exception->category : 'provider_error',
                $exception->getMessage(),
                reservation: $reservation,
                previous: $exception,
            );
        }

        $this->budgets->settleSuccess($reservation, $result);

        try {
            $output = $this->validatedOutput((array) $result->structured, $context);
        } catch (Throwable $exception) {
            throw new ProfileOptimizationException(
                $exception instanceof ProfileOptimizationException ? $exception->category : 'invalid_analysis',
                $exception->getMessage(),
                reservation: $reservation,
                previous: $exception,
            );
        }

        return new ProfileAnalysisResult(
            comparison: $comparison,
            output: $output,
            providerResult: $result,
            reservation: $reservation,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function compare(ProfileAnalysisContext $context): array
    {
        $authorized = $context->authorizedProfile;
        $public = $context->publicObservation;
        $authorizedFields = $authorized === null ? null : [
            'business_description' => data_get($authorized, 'description'),
            'primary_category' => data_get($authorized, 'primary_category.displayName', data_get($authorized, 'primary_category')),
            'primary_phone' => data_get($authorized, 'primary_phone', data_get($authorized, 'phone')),
            'website' => data_get($authorized, 'website', data_get($authorized, 'url')),
            'regular_hours' => data_get($authorized, 'regular_hours.periods', data_get($authorized, 'work_hours')),
            'service_list' => data_get($authorized, 'service_items', data_get($authorized, 'services')),
            'media' => data_get($authorized, 'media_items', data_get($authorized, 'total_photos')),
            'rating' => data_get($authorized, 'rating'),
        ];
        $publicFields = $public === null ? null : [
            'business_description' => data_get($public, 'description'),
            'primary_category' => data_get($public, 'category', data_get($public, 'primary_category.displayName')),
            'primary_phone' => data_get($public, 'phone', data_get($public, 'primary_phone')),
            'website' => data_get($public, 'website', data_get($public, 'url')),
            'regular_hours' => data_get($public, 'work_hours', data_get($public, 'regular_hours')),
            'service_list' => data_get($public, 'services', data_get($public, 'service_items')),
            'media' => data_get($public, 'total_photos'),
            'rating' => data_get($public, 'rating'),
        ];
        $conflicts = [];

        if ($authorizedFields !== null && $publicFields !== null) {
            foreach (['primary_category', 'primary_phone', 'website'] as $field) {
                if (filled($authorizedFields[$field] ?? null)
                    && filled($publicFields[$field] ?? null)
                    && $this->comparable($authorizedFields[$field]) !== $this->comparable($publicFields[$field])) {
                    $conflicts[] = [
                        'field' => $field,
                        'authorized' => $authorizedFields[$field],
                        'public' => $publicFields[$field],
                        'resolution' => 'Needs review; public observation never overwrites authorized data.',
                    ];
                }
            }
        }

        return [
            'mode' => $context->mode,
            'authorized' => $authorizedFields,
            'public' => $publicFields,
            'conflicts' => $conflicts,
            'missing' => collect($context->capabilityMatrix)->filter(fn ($status): bool => $status === 'not_set')->keys()->values()->all(),
            'unsupported' => collect($context->capabilityMatrix)->filter(fn ($status): bool => in_array($status, ['unsupported', 'restricted'], true))->keys()->values()->all(),
            'facts' => collect($context->facts)->pluck('verification_status', 'key')->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function validatedOutput(array $output, ProfileAnalysisContext $context): array
    {
        $summary = trim((string) ($output['summary'] ?? ''));
        $findings = $output['findings'] ?? null;

        if ($summary === '' || ! is_array($findings)) {
            throw new ProfileOptimizationException('invalid_audit', 'The profile analysis is incomplete.');
        }

        $factKeys = collect($context->facts)->pluck('key')->all();
        $validEvidenceKeys = $this->evidenceKeys($context, $factKeys);
        $actionFields = [
            'update_profile_description' => 'business_description',
            'update_primary_category' => 'primary_category',
            'update_service_list' => 'service_list',
            'update_regular_hours' => 'regular_hours',
            'update_primary_phone' => 'primary_phone',
            'update_website' => 'website',
            'update_verified_attribute' => 'attributes',
        ];
        $validated = [];

        foreach ($findings as $finding) {
            if (! is_array($finding)
                || ! is_string($finding['field'] ?? null)
                || ! in_array($finding['field'], $context->allowedFields, true)) {
                throw new ProfileOptimizationException('invalid_field', 'The profile analysis contains an invalid field.');
            }

            $actionKey = $finding['action_key'] ?? null;

            if ($actionKey !== null && ! array_key_exists((string) $actionKey, $context->actionRegistry)) {
                throw new ProfileOptimizationException('invalid_action', 'The profile analysis proposed an unregistered action.');
            }

            foreach ((array) ($finding['evidence_keys'] ?? []) as $evidenceKey) {
                if (! is_string($evidenceKey) || ! in_array($evidenceKey, $validEvidenceKeys, true)) {
                    throw new ProfileOptimizationException('invalid_evidence', "The profile analysis referenced missing evidence [{$evidenceKey}].");
                }
            }

            if ($actionKey !== null && ($actionFields[$actionKey] ?? null) !== null
                && $actionFields[$actionKey] !== $finding['field']) {
                throw new ProfileOptimizationException('action_field_mismatch', 'The action does not match the analyzed field.');
            }

            if ($actionKey !== null
                && data_get($context->actionRegistry, $actionKey.'.allowed_operation') === 'profile_update'
                && $context->mode === ProfileAnalysisContext::CONNECTED) {
                $current = $this->currentValue($context->authorizedProfile ?? [], (string) $finding['field']);
                $proposed = $this->normalizeProposed((string) $actionKey, $finding['proposed_value'] ?? null);
                $candidate = new BusinessAction([
                    'registry_key' => $actionKey,
                    'proposed_value' => $proposed,
                ]);

                try {
                    $this->changes->validate($candidate);
                    $finding['proposed_value'] = $proposed;
                    $finding['current_value'] = is_array($current) ? $current : ['value' => $current];
                    $finding['current_value_hash'] = $this->changes->currentValueHash($current);
                } catch (\InvalidArgumentException) {
                    $finding['status'] = 'needs_confirmation';
                    $finding['action_key'] = null;
                    $finding['proposed_value'] = null;
                    $finding['why_it_matters'] = rtrim((string) $finding['why_it_matters'])
                        .' The proposed value requires review before a safe change can be prepared.';
                }
            }

            $validated[] = $finding;
        }

        if ((bool) ($output['no_action'] ?? false)
            && collect($validated)->contains(fn (array $finding): bool => filled($finding['action_key'] ?? null))) {
            throw new ProfileOptimizationException('invalid_audit', 'A no-action profile analysis cannot contain proposed actions.');
        }

        $output['findings'] = $validated;

        return $output;
    }

    /**
     * @param  array<int, string>  $factKeys
     * @return array<int, string>
     */
    private function evidenceKeys(ProfileAnalysisContext $context, array $factKeys): array
    {
        $keys = array_values(array_unique([
            ...$factKeys,
            ...$context->sourceEvidenceKeys,
        ]));

        foreach (array_keys($context->capabilityMatrix) as $capability) {
            $keys[] = 'capability_matrix.'.$capability;
        }

        foreach (['authorized_profile' => $context->authorizedProfile, 'public_observation' => $context->publicObservation] as $source => $profile) {
            foreach (array_keys((array) $profile) as $field) {
                $keys[] = $source.'.'.$field;
            }
        }

        foreach ([
            'business_name',
            'address',
            'category',
            'description',
            'website',
            'phone',
            'work_hours',
            'services',
            'total_photos',
            'rating',
            'review_count',
            'place_id',
            'cid',
        ] as $field) {
            $keys[] = 'public_observation.'.$field;
        }

        $comparison = $this->compare($context);

        foreach (['authorized', 'public'] as $section) {
            foreach (array_keys((array) ($comparison[$section] ?? [])) as $field) {
                $keys[] = 'deterministic_comparison.'.$section.'.'.$field;
            }
        }

        foreach (['mode', 'conflicts', 'missing', 'unsupported', 'facts'] as $field) {
            $keys[] = 'deterministic_comparison.'.$field;
        }

        return array_values(array_unique($keys));
    }

    private function currentValue(array $profile, string $field): mixed
    {
        return match ($field) {
            'business_description' => data_get($profile, 'description'),
            'primary_category' => data_get($profile, 'primary_category'),
            'service_list' => data_get($profile, 'service_items'),
            'attributes' => data_get($profile, 'current_attributes', []),
            'regular_hours' => data_get($profile, 'regular_hours'),
            'website' => data_get($profile, 'website'),
            'primary_phone' => data_get($profile, 'primary_phone'),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeProposed(string $actionKey, mixed $value): array
    {
        return match ($actionKey) {
            'update_profile_description' => is_array($value) ? $value : ['text' => (string) $value],
            'update_primary_category' => is_array($value) ? $value : ['name' => (string) $value],
            'update_primary_phone' => is_array($value) ? $value : ['primaryPhone' => (string) $value],
            'update_website' => is_array($value) ? $value : ['uri' => (string) $value],
            'update_service_list' => array_is_list((array) $value) ? ['serviceItems' => array_values((array) $value)] : (array) $value,
            'update_regular_hours' => array_is_list((array) $value) ? ['periods' => array_values((array) $value)] : (array) $value,
            'update_verified_attribute' => (array) $value,
            default => throw new ProfileOptimizationException('unsupported_action', 'Unsupported profile action.'),
        };
    }

    private function comparable(mixed $value): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', is_array($value) ? json_encode($value) : (string) $value) ?? ''));
    }
}
