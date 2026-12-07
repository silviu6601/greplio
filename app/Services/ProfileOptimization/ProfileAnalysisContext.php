<?php

namespace App\Services\ProfileOptimization;

class ProfileAnalysisContext
{
    public const CONNECTED = 'connected';

    public const PROSPECT = 'prospect';

    /**
     * @return array<int, string>
     */
    public static function connectedAllowedFields(): array
    {
        return [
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
            'products',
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
            'public_profile',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function connectedEvidenceKeys(): array
    {
        return [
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
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $capabilityMatrix
     * @param  array<string, mixed>  $actionRegistry
     * @param  array<string, mixed>  $approvedKnowledge
     * @param  array<int, string>  $allowedFields
     * @param  array<int, string>  $sourceEvidenceKeys
     * @param  array<string, mixed>  $additionalVariables
     * @param  array<string, mixed>|null  $comprehensiveAudit
     * @param  array<int, array<string, mixed>>  $previousDecisions
     */
    public function __construct(
        public readonly string $mode,
        public readonly string $businessName,
        public readonly ?array $authorizedProfile,
        public readonly ?array $publicObservation,
        public readonly array $facts,
        public readonly array $capabilityMatrix,
        public readonly array $actionRegistry,
        public readonly array $approvedKnowledge,
        public readonly string $operation,
        public readonly string $promptKey,
        public readonly int $projectedInputTokens,
        public readonly int $maxOutputTokens,
        public readonly float $operationCostCap,
        public readonly array $allowedFields,
        public readonly array $sourceEvidenceKeys = [],
        public readonly array $additionalVariables = [],
        public readonly ?array $comprehensiveAudit = null,
        public readonly array $previousDecisions = [],
    ) {
        if (! in_array($mode, [self::CONNECTED, self::PROSPECT], true)) {
            throw new ProfileOptimizationException('invalid_context', 'Unsupported profile analysis mode.');
        }

        if ($businessName === '' || ($authorizedProfile === null && $publicObservation === null)) {
            throw new ProfileOptimizationException('invalid_context', 'Profile analysis requires a business identity and at least one profile source.');
        }
    }
}
