<?php

namespace App\Services\Greplio\LocalVisibility;

use RuntimeException;

/**
 * Safe provider exception for local visibility scans.
 *
 * errorClass is a stable, customer-safe classifier (provider_error /
 * timeout / malformed / invalid_credentials / configuration) that business
 * code can persist without exposing provider internals, request IDs, or
 * secrets.
 */
class LocalVisibilityProviderException extends RuntimeException
{
    public function __construct(
        public readonly string $errorClass,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function provider(string $message): self
    {
        return new self('provider_error', $message);
    }

    public static function malformed(string $message): self
    {
        return new self('malformed', $message);
    }

    public static function configuration(string $message): self
    {
        return new self('configuration', $message);
    }
}
