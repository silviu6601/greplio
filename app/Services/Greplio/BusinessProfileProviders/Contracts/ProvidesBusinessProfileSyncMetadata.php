<?php

namespace App\Services\Greplio\BusinessProfileProviders\Contracts;

interface ProvidesBusinessProfileSyncMetadata
{
    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array;
}
