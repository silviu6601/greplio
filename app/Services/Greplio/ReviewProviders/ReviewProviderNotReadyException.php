<?php

namespace App\Services\Greplio\ReviewProviders;

use RuntimeException;

class ReviewProviderNotReadyException extends RuntimeException
{
    public function __construct(
        public readonly ?string $taskId = null,
        string $message = 'Review provider task is not ready yet.',
    ) {
        parent::__construct($message);
    }
}
