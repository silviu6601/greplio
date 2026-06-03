<?php

namespace App\Services\Greplio\ReviewProviders\Contracts;

interface ProvidesReviewSyncMetadata
{
    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array;
}
