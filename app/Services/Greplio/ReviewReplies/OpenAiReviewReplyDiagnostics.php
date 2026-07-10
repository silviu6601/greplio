<?php

namespace App\Services\Greplio\ReviewReplies;

use Illuminate\Http\Client\ConnectionException;
use Stringable;
use Throwable;

class OpenAiReviewReplyDiagnostics
{
    public function apiKey(): ?string
    {
        $greplioApiKey = config('services.greplio.openai_api_key');

        if (filled($greplioApiKey)) {
            return (string) $greplioApiKey;
        }

        $fallbackApiKey = config('services.openai.api_key');

        return filled($fallbackApiKey) ? (string) $fallbackApiKey : null;
    }

    public function model(): ?string
    {
        $model = config('services.greplio.openai_reply_model');

        return filled($model) ? (string) $model : null;
    }

    public function baseUrl(): string
    {
        return rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/');
    }

    public function endpoint(string $path): string
    {
        return $this->baseUrl().$path;
    }

    public function redactedBaseUrl(): string
    {
        $parts = parse_url($this->baseUrl());

        if (! is_array($parts) || ! isset($parts['host'])) {
            return 'invalid-url';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.$parts['host'].$port.'/[redacted]';
    }

    /**
     * @return array{ai_enabled: bool, configured_provider: string, has_api_key: bool, has_model: bool, model: string, base_url: string, prompt_version: string, reasoning_effort: string, max_output_tokens: ?int, deprecated_max_length_present: bool, deprecated_max_length_used: bool}
     */
    public function safeConfig(): array
    {
        return [
            'ai_enabled' => (bool) config('services.greplio.ai_reply_drafts_enabled', false),
            'configured_provider' => (string) config('services.greplio.reply_draft_provider', 'rule_based'),
            'has_api_key' => filled($this->apiKey()),
            'has_model' => filled($this->model()),
            'model' => $this->model() ?? 'not_configured',
            'base_url' => $this->redactedBaseUrl(),
            'prompt_version' => (string) config('services.greplio.ai_reply_prompt_version', 'v1'),
            'reasoning_effort' => (string) config('services.greplio.openai_reply_reasoning_effort', 'low'),
            'max_output_tokens' => filled(config('services.greplio.openai_reply_max_output_tokens')) ? (int) config('services.greplio.openai_reply_max_output_tokens') : null,
            'deprecated_max_length_present' => config('services.greplio.ai_reply_max_length') !== null,
            'deprecated_max_length_used' => false,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, string|null>  $headers
     * @return array{failure_reason: string, status: int, error_code: ?string, error_type: ?string, safe_message: ?string, retry_after: ?string, retryable: bool, message_classification: string}
     */
    public function failureDiagnostics(int $status, ?array $payload, array $headers = []): array
    {
        $errorCode = data_get($payload, 'error.code');
        $errorType = data_get($payload, 'error.type');
        $errorMessage = data_get($payload, 'error.message');
        $classification = $this->classifyStatusFailure(
            $status,
            is_string($errorCode) ? $errorCode : null,
            is_string($errorType) ? $errorType : null,
            is_string($errorMessage) ? $errorMessage : null,
        );

        return [
            'failure_reason' => $classification['failure_reason'],
            'status' => $status,
            'error_code' => is_string($errorCode) ? $this->safeErrorCode($errorCode) : null,
            'error_type' => is_string($errorType) ? $this->safeErrorCode($errorType) : null,
            'safe_message' => is_string($errorMessage) ? $this->safeErrorMessage($errorMessage) : null,
            'retry_after' => $this->safeRetryAfter($headers['retry-after'] ?? $headers['Retry-After'] ?? null),
            'retryable' => $classification['retryable'],
            'message_classification' => $classification['message_classification'],
        ];
    }

    /**
     * @return array{failure_reason: string, status: null, error_code: null, error_type: null, safe_message: ?string}
     */
    public function exceptionDiagnostics(Throwable $exception): array
    {
        $reason = $exception instanceof ConnectionException
            ? $this->connectionFailureReason($exception)
            : 'openai_unknown_error';

        return [
            'failure_reason' => $reason,
            'status' => null,
            'error_code' => null,
            'error_type' => null,
            'safe_message' => $this->safeErrorMessage($exception->getMessage()),
        ];
    }

    public function fallbackReasonForStatus(int $status): string
    {
        return match (true) {
            $status === 400 => 'openai_400_bad_request',
            $status === 401 => 'openai_401_auth',
            $status === 403 => 'openai_403_forbidden',
            $status === 404 => 'openai_404_model_not_found',
            $status === 422 => 'openai_422_validation_error',
            $status === 429 => 'openai_429_rate_limit',
            $status >= 500 => 'openai_5xx',
            default => 'openai_unknown_error',
        };
    }

    /**
     * @return array{failure_reason: string, retryable: bool, message_classification: string}
     */
    public function classifyStatusFailure(int $status, ?string $errorCode = null, ?string $errorType = null, ?string $errorMessage = null): array
    {
        if ($status !== 429) {
            return [
                'failure_reason' => $this->fallbackReasonForStatus($status),
                'retryable' => $status >= 500,
                'message_classification' => $this->fallbackReasonForStatus($status),
            ];
        }

        $haystack = str($errorCode.' '.$errorType.' '.$errorMessage)->lower();

        if ($haystack->contains('insufficient_quota')) {
            return [
                'failure_reason' => 'openai_429_insufficient_quota',
                'retryable' => false,
                'message_classification' => 'insufficient_quota',
            ];
        }

        if ($haystack->contains(['billing', 'usage limit', 'monthly spend', 'monthly budget', 'maximum monthly', 'run out of credits', 'consumed all your credits'])) {
            return [
                'failure_reason' => 'openai_429_billing_limit',
                'retryable' => false,
                'message_classification' => 'billing_limit',
            ];
        }

        if ($haystack->contains(['rate_limit', 'rate limit', 'too many requests', 'requests per', 'tokens per'])) {
            return [
                'failure_reason' => 'openai_429_rate_limit',
                'retryable' => true,
                'message_classification' => 'rate_limit',
            ];
        }

        if ($haystack->contains('quota')) {
            return [
                'failure_reason' => 'openai_429_insufficient_quota',
                'retryable' => false,
                'message_classification' => 'insufficient_quota',
            ];
        }

        return [
            'failure_reason' => 'openai_429_unknown',
            'retryable' => true,
            'message_classification' => 'unknown_429',
        ];
    }

    public function connectionFailureReason(ConnectionException $exception): string
    {
        $message = str($exception->getMessage())->lower();

        if ($message->contains(['timeout', 'timed out', 'cURL error 28'])) {
            return 'openai_timeout';
        }

        return 'openai_network_error';
    }

    public function safeErrorCode(string|Stringable $value): string
    {
        return str((string) $value)
            ->replaceMatches('/[^a-zA-Z0-9_.:-]/', '')
            ->limit(80, '')
            ->toString();
    }

    public function safeErrorMessage(string|Stringable $value): string
    {
        $message = (string) $value;
        $message = preg_replace('/sk-[a-zA-Z0-9_\-]+/', '[redacted-api-key]', $message) ?? $message;
        $message = preg_replace('/Bearer\s+[a-zA-Z0-9._\-]+/i', 'Bearer [redacted]', $message) ?? $message;
        $message = preg_replace('/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|cookie|session[_-]?id|csrf[_-]?token|password)\s*[:=]\s*\S+/i', '$1=[redacted]', $message) ?? $message;
        $message = preg_replace('/([?&](?:token|access_token|refresh_token|api_key|session|session_id|csrf|csrf_token)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        $message = preg_replace('/\s+/', ' ', $message) ?? $message;

        return trim(str($message)->limit(200, '')->toString());
    }

    public function safeRetryAfter(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return str($value)
            ->replaceMatches('/[^a-zA-Z0-9,.:+\- ]/', '')
            ->limit(80, '')
            ->trim()
            ->toString();
    }
}
