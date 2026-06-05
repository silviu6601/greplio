<?php

namespace App\Services\Greplio\ReviewProviders\Contracts;

interface ProvidesReviewRawPayloads
{
    /**
     * @return array<string, mixed>|null
     */
    public function latestReviewTaskGetResponse(): ?array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latestReviewResultSummaries(): array;
}
