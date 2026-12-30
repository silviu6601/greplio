<?php

namespace App\Services\AiBrain;

/** The configuration one execution of a task runs with. */
class AiTaskConfig
{
    public function __construct(
        public readonly string $key,
        public readonly string $provider,
        public readonly ?string $model,
        private readonly array $settings,
        public readonly string $source,
        private readonly string $defaultThinking = 'enabled',
    ) {}

    /** 'enabled' or 'disabled' */
    public function thinking(): string
    {
        return $this->settings['thinking'] ?? $this->defaultThinking;
    }

    public function tokens(int $default): int
    {
        return (int) ($this->settings['max_output_tokens'] ?? $default);
    }

    public function effort(?string $default): ?string
    {
        return $this->settings['reasoning_effort'] ?? $default;
    }
}
