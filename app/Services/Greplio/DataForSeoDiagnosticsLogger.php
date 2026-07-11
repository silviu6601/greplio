<?php

namespace App\Services\Greplio;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DataForSeoDiagnosticsLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $event, array $context = []): void
    {
        Log::channel($this->channel())->info($event, $this->sanitizeContext($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function debug(string $event, array $context = []): void
    {
        if (! $this->debugEnabled()) {
            return;
        }

        Log::channel($this->channel())->debug($event, $this->sanitizeContext($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $event, array $context = []): void
    {
        Log::channel($this->channel())->warning($event, $this->sanitizeContext($context));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function sanitizeContext(array $context): array
    {
        return $this->sanitizeArray($context);
    }

    /**
     * @return array<string, mixed>
     */
    public function pingbackUrlSummary(?string $url): array
    {
        if (blank($url)) {
            return [
                'configured' => false,
                'id_placeholder_present' => false,
            ];
        }

        $url = (string) $url;

        return [
            'configured' => true,
            'scheme' => parse_url($url, PHP_URL_SCHEME),
            'host' => parse_url($url, PHP_URL_HOST),
            'path' => parse_url($url, PHP_URL_PATH),
            'id_placeholder_present' => str_contains($url, 'id=$id'),
            'token_redacted' => str_contains($url, 'token='),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function taskPostResponseSummary(array $response, ?string $extractedTaskId = null, ?string $extractedTaskIdSource = null): array
    {
        return [
            'status_code' => data_get($response, 'status_code'),
            'status_message' => data_get($response, 'status_message'),
            'tasks_count' => data_get($response, 'tasks_count') ?? count((array) data_get($response, 'tasks', [])),
            'tasks' => collect(data_get($response, 'tasks', []))
                ->filter(fn (mixed $task): bool => is_array($task))
                ->map(fn (array $task): array => [
                    'id' => data_get($task, 'id'),
                    'status_code' => data_get($task, 'status_code'),
                    'status_message' => data_get($task, 'status_message'),
                ])
                ->values()
                ->all(),
            'extracted_task_id' => $extractedTaskId,
            'extracted_task_id_source' => $extractedTaskIdSource,
        ];
    }

    public function redactedUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return $url;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return '[redacted-url]';
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        foreach ($query as $key => $value) {
            if ($this->sensitiveKey((string) $key)) {
                $query[$key] = '[redacted]';
            }
        }

        $rebuilt = '';
        $rebuilt .= isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $rebuilt .= $parts['host'] ?? '';
        $rebuilt .= $parts['path'] ?? '';

        if ($query !== []) {
            $rebuilt .= '?'.Arr::query($query);
        }

        return $rebuilt;
    }

    public function debugEnabled(): bool
    {
        return filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }

    public function channel(): string
    {
        return (string) config('services.dataforseo.log_channel', 'greplio_dataforseo');
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function sanitizeArray(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            $sanitized[$key] = $this->sanitizeValue((string) $key, $value);
        }

        return $sanitized;
    }

    private function sanitizeValue(string $key, mixed $value): mixed
    {
        if ($this->sensitiveKey($key)) {
            return '[redacted]';
        }

        if (is_string($value)) {
            return $this->sanitizeString($value);
        }

        if (is_array($value)) {
            return $this->sanitizeArray($this->truncateArray($value));
        }

        return $value;
    }

    private function sanitizeString(string $value): string
    {
        $redacted = $value;

        foreach ($this->configuredSecretValues() as $secretValue) {
            $redacted = str_replace($secretValue, '[redacted]', $redacted);
        }

        if (str_contains($redacted, '://') && str_contains($redacted, '?')) {
            $redacted = $this->redactedUrl($redacted) ?? '[redacted-url]';
        }

        if (strlen($redacted) > 500) {
            return substr($redacted, 0, 500).'... [truncated]';
        }

        return $redacted;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function truncateArray(array $value): array
    {
        if (count($value) <= 50) {
            return $value;
        }

        return array_slice($value, 0, 50, preserve_keys: true) + [
            '_truncated' => true,
            '_original_count' => count($value),
        ];
    }

    private function sensitiveKey(string $key): bool
    {
        return Str::of($key)->lower()->contains([
            'authorization',
            'cookie',
            'csrf',
            'session',
            'password',
            'secret',
            'token',
            'api_key',
            'apikey',
            'x-xsrf',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect([
            config('services.dataforseo.login'),
            config('services.dataforseo.password'),
            config('services.google.places_api_key'),
            config('services.google.maps_browser_key'),
            config('app.key'),
        ])
            ->filter(fn (mixed $value): bool => is_string($value) && filled($value) && strlen($value) >= 4)
            ->values()
            ->all();
    }
}
