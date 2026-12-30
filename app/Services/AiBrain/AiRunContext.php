<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;

/**
 * Remembers what the current request or job actually composed and sent, so each
 * execution row keeps an immutable snapshot of its configuration.
 */
class AiRunContext
{
    private array $prompts = [];

    private array $requests = [];

    public function composed(AiBrainPrompt $prompt, array $conditions): void
    {
        $this->prompts[(int) $prompt->getKey()] = [
            'task' => $prompt->key,
            'prompt_id' => $prompt->getKey(),
            'prompt_version' => $prompt->version,
            'prompt_checksum' => $prompt->checksum,
            'guardrail_version' => AiTaskGuardrails::VERSION,
            'guardrail_conditions' => $conditions,
        ];
    }

    public function requested(string $provider, string $model, array $parameters): void
    {
        $this->requests["{$provider}/{$model}"] = ['sent_provider' => $provider, 'sent_model' => $model, ...$parameters];
    }

    public function snapshot(?int $promptId, ?string $provider, ?string $model): array
    {
        return [
            ...($this->prompts[(int) $promptId] ?? []),
            ...($this->requests["{$provider}/{$model}"] ?? []),
        ];
    }
}
