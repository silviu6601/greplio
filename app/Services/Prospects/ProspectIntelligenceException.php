<?php

namespace App\Services\Prospects;

use RuntimeException;

class ProspectIntelligenceException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        public readonly ?int $providerStatus = null,
    ) {
        parent::__construct($message);
    }
}
