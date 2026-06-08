<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Models\Review;

interface ReviewReportabilityAnalyzerInterface
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function analyze(Review $review, array $context = []): array;
}
