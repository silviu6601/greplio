<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiCostReservation;
use App\Services\AiBrain\AiProviderResult;

class ProfileAnalysisResult
{
    /**
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $output
     */
    public function __construct(
        public readonly array $comparison,
        public readonly array $output,
        public readonly AiProviderResult $providerResult,
        public readonly AiCostReservation $reservation,
    ) {}
}
