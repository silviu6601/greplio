<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessManagerSchemas;
use App\Services\ProfileOptimization\ProfileOptimizationSchemas;

class EvaluationSpecRegistry
{
    /**
     * @return array{
     *     key: string,
     *     fixtures: array<int, array<string, mixed>>,
     *     generation_prompt_key: string,
     *     evaluation_prompt_key: string,
     *     generation_schema: array<string, mixed>,
     *     evaluation_schema: array<string, mixed>,
     *     deterministic_checker: string
     * }
     */
    public function forFeature(AiBrainFeature $feature): array
    {
        return match ($feature->key) {
            'review_replies' => [
                'key' => 'review_replies',
                'fixtures' => (array) config('services.ai_brain.review_reply_fixtures', []),
                'generation_prompt_key' => 'review_reply_generation',
                'evaluation_prompt_key' => 'review_reply_evaluation',
                'generation_schema' => AiBrainSchemas::reply(),
                'evaluation_schema' => AiBrainSchemas::evaluation(),
                'deterministic_checker' => 'review_reply',
            ],
            'business_manager' => [
                'key' => 'business_manager',
                'fixtures' => [[
                    'business_name' => 'Example Dental Practice',
                    'facts' => [
                        ['key' => 'business_name', 'value' => ['text' => 'Example Dental Practice'], 'source_type' => 'verified_provider', 'verification_status' => 'verified'],
                        ['key' => 'primary_category', 'value' => ['unknown' => true], 'source_type' => 'unknown', 'verification_status' => 'unknown'],
                        ['key' => 'opening_hours', 'value' => ['unknown' => true], 'source_type' => 'unknown', 'verification_status' => 'unknown'],
                    ],
                    'objectives' => ['Improve profile completeness'],
                    'operational_constraints' => [],
                    'action_registry' => array_values((new BusinessActionRegistry)->all()),
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'business_assessment',
                'evaluation_prompt_key' => 'business_assessment_evaluation',
                'generation_schema' => BusinessManagerSchemas::assessment(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'business_manager',
            ],
            'profile_optimisation' => [
                'key' => 'profile_optimisation',
                'fixtures' => [[
                    'business_name' => 'Example Coffee Shop',
                    'authorized_profile' => [
                        'description' => null,
                        'primary_category' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop'],
                        'website' => null,
                        'primary_phone' => null,
                        'regular_hours' => ['periods' => []],
                        'service_items' => [],
                    ],
                    'public_observation' => null,
                    'business_facts' => [
                        ['key' => 'business_name', 'value' => ['text' => 'Example Coffee Shop'], 'source_type' => 'verified_provider', 'verification_status' => 'verified', 'fresh_until' => now()->addDay()->toIso8601String()],
                        ['key' => 'primary_category', 'value' => ['text' => 'Coffee shop'], 'source_type' => 'customer_confirmed', 'verification_status' => 'customer_confirmed', 'fresh_until' => now()->addYear()->toIso8601String()],
                        ['key' => 'business_description', 'value' => ['text' => 'A neighborhood coffee shop serving coffee and baked goods.'], 'source_type' => 'customer_confirmed', 'verification_status' => 'customer_confirmed', 'fresh_until' => now()->addYear()->toIso8601String()],
                    ],
                    'deterministic_comparison' => [
                        'conflicts' => [],
                        'missing' => ['description'],
                        'unsupported' => [],
                    ],
                    'capability_matrix' => [
                        'description' => 'not_set',
                        'primary_category' => 'available',
                        'service_list_editable' => 'not_confirmed',
                    ],
                    'action_registry' => array_values((new BusinessActionRegistry)->all()),
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'profile_optimization_audit',
                'evaluation_prompt_key' => 'profile_optimization_evaluation',
                'generation_schema' => ProfileOptimizationSchemas::audit(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'profile_optimization',
            ],
            default => throw new AiBrainException('evaluation_unavailable', 'No evaluation specification is registered for this intelligence module.'),
        };
    }
}
