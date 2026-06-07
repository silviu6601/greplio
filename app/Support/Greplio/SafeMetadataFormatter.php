<?php

namespace App\Support\Greplio;

use JsonException;
use Stringable;

class SafeMetadataFormatter
{
    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const SENSITIVE_KEYS = [
        'authorization',
        'auth',
        'password',
        'token',
        'secret',
        'cookie',
        'csrf',
        'session',
        'api_key',
        'apikey',
        'access_token',
        'refresh_token',
    ];

    private const SENSITIVE_QUERY_PARAMS = [
        'token',
        'api_key',
        'access_token',
    ];

    public static function format(mixed $state): string
    {
        if ($state === null || $state === '') {
            return '-';
        }

        if ($state instanceof Stringable) {
            $state = (string) $state;
        }

        if (is_string($state)) {
            return self::formatString($state);
        }

        if (is_array($state) || is_object($state)) {
            return self::jsonOrFallback(self::redact($state));
        }

        if (is_bool($state)) {
            return $state ? 'true' : 'false';
        }

        if (is_int($state) || is_float($state)) {
            return (string) $state;
        }

        return self::jsonOrFallback(self::redact($state));
    }

    private static function formatString(string $state): string
    {
        if (trim($state) === '') {
            return '-';
        }

        try {
            $decoded = json_decode($state, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($decoded)) {
                return self::jsonOrFallback(self::redact($decoded));
            }

            return self::format($decoded);
        } catch (JsonException) {
            return self::redactUrlQueryParams($state);
        }
    }

    private static function jsonOrFallback(mixed $state): string
    {
        try {
            return json_encode($state, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::safeScalarString($state);
        }
    }

    private static function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $redacted[$key] = '[redacted]';

                    continue;
                }

                $redacted[$key] = self::redact($item);
            }

            return $redacted;
        }

        if (is_object($value)) {
            return self::redact(get_object_vars($value));
        }

        if (is_string($value)) {
            return self::redactUrlQueryParams($value);
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);

        return in_array($key, self::SENSITIVE_KEYS, true)
            || str_contains($key, 'token')
            || str_contains($key, 'password')
            || str_contains($key, 'secret')
            || str_contains($key, 'cookie')
            || str_contains($key, 'csrf')
            || str_contains($key, 'session');
    }

    private static function redactUrlQueryParams(string $value): string
    {
        foreach (self::SENSITIVE_QUERY_PARAMS as $param) {
            $value = preg_replace('/([?&]'.preg_quote($param, '/').'=)[^&#\s]*/i', '$1[redacted]', $value) ?? $value;
        }

        return $value;
    }

    private static function safeScalarString(mixed $state): string
    {
        if ($state instanceof Stringable) {
            return (string) $state;
        }

        if (is_scalar($state)) {
            return is_bool($state) ? ($state ? 'true' : 'false') : (string) $state;
        }

        return '-';
    }
}
