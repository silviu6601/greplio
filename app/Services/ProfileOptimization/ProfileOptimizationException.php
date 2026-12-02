<?php

namespace App\Services\ProfileOptimization;

use RuntimeException;

class ProfileOptimizationException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        public readonly ?int $providerStatus = null,
    ) {
        parent::__construct($message);
    }
}
