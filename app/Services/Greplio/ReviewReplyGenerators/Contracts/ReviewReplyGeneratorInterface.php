<?php

namespace App\Services\Greplio\ReviewReplyGenerators\Contracts;

use App\Models\Review;

interface ReviewReplyGeneratorInterface
{
    public function generatorSlug(): string;

    /**
     * @param  array<string, mixed>  $context
     */
    public function generate(Review $review, array $context = []): string;
}
