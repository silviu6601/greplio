<?php

namespace App\Services\Greplio\ReviewProviders\Contracts;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;

interface ReviewProviderInterface
{
    public function providerSlug(): string;

    public function supportsReplyPublishing(): bool;

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function fetchReviews(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array;
}
