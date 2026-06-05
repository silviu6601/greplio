<?php

namespace App\Services\Greplio\ReviewReplies\Contracts;

use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationInput;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationResult;

interface ReviewReplyGeneratorInterface
{
    public function providerSlug(): string;

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult;
}
