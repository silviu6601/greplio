<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Services\Greplio\CustomerIssues\Research\CuratedResearchProvider;
use App\Services\Greplio\CustomerIssues\Research\DataForSeoSerpResearchProvider;
use App\Services\Greplio\CustomerIssues\Research\OfficialGooglePolicyResearchProvider;

/**
 * Step 26A — periodic, trusted research collection.
 *
 * Greplio never browses the web per review. This service gathers the trusted
 * inputs for a playbook refresh from existing capabilities:
 * - official Google Business Profile / Maps policy (reused policy service),
 * - curated customer-experience / service-recovery research pages,
 * - optional DataForSEO SERP discovery (existing external search capability).
 */
class CustomerRecoveryResearchService
{
    public function __construct(
        private readonly OfficialGooglePolicyResearchProvider $officialPolicy,
        private readonly CuratedResearchProvider $curated,
        private readonly DataForSeoSerpResearchProvider $serp,
    ) {}

    /**
     * @return array{providers: array<int, string>, sources: array<int, array<string, mixed>>, gaps: array<int, string>, policy: array<string, mixed>}
     */
    public function collect(): array
    {
        $sources = [];
        $gaps = [];
        $providers = [];
        $policy = [];

        foreach ([$this->officialPolicy, $this->curated, $this->serp] as $provider) {
            if (! $provider->enabled()) {
                $gaps[] = 'Provider disabled or not configured: '.$provider->name();

                continue;
            }

            $providers[] = $provider->name();
            $result = $provider->collect();

            foreach ($result['sources'] ?? [] as $source) {
                $sources[] = $source;
            }

            foreach ($result['gaps'] ?? [] as $gap) {
                $gaps[] = $gap;
            }

            if ($provider === $this->officialPolicy) {
                $policy = $result;
            }
        }

        return [
            'providers' => $providers,
            'sources' => $sources,
            'gaps' => $gaps,
            'policy' => $policy,
        ];
    }
}
