<?php

namespace App\Services\Greplio;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class GoogleReviewPolicySourceService
{
    private const CACHE_KEY = 'greplio.google_review_policy_sources.v1';

    private const STATIC_POLICY_PACK_VERSION = 'static-google-review-policy-pack:v2';

    /**
     * @return array<int, array<string, mixed>>
     */
    public function sources(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $this->mergeCachedWithBundled($cached);
        }

        return $this->bundledSources();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $sources = $this->sources();
        $lastCheckedAt = collect($sources)
            ->pluck('last_checked_at')
            ->filter()
            ->map(fn (string $date): ?Carbon => rescue(fn (): Carbon => Carbon::parse($date), null, false))
            ->filter()
            ->max();
        $hasOfficialCache = collect($sources)->contains(fn (array $source): bool => ($source['metadata']['source'] ?? null) === 'official_google_fetch');
        $sourceStatus = match (true) {
            $hasOfficialCache && $lastCheckedAt instanceof Carbon && ! $this->isStale($lastCheckedAt) => 'live_cached',
            $hasOfficialCache => 'stale_cached',
            default => 'static_fallback',
        };

        return [
            'policy_snapshot_version' => $this->policySourceVersion(),
            'policy_last_checked_at' => $lastCheckedAt?->toISOString(),
            'policy_source_status' => $sourceStatus,
            'policy_sources' => collect($sources)->map(fn (array $source): array => Arr::only($source, ['title', 'url', 'source_type', 'last_checked_at', 'version_hash']))->values()->all(),
            'policy_categories' => array_keys($this->safePolicySummaries()),
            'stale' => $sourceStatus === 'stale_cached',
            'fallback' => $sourceStatus === 'static_fallback',
            'warnings' => array_values(array_filter([
                $sourceStatus === 'stale_cached' ? 'Policy cache may be stale - refresh recommended.' : null,
                $sourceStatus === 'static_fallback' ? 'Using fallback policy pack.' : null,
            ])),
        ];
    }

    /**
     * @return array{refreshed: int, skipped: bool, failed: int, sources: array<int, array<string, mixed>>, policy_hash: string, source_status: string, warnings: array<int, string>, dry_run: bool}
     */
    public function refreshOfficialSources(bool $dryRun = false, bool $force = false): array
    {
        if (! $force && ! $this->refreshEnabled()) {
            $snapshot = $this->snapshot();

            return [
                'refreshed' => 0,
                'skipped' => true,
                'failed' => 0,
                'sources' => $this->sources(),
                'policy_hash' => $snapshot['policy_snapshot_version'],
                'source_status' => $snapshot['policy_source_status'],
                'warnings' => $snapshot['warnings'],
                'dry_run' => $dryRun,
            ];
        }

        $sources = [];
        $refreshed = 0;
        $failed = 0;

        foreach ($this->bundledSources() as $source) {
            try {
                $response = Http::accept('text/html')
                    ->connectTimeout(5)
                    ->timeout(15)
                    ->get($source['url']);

                if ($response->failed()) {
                    $failed++;
                    $sources[] = $source;

                    continue;
                }

                $body = $response->body();

                $sources[] = array_merge($source, [
                    'last_checked_at' => now()->toISOString(),
                    'version_hash' => hash('sha256', Str::limit($body, 50000, '')),
                    'metadata' => [
                        'http_status' => $response->status(),
                        'source' => 'official_google_fetch',
                    ],
                ]);
                $refreshed++;
            } catch (Throwable) {
                $failed++;
                $sources[] = $source;
            }
        }

        if (! $dryRun && $refreshed > 0) {
            Cache::forever(self::CACHE_KEY, $sources);
        }

        $snapshot = $dryRun ? $this->snapshotForSources($sources) : $this->snapshot();
        $warnings = $snapshot['warnings'];

        if ($failed > 0) {
            $warnings[] = 'One or more official Google policy sources could not be refreshed; previous cache or static fallback remains available.';
        }

        return [
            'refreshed' => $refreshed,
            'skipped' => false,
            'failed' => $failed,
            'sources' => $sources,
            'policy_hash' => $snapshot['policy_snapshot_version'],
            'source_status' => $snapshot['policy_source_status'],
            'warnings' => $warnings,
            'dry_run' => $dryRun,
        ];
    }

    public function refreshEnabled(): bool
    {
        return (bool) config('services.greplio.google_review_policy_refresh_enabled', false);
    }

    public function refreshDays(): int
    {
        return max(1, (int) config('services.greplio.google_review_policy_refresh_days', 7));
    }

    public function staleDays(): int
    {
        return max(1, (int) config('services.greplio.google_review_policy_stale_days', $this->refreshDays()));
    }

    public function policySourceVersion(): string
    {
        $hashInput = collect($this->sources())
            ->map(fn (array $source): string => implode('|', [
                (string) $source['title'],
                (string) $source['url'],
                (string) ($source['version_hash'] ?? self::STATIC_POLICY_PACK_VERSION),
                implode(',', Arr::flatten($source['policy_categories'] ?? [])),
            ]))
            ->implode("\n");

        return 'google-policy:'.hash('sha256', $hashInput);
    }

    /**
     * @return array<string, string>
     */
    public function safePolicySummaries(): array
    {
        $summaries = [];

        foreach ($this->sources() as $source) {
            foreach ((array) ($source['policy_categories'] ?? []) as $category => $summary) {
                if (is_string($category) && is_string($summary)) {
                    $summaries[$category] = $summary;
                }
            }
        }

        return $summaries;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function bundledSources(): array
    {
        $summary = [
            'fake_engagement_or_spam' => 'Reviews should reflect genuine experiences and should not be fake, spammy, repetitive, or posted to manipulate ratings.',
            'conflict_of_interest' => 'Content can be restricted when posted by people with a conflict of interest, including competitors, current or former employees, or others with biased incentives.',
            'off_topic' => 'Reviews should be based on a real experience with the business and should not focus on unrelated political, social, personal, or wrong-business issues.',
            'profanity_or_offensive_content' => 'Google policies restrict obscene, profane, or offensive content when it violates user-generated content rules.',
            'harassment_or_bullying' => 'Content that harasses, bullies, threatens, or targets individuals may violate policy.',
            'hate_or_discriminatory_content' => 'Hate or discriminatory content targeting protected attributes may violate policy.',
            'personal_information_or_privacy' => 'Reviews should not disclose private personal information such as phone numbers, email addresses, home addresses, payment details, or other sensitive identifiers.',
            'sexually_explicit_content' => 'Sexually explicit content is restricted under Google Maps user-generated content policies.',
            'dangerous_or_illegal_content' => 'Content promoting dangerous or illegal acts, violence, or serious harm may violate policy.',
            'regulated_or_restricted_content' => 'Some regulated goods and services content is restricted.',
            'impersonation_or_misrepresentation' => 'Content that impersonates others or misrepresents identity or affiliation may violate policy.',
            'legal_or_defamation_review_needed' => 'Serious criminal accusations, defamation concerns, court orders, or legal disputes may require legal counsel rather than ordinary reporting.',
            'not_reportable_negative_experience' => 'A negative customer experience, disagreement with facts, or low rating alone is generally not enough for removal.',
        ];

        return [
            [
                'title' => 'Google Business Profile Help: Report inappropriate reviews',
                'url' => 'https://support.google.com/business/answer/4596773',
                'last_checked_at' => null,
                'source_type' => 'official_google_help',
                'policy_categories' => $summary,
                'version_hash' => 'bundled:report-inappropriate-reviews:v1',
                'metadata' => [
                    'source' => 'bundled_safe_summary',
                ],
            ],
            [
                'title' => 'Google Business Profile Help: Prohibited and restricted content',
                'url' => 'https://support.google.com/business/answer/13763036',
                'last_checked_at' => null,
                'source_type' => 'official_google_business_policy',
                'policy_categories' => $summary,
                'version_hash' => self::STATIC_POLICY_PACK_VERSION.':business-prohibited-restricted',
                'metadata' => [
                    'source' => 'bundled_safe_summary',
                ],
            ],
            [
                'title' => 'Google Maps user-generated content prohibited and restricted content',
                'url' => 'https://support.google.com/contributionpolicy/answer/7400114',
                'last_checked_at' => null,
                'source_type' => 'official_google_policy',
                'policy_categories' => $summary,
                'version_hash' => 'bundled:prohibited-restricted-content:v1',
                'metadata' => [
                    'source' => 'bundled_safe_summary',
                ],
            ],
            [
                'title' => 'Google Maps report and fix inappropriate content',
                'url' => 'https://support.google.com/contributionpolicy/answer/7422880',
                'last_checked_at' => null,
                'source_type' => 'official_google_report_fix_policy',
                'policy_categories' => $summary,
                'version_hash' => self::STATIC_POLICY_PACK_VERSION.':maps-report-fix',
                'metadata' => [
                    'source' => 'bundled_safe_summary',
                ],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $cached
     * @return array<int, array<string, mixed>>
     */
    private function mergeCachedWithBundled(array $cached): array
    {
        $bundledByUrl = collect($this->bundledSources())->keyBy('url');

        return collect($cached)
            ->filter(fn (mixed $source): bool => is_array($source) && filled($source['url'] ?? null))
            ->map(function (array $source) use ($bundledByUrl): array {
                $bundled = $bundledByUrl->get($source['url'], []);

                return array_merge($bundled, Arr::only($source, [
                    'title',
                    'url',
                    'last_checked_at',
                    'source_type',
                    'policy_categories',
                    'version_hash',
                    'metadata',
                ]));
            })
            ->values()
            ->all();
    }

    private function isStale(Carbon $lastCheckedAt): bool
    {
        return $lastCheckedAt->lt(now()->subDays($this->staleDays()));
    }

    /**
     * @param  array<int, array<string, mixed>>  $sources
     * @return array<string, mixed>
     */
    private function snapshotForSources(array $sources): array
    {
        $previous = Cache::get(self::CACHE_KEY);

        try {
            Cache::put(self::CACHE_KEY, $sources, now()->addMinutes(5));

            return $this->snapshot();
        } finally {
            if (is_array($previous)) {
                Cache::forever(self::CACHE_KEY, $previous);
            } else {
                Cache::forget(self::CACHE_KEY);
            }
        }
    }
}
