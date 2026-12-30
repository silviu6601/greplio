<?php

namespace App\Services\AiBrain;

use RuntimeException;
use Throwable;

class AiBrainException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        ?Throwable $previous = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The provider refused the request before doing any work, so nothing was billed. */
    public function rejectedByProvider(): bool
    {
        return in_array($this->httpStatus, [400, 401, 402, 403, 404, 422, 429], true);
    }
}
