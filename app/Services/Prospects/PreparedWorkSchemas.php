<?php

namespace App\Services\Prospects;

class PreparedWorkSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function generation(): array
    {
        return [
            'type' => 'object',
            'required' => ['description', 'services', 'categories', 'attributes', 'google_posts', 'photo_shot_list', 'review_growth_plan', 'confirmation_requests', 'no_material_content', 'rationale'],
            'properties' => [
                'no_material_content' => ['type' => 'boolean'],
                'description' => [
                    'type' => 'object',
                    'required' => ['text', 'status', 'evidence'],
                    'properties' => [
                        'text' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => ['ready_for_approval', 'needs_confirmation']],
                        'evidence' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
                'services' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'required' => ['name', 'description', 'status'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'status' => ['type' => 'string', 'enum' => ['ready_for_approval', 'needs_confirmation']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'categories' => [
                    'type' => 'object',
                    'required' => ['primary', 'secondary'],
                    'properties' => [
                        'primary' => ['type' => ['string', 'null']],
                        'secondary' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'additionalProperties' => false,
                ],
                'attributes' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => [
                        'type' => 'object',
                        'required' => ['name', 'value', 'status'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'value' => ['type' => 'boolean'],
                            'status' => ['type' => 'string', 'enum' => ['ready_for_approval', 'needs_confirmation']],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'google_posts' => [
                    'type' => 'array',
                    'maxItems' => 3,
                    'items' => [
                        'type' => 'object',
                        'required' => ['title', 'body', 'status'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'body' => ['type' => 'string'],
                            'status' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'photo_shot_list' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => ['type' => 'string'],
                ],
                'review_growth_plan' => [
                    'type' => 'object',
                    'required' => ['steps', 'status'],
                    'properties' => [
                        'steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'status' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
                'confirmation_requests' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'required' => ['topic', 'question'],
                        'properties' => [
                            'topic' => ['type' => 'string'],
                            'question' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'rationale' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ];
    }
}
