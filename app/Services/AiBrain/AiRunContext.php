<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use App\Models\AiExecution;
use Illuminate\Support\Str;
use Throwable;

/**
 * Remembers what the current request or job actually composed and sent, so each
 * execution row keeps an immutable snapshot of its configuration.
 */
class AiRunContext
{
    private array $prompts = [];

    /** What the last composition used; a retry reuses it without composing again. */
    private array $composition = [];

    /** @var array<int, array<string, mixed>> one entry per provider request, never overwritten */
    private array $attempts = [];

    public function composed(AiBrainPrompt $prompt, array $conditions): void
    {
        $this->composition = $this->prompts[(int) $prompt->getKey()] = [
            'task' => $prompt->key,
            'prompt_id' => $prompt->getKey(),
            'prompt_version' => $prompt->version,
            'prompt_checksum' => $prompt->checksum,
            'guardrail_version' => AiTaskGuardrails::VERSION,
            'guardrail_conditions' => $conditions,
        ];
    }

    /** @return array<string, mixed> what the last composition used */
    public function composition(): array
    {
        return $this->composition;
    }

    /** @return string the attempt identifier */
    public function requested(string $provider, string $model, array $parameters): string
    {
        $id = (string) Str::uuid();
        $this->attempts[] = ['attempt_id' => $id, 'started_at' => now()->toIso8601String(), ...$this->composition, 'sent_provider' => $provider, 'sent_model' => $model, ...$parameters];

        return $id;
    }

    public function finished(string $id, array $outcome): void
    {
        foreach ($this->attempts as $index => $attempt) {
            if ($attempt['attempt_id'] === $id) {
                $this->attempts[$index] = [...$attempt, ...$outcome, 'completed_at' => now()->toIso8601String()];
            }
        }
    }

    /**
     * Takes the requests this execution row accounts for, so another row cannot claim them.
     * The newest one is the row's configuration; earlier retries are listed with it.
     */
    public function snapshot(?int $promptId, ?string $provider, ?string $model): array
    {
        $mine = array_filter($this->attempts, fn (array $attempt): bool => $attempt['sent_provider'] === $provider && $attempt['sent_model'] === $model
            && ($promptId === null || ! isset($attempt['prompt_id']) || $attempt['prompt_id'] === $promptId));

        if ($mine === []) {
            return $this->prompts[(int) $promptId] ?? [];
        }
        $this->attempts = array_values(array_diff_key($this->attempts, $mine));
        $mine = array_values($mine);
        $primary = array_pop($mine);

        return ($this->prompts[(int) $promptId] ?? []) + $primary + ($mine === [] ? [] : ['earlier_attempts' => $mine]);
    }

    /**
     * Writes a history row for every provider call its caller did not record,
     * successes and failures alike, so no AI operation disappears from history.
     */
    public function flush(): void
    {
        foreach ($this->takeUnrecordedAttempts() as $attempt) {
            try {
                $failed = ($attempt['outcome'] ?? null) === 'failed';
                AiExecution::query()->create([
                    'ai_brain_prompt_id' => $attempt['prompt_id'] ?? null,
                    'operation' => $attempt['task'] ?? 'unidentified_task', 'provider' => $attempt['sent_provider'], 'model' => $attempt['sent_model'],
                    'status' => $failed ? 'failed' : 'success',
                    'input_summary' => ['configuration' => $attempt],
                    'duration_ms' => $attempt['duration_ms'] ?? null,
                    'input_tokens' => $attempt['input_tokens'] ?? null,
                    'output_tokens' => $attempt['output_tokens'] ?? null,
                    'estimated_cost' => $attempt['estimated_cost'] ?? null,
                    'cost_basis' => $failed
                        ? 'unavailable'
                        : ($attempt['estimated_cost'] !== null ? 'estimated_from_usage_tokens' : 'unavailable'),
                    'error_category' => $attempt['error_category'] ?? null,
                    'error_message' => $attempt['error_message'] ?? null,
                ]);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** @return array<int, array<string, mixed>> provider calls no caller recorded */
    private function takeUnrecordedAttempts(): array
    {
        $unrecorded = array_filter(
            $this->attempts,
            fn (array $attempt): bool => in_array($attempt['outcome'] ?? null, ['answered', 'failed'], true),
        );
        $this->attempts = array_values(array_diff_key($this->attempts, $unrecorded));

        return array_values($unrecorded);
    }
}
