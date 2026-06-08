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
     * @return array{ai_enabled: bool, configured_provider: string, has_api_key: bool, has_model: bool, model: string, base_url: string, prompt_version: string, max_length: int}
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
            'max_length' => (int) config('services.greplio.ai_reply_max_length', 900),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array{failure_reason: string, status: int, error_code: ?string, error_type: ?string, safe_message: ?string}
     */
    public function failureDiagnostics(int $status, ?array $payload): array
    {
        $errorCode = data_get($payload, 'error.code');
        $errorType = data_get($payload, 'error.type');
        $errorMessage = data_get($payload, 'error.message');

        return [
            'failure_reason' => $this->fallbackReasonForStatus($status),
            'status' => $status,
            'error_code' => is_string($errorCode) ? $this->safeErrorCode($errorCode) : null,
            'error_type' => is_string($errorType) ? $this->safeErrorCode($errorType) : null,
            'safe_message' => is_string($errorMessage) ? $this->safeErrorMessage($errorMessage) : null,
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
}
