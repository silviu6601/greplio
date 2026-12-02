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
                            'current_value',
                            'proposed_value',
                            'why_it_matters',
                            'evidence_keys',
                            'action_key',
                            'risk_level',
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
                            'risk_level' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                            'requires_customer_input' => ['type' => 'boolean'],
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
