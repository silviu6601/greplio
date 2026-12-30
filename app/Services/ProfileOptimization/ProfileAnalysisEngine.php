<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiKnowledgeVersion;
use App\Models\BusinessAction;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\Prospects\PhoneNormalizer;
use Illuminate\Support\Arr;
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
        $comprehensive = Arr::except(
            (array) ($context->comprehensiveAudit ?? []),
            // These are separate prompt variables; repeating them here only costs tokens.
            ['evidence_graph', 'website_evidence', 'coverage_ledger', 'coverage_exceptions'],
        );
        $variables = [
            'business_name' => $context->businessName,
            'authorized_profile' => $context->authorizedProfile,
            'public_observation' => $context->publicObservation,
            'business_facts' => $context->facts,
            'deterministic_comparison' => $comparison,
            'capability_matrix' => $context->capabilityMatrix,
            'action_registry' => $context->actionRegistry,
            'approved_knowledge' => $context->approvedKnowledge,
            'comprehensive_audit' => $comprehensive,
            'coverage_ledger' => $context->comprehensiveAudit['coverage_ledger'] ?? $context->comprehensiveAudit['coverage_exceptions'] ?? [],
            'evidence_graph' => $context->comprehensiveAudit['evidence_graph'] ?? [],
            'website_evidence' => $context->comprehensiveAudit['website_evidence'] ?? [],
            'previous_decisions' => $context->previousDecisions,
            ...$context->additionalVariables,
        ];
        $parts = $this->prompts->composeParts($prompt, $variables);
        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            throw new ProfileOptimizationException('processor_not_eligible', 'The AI profile review is blocked until its processor may receive private data.');
        }
        $provider = $task->provider;
        $model = $task->model;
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
                    'max_output_tokens' => $task->tokens($context->maxOutputTokens),
                    'reasoning_effort' => $task->effort('low'),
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
            $region = (string) data_get($context->authorizedProfile, 'address.regionCode', 'US');

            foreach (['primary_category', 'primary_phone', 'website'] as $field) {
                $comparison = $field === 'primary_phone'
                    ? $this->comparablePhone($authorizedFields[$field], $region) !== $this->comparablePhone($publicFields[$field], $region)
                    : $this->comparable($authorizedFields[$field]) !== $this->comparable($publicFields[$field]);

                if (filled($authorizedFields[$field] ?? null)
                    && filled($publicFields[$field] ?? null)
                    && $comparison) {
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
            'coverage_summary' => data_get($context->comprehensiveAudit, 'coverage_summary'),
            'section_analysis' => data_get($context->comprehensiveAudit, 'section_analysis', []),
            'website_evidence_status' => data_get($context->comprehensiveAudit, 'website_evidence.status', 'not_collected'),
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
            if (is_array($finding) && is_string($finding['field'] ?? null)) {
                $finding['field'] = $this->normalizeFieldName($finding['field'], $context->allowedFields);
            }

            if (! is_array($finding)
                || ! is_string($finding['field'] ?? null)
                || ! in_array($finding['field'], $context->allowedFields, true)) {
                $finding['field'] = 'public_profile';
                $finding['action_key'] = null;
            }

            $actionKey = $finding['action_key'] ?? null;

            if ($actionKey !== null && ! array_key_exists((string) $actionKey, $context->actionRegistry)) {
                throw new ProfileOptimizationException('invalid_action', 'The profile analysis proposed an unregistered action.');
            }

            $evidence = [];

            foreach ((array) ($finding['evidence_keys'] ?? []) as $evidenceKey) {
                $normalizedKey = is_string($evidenceKey) ? $this->normalizeEvidenceKey($evidenceKey) : $evidenceKey;

                if (is_string($normalizedKey) && in_array($normalizedKey, $validEvidenceKeys, true)) {
                    $evidence[] = $normalizedKey;
                }
            }

            // Bounded repair: drop unsupported references instead of throwing
            // away the entire analysis. A finding with no supported evidence
            // is discarded, while valid findings are preserved.
            if ($evidence === []) {
                continue;
            }

            $finding['evidence_keys'] = array_values(array_unique($evidence));

            $this->validateSemanticSupport($finding, $context);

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
                    $current = app(ProfileChangePayloadBuilder::class)->scoped((string) $actionKey, $current, $proposed);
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

    private function normalizeEvidenceKey(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'authorized.') => 'authorized_profile.'.substr($key, 10),
            str_starts_with($key, 'public.') => 'public_observation.'.substr($key, 7),
            str_starts_with($key, 'provider_capability.') => 'capability_matrix.'.substr($key, 20),
            default => $key,
        };
    }

    private function normalizeFieldName(string $field, array $allowedFields = []): string
    {
        foreach ($allowedFields as $allowed) {
            if ($field === $allowed || str_starts_with($field, $allowed.'.')) {
                return $allowed;
            }
        }

        if (str_starts_with($field, 'attributes.')) {
            return 'attributes';
        }

        if (str_starts_with($field, 'services.')) {
            return 'service_list';
        }

        return match ($field) {
            'description' => 'business_description',
            'category' => 'primary_category',
            'phone' => 'primary_phone',
            'hours' => 'regular_hours',
            'services' => 'service_list',
            'photos' => 'media',
            'photo' => 'media',
            'images' => 'media',
            'photographs' => 'media',
            default => $field,
        };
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
            'authorized_profile',
            'public_observation',
            'authorized',
            'public',
        ]));

        foreach (array_keys($context->capabilityMatrix) as $capability) {
            $keys[] = 'capability_matrix.'.$capability;
        }

        foreach ($context->facts as $fact) {
            if (! is_array($fact) || blank($fact['key'] ?? null)) {
                continue;
            }

            $keys[] = (string) $fact['key'];

            if (is_array($fact['value'] ?? null)) {
                foreach (array_keys((array) $fact['value']) as $field) {
                    $keys[] = (string) $fact['key'].'.'.$field;
                }
            }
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

        foreach ([
            'coverage_summary',
            'section_analysis',
            'website_evidence_status',
        ] as $field) {
            $keys[] = 'deterministic_comparison.'.$field;
        }

        if (data_get($context->comprehensiveAudit, 'website_evidence.status') !== null) {
            $keys[] = 'website_evidence.status';
        }

        foreach (array_keys((array) data_get($context->comprehensiveAudit, 'evidence_graph', [])) as $evidenceKey) {
            $keys[] = $evidenceKey;
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function validateSemanticSupport(array $finding, ProfileAnalysisContext $context): void
    {
        $evidenceKeys = array_values(array_filter((array) ($finding['evidence_keys'] ?? []), 'is_string'));
        $status = (string) ($finding['status'] ?? '');
        $action = (string) ($finding['action_key'] ?? '');
        $field = (string) ($finding['field'] ?? '');

        if (in_array($status, ['improvement_identified', 'needs_confirmation'], true)
            && $evidenceKeys !== []
            && collect($evidenceKeys)->every(fn (string $key): bool => str_starts_with($key, 'capability_matrix.'))) {
            throw new ProfileOptimizationException(
                'evidence_does_not_support_claim',
                'A factual profile opportunity needs evidence beyond a capability state.',
            );
        }

        if (filled($finding['confidence'] ?? null)
            && ! in_array($finding['confidence'], ['high', 'medium', 'low'], true)) {
            throw new ProfileOptimizationException('invalid_confidence', 'The profile analysis used an invalid confidence level.');
        }

        if (filled($finding['impact_category'] ?? null)
            && ! in_array($finding['impact_category'], [
                'accuracy',
                'search_relevance',
                'customer_experience',
                'customer_decision',
                'trust_reputation',
                'measurement',
            ], true)) {
            throw new ProfileOptimizationException('invalid_impact', 'The profile analysis used an invalid impact category.');
        }

        if ($action === 'update_service_list'
            && ! collect($evidenceKeys)->contains(fn (string $key): bool => $key === 'business_fact.services'
                || str_starts_with($key, 'website.'))) {
            throw new ProfileOptimizationException(
                'evidence_does_not_support_claim',
                'A service-list proposal needs confirmed service or attributable website evidence.',
            );
        }

        if (in_array($action, ['update_service_list', 'confirm_services'], true)) {
            $claimTexts = $this->serviceClaimTexts($finding['proposed_value'] ?? null);
            $evidenceText = $this->evidenceText($evidenceKeys, $context);

            if ($claimTexts !== []
                && $evidenceText !== ''
                && ! collect($claimTexts)->contains(fn (string $claim): bool => str_contains($evidenceText, $this->normalizeSemantic($claim)))) {
                throw new ProfileOptimizationException(
                    'evidence_does_not_support_claim',
                    'The proposed service is not supported by the referenced service or website evidence.',
                );
            }
        }

        if ($action === 'confirm_attribute'
            && ! in_array('capability_matrix.available_attributes', $evidenceKeys, true)) {
            throw new ProfileOptimizationException(
                'evidence_does_not_support_claim',
                'An attribute confirmation must reference the provider attribute catalogue.',
            );
        }

        if ($field === 'attributes'
            && $action === 'update_verified_attribute'
            && ! collect($evidenceKeys)->contains(fn (string $key): bool => str_starts_with($key, 'authorized_profile.attribute.')
                || $key === 'business_fact.attributes')) {
            throw new ProfileOptimizationException(
                'evidence_does_not_support_claim',
                'An attribute change needs a current provider value or confirmed business fact.',
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function serviceClaimTexts(mixed $proposedValue): array
    {
        $texts = [];

        foreach ((array) data_get($proposedValue, 'serviceItems', []) as $item) {
            if (is_string($item)) {
                $texts[] = $item;
            } elseif (is_array($item)) {
                $texts[] = (string) (
                    data_get($item, 'freeFormServiceItem.description')
                    ?? data_get($item, 'freeFormServiceItem.label')
                    ?? data_get($item, 'structuredServiceItem.serviceTypeId')
                    ?? ''
                );
            }
        }

        foreach (collect((array) $proposedValue)->flatten() as $item) {
            if (is_string($item)) {
                $texts[] = $item;
            }
        }

        return collect($texts)
            ->map(fn (string $text): string => trim($text))
            ->filter(fn (string $text): bool => mb_strlen($text) >= 4)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $evidenceKeys
     */
    private function evidenceText(array $evidenceKeys, ProfileAnalysisContext $context): string
    {
        $graph = (array) data_get($context->comprehensiveAudit, 'evidence_graph', []);
        $values = collect($evidenceKeys)
            ->filter(fn (string $key): bool => str_starts_with($key, 'website.')
                || $key === 'business_fact.services'
                || $key === 'authorized_profile.service_items'
                || $key === 'public_observation.services')
            ->map(fn (string $key): mixed => is_array($graph[$key] ?? null) && array_key_exists('value', $graph[$key])
                ? $graph[$key]['value']
                : ($graph[$key] ?? null))
            ->all();

        return $this->normalizeSemantic(json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function normalizeSemantic(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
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

    /**
     * Compare telephone numbers by their local subscriber digits so equivalent
     * local and international formats do not become false conflicts.
     */
    private function comparablePhone(mixed $value, string $region = 'US'): string
    {
        return app(PhoneNormalizer::class)->normalize((string) $value, $region);
    }
}
