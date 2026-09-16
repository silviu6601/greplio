<?php

namespace App\Services\Greplio\CustomerIssues\Research;

use App\Services\Greplio\GoogleReviewPolicySourceService;

/**
 * Step 26A — official Google Business Profile / Maps policy research.
 *
 * Reuses the existing Greplio policy-research capability instead of building a
 * crawler: GoogleReviewPolicySourceService already fetches the official policy
 * pages, caches them, falls back to a bundled policy pack and exposes only
 * sanitized, concise category summaries.
 */
class OfficialGooglePolicyResearchProvider implements CustomerRecoveryResearchProvider
{
    public function __construct(
        private readonly GoogleReviewPolicySourceService $policySources,
    ) {}

    public function name(): string
    {
        return 'official_google_policy';
    }

    public function enabled(): bool
    {
        return true;
    }

    /**
     * @return array{sources: array<int, array<string, mixed>>, gaps: array<int, string>, policy_snapshot_version: string|null, policy_source_status: string|null, policy_summaries: array<int, mixed>}
     */
    public function collect(): array
    {
        /*
         * Refresh the official pages first when Greplio's policy-research
         * capability is enabled, so the playbook digests current policy
         * rather than only a cached snapshot. Failures degrade to the cache or
         * the bundled policy pack.
         */
        if ($this->policySources->refreshEnabled()) {
            rescue(fn (): array => $this->policySources->refreshOfficialSources(), [], false);
        }

        $snapshot = $this->policySources->snapshot();

        $sources = [];
        foreach ($snapshot['policy_sources'] ?? [] as $source) {
            $sources[] = [
                'title' => $source['title'] ?? 'Google policy',
                'url' => $source['url'] ?? null,
                'source_type' => $source['source_type'] ?? 'official_google_policy',
                'published_at' => null,
                'checked_at' => $source['last_checked_at'] ?? null,
                'digest' => $source['version_hash'] ?? null,
                'excerpt' => null,
            ];
        }

        $gaps = [];
        if (($snapshot['policy_source_status'] ?? null) === 'static_fallback') {
            $gaps[] = 'Official Google policy pages were not fetched; the bundled policy pack was used.';
        }

        return [
            'sources' => $sources,
            'gaps' => $gaps,
            'policy_snapshot_version' => $snapshot['policy_snapshot_version'] ?? null,
            'policy_source_status' => $snapshot['policy_source_status'] ?? null,
            'policy_summaries' => array_values($this->policySources->safePolicySummaries()),
        ];
    }
}
