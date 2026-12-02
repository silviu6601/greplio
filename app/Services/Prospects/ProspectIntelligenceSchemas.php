<?php

namespace App\Services\Prospects;

class ProspectIntelligenceSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function prioritization(): array
    {
        return [
            'type' => 'object',
            'required' => ['summary', 'strengths', 'opportunities', 'limitations', 'no_material_weakness'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'opportunities' => [
                    'type' => 'array',
                    'maxItems' => 3,
                    'items' => [
                        'type' => 'object',
                        'required' => [
                            'title',
                            'observed',
                            'comparison',
                            'why_it_matters',
                            'improvement',
                            'greplio_can_help',
                            'requires_confirmation',
                            'evidence_keys',
                        ],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'observed' => ['type' => 'string'],
                            'comparison' => ['type' => 'string'],
                            'why_it_matters' => ['type' => 'string'],
                            'improvement' => ['type' => 'string'],
                            'greplio_can_help' => ['type' => 'string'],
                            'requires_confirmation' => ['type' => 'boolean'],
                            'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'limitations' => ['type' => 'array', 'items' => ['type' => 'string']],
                'no_material_weakness' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function outreach(): array
    {
        return [
            'type' => 'object',
            'required' => ['body', 'evidence_keys'],
            'properties' => [
                'body' => ['type' => 'string'],
                'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'additionalProperties' => false,
        ];
    }
}
