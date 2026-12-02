<?php

namespace App\Services\ProfileOptimization;

class ProfileOptimizationSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function audit(): array
    {
        return [
            'type' => 'object',
            'required' => ['summary', 'findings', 'limitations', 'no_action'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => [
                            'field',
                            'status',
                            'why_it_matters',
                            'evidence_keys',
                            'requires_customer_input',
                        ],
                        'properties' => [
                            'field' => ['type' => 'string'],
                            'status' => [
                                'type' => 'string',
                                'enum' => [
                                    'already_optimized',
                                    'improvement_identified',
                                    'needs_confirmation',
                                    'unsupported',
                                    'no_action_required',
                                ],
                            ],
                            'current_value' => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null']],
                            'proposed_value' => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null']],
                            'why_it_matters' => ['type' => 'string'],
                            'evidence_keys' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'action_key' => ['type' => ['string', 'null']],
                            'risk_level' => ['type' => ['string', 'null'], 'enum' => ['low', 'medium', 'high', null]],
                            'requires_customer_input' => ['type' => 'boolean'],
                            'capability_id' => ['type' => ['string', 'null']],
                            'title' => ['type' => ['string', 'null']],
                            'opportunity' => ['type' => ['string', 'null']],
                            'confidence' => ['type' => ['string', 'null'], 'enum' => ['high', 'medium', 'low', null]],
                            'impact_category' => [
                                'type' => ['string', 'null'],
                                'enum' => [
                                    'accuracy',
                                    'search_relevance',
                                    'customer_experience',
                                    'customer_decision',
                                    'trust_reputation',
                                    'measurement',
                                    null,
                                ],
                            ],
                            'uncertainty' => ['type' => ['string', 'null']],
                            'verification' => ['type' => ['string', 'null']],
                            'question' => ['type' => ['string', 'null']],
                            'metadata' => ['type' => ['object', 'null']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'limitations' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'no_action' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }
}
