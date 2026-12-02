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
                    'maxItems' => 12,
                    'items' => [
                        'type' => 'object',
                        'required' => [
                            'title',
                            'field',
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
                            'field' => ['type' => 'string'],
                            'action_key' => ['type' => ['string', 'null']],
                            'observed' => ['type' => 'string'],
                            'comparison' => ['type' => 'string'],
                            'why_it_matters' => ['type' => 'string'],
                            'improvement' => ['type' => 'string'],
                            'greplio_can_help' => ['type' => 'string'],
                            'requires_confirmation' => ['type' => 'boolean'],
                            'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                            'impact_category' => [
                                'type' => 'string',
                                'enum' => [
                                    'accuracy',
                                    'search_relevance',
                                    'customer_experience',
                                    'customer_decision',
                                    'trust_reputation',
                                    'measurement',
                                ],
                            ],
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
