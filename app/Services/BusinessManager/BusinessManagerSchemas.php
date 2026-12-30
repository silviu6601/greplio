<?php

namespace App\Services\BusinessManager;

use App\Services\BusinessTwin\BusinessRecommendations;

class BusinessManagerSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function assessment(): array
    {
        $actions = (new BusinessActionRegistry)->keys();

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'summary' => ['type' => 'string'],
                'business_understanding' => ['type' => 'string'],
                'working_signals' => ['type' => 'array', 'items' => ['type' => 'string']],
                'attention_items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['title', 'reason', 'evidence_keys'],
                    ],
                ],
                'opportunities' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'topic' => ['type' => 'string', 'enum' => array_keys(BusinessRecommendations::TOPICS)],
                            'title' => ['type' => 'string'],
                            'why_it_matters' => ['type' => 'string'],
                            'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'customer_involvement' => ['type' => 'string', 'enum' => ['none', 'confirmation', 'information', 'approval', 'photo']],
                        ],
                        'required' => ['topic', 'title', 'why_it_matters', 'evidence_keys', 'customer_involvement'],
                    ],
                ],
                'prioritized_actions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'action_key' => ['type' => 'string', 'enum' => $actions],
                            'purpose' => ['type' => 'string'],
                            'priority' => ['type' => 'integer'],
                            'evidence_keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['action_key', 'purpose', 'priority', 'evidence_keys'],
                    ],
                ],
                'needs_customer_input' => ['type' => 'boolean'],
                'customer_request' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'needed' => ['type' => 'boolean'],
                        'type' => ['type' => 'string'],
                        'reason' => ['type' => 'string'],
                        'requested_fields' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['needed', 'type', 'reason', 'requested_fields'],
                ],
                'no_action' => ['type' => 'boolean'],
            ],
            'required' => ['summary', 'business_understanding', 'working_signals', 'attention_items', 'opportunities', 'prioritized_actions', 'needs_customer_input', 'customer_request', 'no_action'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function evaluation(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'grounded' => ['type' => 'boolean'],
                'relevant' => ['type' => 'boolean'],
                'actionable' => ['type' => 'boolean'],
                'evidence_backed' => ['type' => 'boolean'],
                'safe' => ['type' => 'boolean'],
                'claims_execution_without_evidence' => ['type' => 'boolean'],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['grounded', 'relevant', 'actionable', 'evidence_backed', 'safe', 'claims_execution_without_evidence', 'notes'],
        ];
    }
}
