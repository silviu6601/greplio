<?php

namespace App\Services\GoogleBusiness;

use RuntimeException;

/**
 * Customer-safe bundle.social failure. Provider payloads never leak to the UI.
 */
class BundleSocialException extends RuntimeException
{
    public function __construct(
        public readonly ?int $status = null,
        string $message = 'Google connection is unavailable right now.',
    ) {
        parent::__construct($message);
    }
}
