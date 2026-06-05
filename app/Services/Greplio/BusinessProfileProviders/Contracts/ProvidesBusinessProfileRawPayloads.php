<?php

namespace App\Services\Greplio\BusinessProfileProviders\Contracts;

interface ProvidesBusinessProfileRawPayloads
{
    /**
     * @return array<string, mixed>|null
     */
    public function latestBusinessProfileTaskGetResponse(): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function latestBusinessProfileResult(): ?array;
}
