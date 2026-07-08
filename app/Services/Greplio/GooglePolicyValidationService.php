<?php

namespace App\Services\Greplio;

class GooglePolicyValidationService
{
    public function __construct(
        private GoogleReviewPolicySourceService $policySourceService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function currentSnapshot(): array
    {
        return $this->policySourceService->snapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function refresh(bool $dryRun = false, bool $force = false): array
    {
        return $this->policySourceService->refreshOfficialSources($dryRun, $force);
    }
}
