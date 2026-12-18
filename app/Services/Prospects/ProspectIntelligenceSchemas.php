<?php

namespace App\Services\Prospects;

class ProspectIntelligenceSchemas
{
    /**
     * Structured business understanding with an explicit epistemic status per
     * dimension: confirmed_fact, observed_evidence, hypothesis or unknown.
     *
     * @return array<string, mixed>
     */
    public static function businessUnderstanding(): array
    {
        $dimension = fn (bool $multi): array => [
            'type' => 'object',
            'required' => ['status', 'note'],
            'properties' => [
                'value' => $multi
                    ? ['type' => ['array', 'null']]
                    : ['type' => ['string', 'null']],
                'status' => ['type' => 'string', 'enum' => ['confirmed_fact', 'observed_evidence', 'hypothesis', 'unknown']],
                'note' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'required' => [
                'business_identity',
                'services_products',
                'category',
                'target_customers',
                'business_model',
                'how_customers_choose',
                'customer_information_needs',
                'geographic_market',
                'language_country',
                'differentiators',
                'gaps',
                'summary',
            ],
            'properties' => [
                'business_identity' => $dimension(false),
                'services_products' => $dimension(true),
                'category' => $dimension(false),
                'target_customers' => $dimension(false),
                'business_model' => $dimension(false),
                'how_customers_choose' => $dimension(false),
                'customer_information_needs' => $dimension(true),
                'geographic_market' => $dimension(false),
                'language_country' => $dimension(false),
                'differentiators' => $dimension(false),
                'gaps' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => [
                        'type' => 'object',
                        'required' => ['kind', 'detail'],
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['missing', 'contradictory']],
                            'detail' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'summary' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ];
    }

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
                            'prepared_value' => ['type' => ['string', 'null']],
                            'prepared_services' => [
                                'type' => ['array', 'null'],
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                    ],
                                    'required' => ['name', 'description'],
                                    'additionalProperties' => false,
                                ],
                            ],
                            'prepared_products' => [
                                'type' => ['array', 'null'],
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                    ],
                                    'required' => ['name', 'description'],
                                    'additionalProperties' => false,
                                ],
                            ],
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

    /**
     * Adaptive commercial keyword discovery schema.
     *
     * @return array<string, mixed>
     */
    public static function keywords(): array
    {
        return [
            'type' => 'object',
            'required' => ['rationale', 'queries', 'no_material_terms'],
            'properties' => [
                'rationale' => ['type' => 'string'],
                'queries' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'object',
                        'required' => ['query', 'intent', 'supported_by'],
                        'properties' => [
                            'query' => ['type' => 'string'],
                            'intent' => ['type' => 'string'],
                            'supported_by' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'no_material_terms' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Structured interpretation of deterministic local ranking measurements.
     * The AI can recommend investigations but never change measured positions.
     *
     * @return array<string, mixed>
     */
    public static function rankingInterpretation(): array
    {
        return [
            'type' => 'object',
            'required' => ['summary', 'investigations', 'opportunities'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'investigations' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'required' => ['keyword', 'question'],
                        'properties' => [
                            'keyword' => ['type' => 'string'],
                            'question' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'opportunities' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'object',
                        'required' => ['offering', 'reason'],
                        'properties' => [
                            'offering' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Structured competitor and service-gap interpretation. The deterministic
     * layer owns all observed names, counts, shares and relationships; the AI
     * only explains the evidence and proposes investigations.
     *
     * @return array<string, mixed>
     */
    public static function competitorInterpretation(): array
    {
        return [
            'type' => 'object',
            'required' => ['summary', 'strengths', 'investigations', 'classifications'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'strengths' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => ['type' => 'string'],
                ],
                'classifications' => [
                    'type' => 'array',
                    'maxItems' => 30,
                    'items' => [
                        'type' => 'object',
                        'required' => ['listing_id', 'relevance', 'confidence', 'evidence', 'reason'],
                        'properties' => [
                            'listing_id' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'relevance' => ['type' => 'string', 'enum' => ['direct', 'offering_specific', 'indirect', 'search_only', 'irrelevant', 'uncertain']],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'evidence' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'reason' => ['type' => 'string'],
                            'abstain' => ['type' => 'boolean'],
                            'associated_organization' => ['type' => ['string', 'null']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'investigations' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'required' => ['offering', 'keyword', 'question'],
                        'properties' => [
                            'offering' => ['type' => 'string'],
                            'keyword' => ['type' => 'string'],
                            'question' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Business-specific keyword classification schema. The AI returns a
     * relevance verdict and a stable classification for every candidate term,
     * which the deterministic layer then validates before anything reaches a
     * customer-facing report.
     *
     * @return array<string, mixed>
     */
    public static function keywordClassification(): array
    {
        return [
            'type' => 'object',
            'required' => ['rationale', 'classifications'],
            'properties' => [
                'rationale' => ['type' => 'string'],
                'classifications' => [
                    'type' => 'array',
                    'maxItems' => 40,
                    'items' => [
                        'type' => 'object',
                        'required' => ['id', 'classification', 'relevance', 'why_it_matters', 'supported_by', 'requires_confirmation', 'customer_need'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'classification' => [
                                'type' => 'string',
                                'enum' => [
                                    'acquisition',
                                    'informational',
                                    'own_brand',
                                    'competitor_brand',
                                    'product',
                                    'employment',
                                    'navigational',
                                    'unrelated',
                                    'candidate_service',
                                ],
                            ],
                            'relevance' => ['type' => 'string', 'enum' => ['relevant', 'candidate', 'irrelevant']],
                            'why_it_matters' => ['type' => 'string'],
                            'supported_by' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'requires_confirmation' => ['type' => 'boolean'],
                            'customer_need' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function growthPlan(): array
    {
        return [
            'type' => 'object',
            'required' => ['weeks'],
            'additionalProperties' => false,
            'properties' => [
                'weeks' => [
                    'type' => 'array',
                    'minItems' => 4,
                    'maxItems' => 4,
                    'items' => [
                        'type' => 'object',
                        'required' => ['week', 'title', 'actions'],
                        'additionalProperties' => false,
                        'properties' => [
                            'week' => ['type' => 'integer'],
                            'title' => ['type' => 'string'],
                            'actions' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 3,
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['opportunity_ref', 'action', 'owner', 'why'],
                                    'additionalProperties' => false,
                                    'properties' => [
                                        'opportunity_ref' => ['type' => 'string'],
                                        'action' => ['type' => 'string'],
                                        'owner' => ['type' => 'string', 'enum' => ['greplio_prepares', 'owner_confirms', 'owner_provides', 'greplio_monitors']],
                                        'why' => ['type' => 'string'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
