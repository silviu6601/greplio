<?php

namespace App\Console\Commands;

use App\Services\Greplio\ReviewReplies\OpenAiReviewReplyDiagnostics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

#[Signature('greplio:doctor-ai-reply {--live : Make a tiny live OpenAI Responses API call.}')]
#[Description('Diagnose Greplio AI reply draft configuration without printing secrets.')]
class GreplioDoctorAiReplyCommand extends Command
{
    public function handle(OpenAiReviewReplyDiagnostics $diagnostics): int
    {
        $config = $diagnostics->safeConfig();

        $this->line('ai_enabled: '.($config['ai_enabled'] ? 'yes' : 'no'));
        $this->line('configured_provider: '.$config['configured_provider']);
        $this->line('has_api_key: '.($config['has_api_key'] ? 'yes' : 'no'));
        $this->line('has_model: '.($config['has_model'] ? 'yes' : 'no'));
        $this->line('model: '.$config['model']);
        $this->line('base_url: '.$config['base_url']);
        $this->line('prompt_version: '.$config['prompt_version']);
        $this->line('reasoning_effort: '.$config['reasoning_effort']);
        $this->line('max_output_tokens: '.json_encode($config['max_output_tokens'], JSON_THROW_ON_ERROR));
        $this->line('deprecated_max_length_present: '.($config['deprecated_max_length_present'] ? 'yes' : 'no'));
        $this->line('deprecated_max_length_used: no');

        if (! (bool) $this->option('live')) {
            $this->line('live_check: skipped');

            return self::SUCCESS;
        }

        if (! $config['ai_enabled'] || ! $config['has_api_key'] || ! $config['has_model']) {
            $this->line('live_check: skipped_missing_config');
            $this->line('Fallback reason: openai_missing_config');

            return self::FAILURE;
        }

        try {
            $response = Http::withToken((string) $diagnostics->apiKey())
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($diagnostics->endpoint('/responses'), [
                    'model' => $diagnostics->model(),
                    'input' => 'Return only: ok',
                    'reasoning' => [
                        'effort' => $this->reasoningEffort(),
                    ],
                    'max_output_tokens' => $this->liveMaxOutputTokens(),
                ]);

            $payload = $response->json();
            $payload = is_array($payload) ? $payload : null;

            if ($response->failed()) {
                $failure = $diagnostics->failureDiagnostics($response->status(), $payload);
                $this->printFailure($failure);

                return self::FAILURE;
            }

            if ($this->extractText($payload) === '') {
                $this->printFailure([
                    'failure_reason' => 'openai_empty_response',
                    'status' => $response->status(),
                    'error_code' => null,
                    'safe_message' => 'OpenAI returned an empty text response.',
                ]);

                return self::FAILURE;
            }
        } catch (ConnectionException $exception) {
            $this->printFailure($diagnostics->exceptionDiagnostics($exception));

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->printFailure($diagnostics->exceptionDiagnostics($exception));

            return self::FAILURE;
        }

        $this->line('live_check: ok');

        return self::SUCCESS;
    }

    private function liveMaxOutputTokens(): int
    {
        return max(64, min(6000, (int) config('services.greplio.openai_doctor_max_output_tokens', 64)));
    }

    private function reasoningEffort(): string
    {
        $effort = str((string) config('services.greplio.openai_reply_reasoning_effort', 'low'))
            ->lower()
            ->toString();

        return in_array($effort, ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'], true)
            ? $effort
            : 'low';
    }

    /**
     * @param  array{failure_reason: string, status: ?int, error_code: ?string, safe_message: ?string}  $failure
     */
    private function printFailure(array $failure): void
    {
        $this->line('live_check: failed');
        $this->line('Fallback reason: '.$failure['failure_reason']);
        $this->line('OpenAI status: '.($failure['status'] ?: 'unknown'));
        $this->line('OpenAI error code: '.($failure['error_code'] ?: 'unknown'));
        $this->line('OpenAI safe message: '.($failure['safe_message'] ?: 'unknown'));
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractText(?array $payload): string
    {
        $outputText = data_get($payload, 'output_text');

        if (is_string($outputText) && trim($outputText) !== '') {
            return trim($outputText);
        }

        foreach ((array) data_get($payload, 'output', []) as $output) {
            foreach ((array) data_get($output, 'content', []) as $content) {
                $text = data_get($content, 'text');

                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }

                $textValue = data_get($content, 'text.value');

                if (is_string($textValue) && trim($textValue) !== '') {
                    return trim($textValue);
                }
            }
        }

        $chatCompletionText = data_get($payload, 'choices.0.message.content');

        if (is_string($chatCompletionText) && trim($chatCompletionText) !== '') {
            return trim($chatCompletionText);
        }

        return '';
    }
}
