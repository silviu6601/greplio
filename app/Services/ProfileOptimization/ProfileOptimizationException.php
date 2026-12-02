<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiCostReservation;
use RuntimeException;
use Throwable;

class ProfileOptimizationException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        public readonly ?int $providerStatus = null,
        public readonly ?AiCostReservation $reservation = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
