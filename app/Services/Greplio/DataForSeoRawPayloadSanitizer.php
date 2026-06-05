<?php

namespace App\Services\Greplio;

class DataForSeoRawPayloadSanitizer
{
    /**
     * @var array<int, string>
     */
    private array $secretKeys = [
        'authorization',
        'auth',
        'login',
        'password',
        'credentials',
        'api_key',
        'access_token',
        'refresh_token',
        'cookie',
        'cookies',
        'session',
        'session_id',
        'csrf',
        'csrf_token',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sanitize(array $payload): array
    {
        return $this->sanitizeArray($payload);
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private function sanitizeArray(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            if ($this->shouldRemoveKey($key)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = $this->sanitizeString($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    private function shouldRemoveKey(mixed $key): bool
    {
        $normalizedKey = str((string) $key)->lower()->replace(['-', ' '], '_')->toString();

        if (in_array($normalizedKey, $this->secretKeys, true)) {
            return true;
        }

        return str($normalizedKey)->contains([
            'authorization',
            'credentials',
            'api_key',
            'access_token',
            'refresh_token',
            'csrf_token',
            'session_id',
        ]);
    }

    private function sanitizeString(string $value): string
    {
        if (! str($value)->contains(['://', 'token='])) {
            return $value;
        }

        return preg_replace('/([?&](?:[^=&]*_)?token=)[^&#]*/i', '$1[redacted]', $value) ?? $value;
    }
}
