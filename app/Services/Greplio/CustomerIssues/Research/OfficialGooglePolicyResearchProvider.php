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
        $refresh = null;

        /*
         * Refresh the official pages first when Greplio's policy-research
         * capability is enabled, so the playbook digests current policy
         * rather than only a cached snapshot. Failures degrade to the cache or
         * the bundled policy pack.
         */
        if ($this->policySources->refreshEnabled()) {
            $refresh = rescue(fn (): array => $this->policySources->refreshOfficialSources(), null, false);
        }

        $snapshot = $this->policySources->snapshot();

        /*
         * Per-source fetch outcome for this refresh: an official source that
         * could not be fetched must be visible in the playbook manifest instead
         * of silently falling back to the bundled pack.
         */
        $fetchStatus = [];
        foreach ((array) data_get($refresh, 'sources', []) as $source) {
            $url = (string) ($source['url'] ?? '');
            if ($url === '') {
                continue;
            }

            $fetchStatus[$url] = [
                'http_status' => data_get($source, 'metadata.http_status'),
                'fetched_at' => $source['last_checked_at'] ?? null,
                'digest' => $source['version_hash'] ?? null,
                'source' => data_get($source, 'metadata.source'),
            ];
        }

        $sources = [];
        foreach ($snapshot['policy_sources'] ?? [] as $source) {
            $url = (string) ($source['url'] ?? '');
            $status = $fetchStatus[$url] ?? [];

            $sources[] = [
                'title' => $source['title'] ?? 'Google policy',
                'url' => $url === '' ? null : $url,
                'source_type' => $source['source_type'] ?? 'official_google_policy',
                'published_at' => null,
                'checked_at' => $status['fetched_at'] ?? ($source['last_checked_at'] ?? null),
                'http_status' => $status['http_status'] ?? null,
                'digest' => $status['digest'] ?? ($source['version_hash'] ?? null),
                'excerpt' => null,
            ];
        }

        $gaps = [];
        if (is_array($refresh) && (int) ($refresh['failed'] ?? 0) > 0) {
            $gaps[] = (int) $refresh['failed'].' official Google policy source(s) could not be fetched; the cached or bundled policy pack was used for them.';
        }

        if (($snapshot['policy_source_status'] ?? null) === 'static_fallback') {
            $gaps[] = 'Official Google policy pages were not fetched; the bundled policy pack was used.';
        }

        return [
            'sources' => $sources,
            'gaps' => $gaps,
            'policy_snapshot_version' => $snapshot['policy_snapshot_version'] ?? null,
            'policy_source_status' => $snapshot['policy_source_status'] ?? null,
            'policy_summaries' => array_values($this->policySources->safePolicySummaries()),
            'refresh' => $refresh === null ? null : [
                'refreshed' => $refresh['refreshed'] ?? 0,
                'failed' => $refresh['failed'] ?? 0,
                'source_status' => $fetchStatus,
            ],
        ];
    }
}
