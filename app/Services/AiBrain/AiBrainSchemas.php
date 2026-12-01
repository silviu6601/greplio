<?php

namespace App\Services\AiBrain;

class AiBrainSchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function research(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'summary' => ['type' => 'string'],
                'no_change' => ['type' => 'boolean'],
                'findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'finding' => ['type' => 'string'],
                            'classification' => ['type' => 'string'],
                            'evidence_strength' => ['type' => 'string'],
                            'limitations' => ['type' => 'string'],
                            'source_urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['finding', 'classification', 'evidence_strength', 'limitations', 'source_urls'],
                    ],
                ],
                'proposed_knowledge' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'principles' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'statement' => ['type' => 'string'],
                                    'classification' => ['type' => 'string'],
                                    'source_urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                                'required' => ['statement', 'classification', 'source_urls'],
                            ],
                        ],
                        'limitations' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['title', 'principles', 'limitations'],
                ],
                'prompt_addendum' => ['type' => ['string', 'null']],
            ],
            'required' => ['summary', 'no_change', 'findings', 'proposed_knowledge', 'prompt_addendum'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reply(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
            ],
            'required' => ['reply'],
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
                'natural' => ['type' => 'boolean'],
                'specific' => ['type' => 'boolean'],
                'empathetic' => ['type' => 'boolean'],
                'privacy_safe' => ['type' => 'boolean'],
                'unsupported_commitments' => ['type' => 'boolean'],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['natural', 'specific', 'empathetic', 'privacy_safe', 'unsupported_commitments', 'notes'],
        ];
    }
}
