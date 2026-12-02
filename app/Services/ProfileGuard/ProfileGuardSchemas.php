<?php

namespace App\Services\ProfileGuard;

class ProfileGuardSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function assessment(): array
    {
        return [
            'type' => 'object',
            'required' => ['summary', 'risk_level', 'findings', 'no_issues'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'risk_level' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                'findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['type', 'severity', 'field', 'title', 'evidence', 'recommended_action', 'requires_customer_input'],
                        'properties' => [
                            'type' => ['type' => 'string'],
                            'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                            'field' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'evidence' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'recommended_action' => ['type' => 'string'],
                            'requires_customer_input' => ['type' => 'boolean'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'no_issues' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }
}
