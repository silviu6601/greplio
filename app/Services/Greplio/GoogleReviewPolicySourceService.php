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

    private const STATIC_POLICY_PACK_VERSION = 'static-google-review-policy-pack:v3';

    private const STATIC_POLICY_LAST_REVIEWED = '2026-07-08';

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
            'policy_rule_pack' => $this->safePolicyRulePack(),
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
        return collect($this->safePolicyRulePack())
            ->mapWithKeys(fn (array $rule): array => [$rule['key'] => $rule['short_explanation']])
            ->all();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function safePolicyRulePack(): array
    {
        return collect($this->staticPolicyRulePack())
            ->keyBy('key')
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function bundledSources(): array
    {
        $summary = $this->safePolicySummaries();
        $rulePack = array_values($this->safePolicyRulePack());

        return [
            [
                'title' => 'Google Business Profile Help: Report inappropriate reviews',
                'url' => 'https://support.google.com/business/answer/4596773',
                'last_checked_at' => null,
                'source_type' => 'official_google_help',
                'policy_categories' => $summary,
                'policy_rule_pack' => $rulePack,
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
                'policy_rule_pack' => $rulePack,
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
                'policy_rule_pack' => $rulePack,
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
                'policy_rule_pack' => $rulePack,
                'version_hash' => self::STATIC_POLICY_PACK_VERSION.':maps-report-fix',
                'metadata' => [
                    'source' => 'bundled_safe_summary',
                ],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function staticPolicyRulePack(): array
    {
        $sourceUrl = 'https://support.google.com/contributionpolicy/answer/7400114';

        return [
            $this->rule('fake_engagement_or_spam', 'Fake / misleading content', 'Reviews should reflect genuine experiences and should not be fake, spammy, repetitive, or misleading.', ['Reviewer says they never interacted with the business.', 'Promotional spam or unrelated links.', 'Duplicate text/user pattern across locations.'], ['A 1-star rating.', 'Short or angry criticism.', 'The business disagrees with the reviewer.'], $sourceUrl),
            $this->rule('rating_manipulation', 'Rating manipulation', 'Reviews should not be posted to manipulate a business rating or extort the business.', ['Threats to remove a review for money or benefits.', 'Coordinated review campaign evidence.'], ['A low rating.', 'Multiple customers complaining about the same real event.'], $sourceUrl),
            $this->rule('incentivized_or_biased_reviews', 'Incentivized or biased reviews', 'Reviews should not be paid, incentivized, or posted by biased parties without a genuine customer experience.', ['Reviewer says they were paid or rewarded.', 'Employee, competitor, vendor, or family relationship evidence.'], ['The review is favorable or unfavorable.', 'The business suspects bias without supporting facts.'], $sourceUrl),
            $this->rule('conflict_of_interest', 'Conflict of interest', 'Reviews may violate policy when posted by competitors, employees, former employees, vendors, or others with a clear conflict.', ['Reviewer identifies as an employee, former employee, competitor, vendor, or family member.'], ['A harsh customer complaint.', 'A review mentioning staff.'], $sourceUrl),
            $this->rule('off_topic', 'Off-topic / irrelevant content', 'Reviews should describe a real experience with the correct business location.', ['Wrong business or wrong location.', 'Political, social, or unrelated commentary.'], ['Criticism of service, wait time, price, food, staff, or event management.'], $sourceUrl),
            $this->rule('harassment_or_bullying', 'Harassment / abusive content', 'Targeted abuse, harassment, bullying, or threats toward people may violate policy.', ['Threats toward a person.', 'Targeted degrading abuse naming a person or role.'], ['Angry but service-related criticism.', 'Generic words like rude, terrible, or bad.'], $sourceUrl),
            $this->rule('hate_or_discriminatory_content', 'Hate content', 'Hateful or discriminatory content targeting protected attributes may violate policy.', ['Slurs or dehumanizing attacks at protected groups.'], ['A customer alleging discrimination happened to them.', 'Use of words like racist as a service complaint.'], $sourceUrl),
            $this->rule('personal_information_or_privacy', 'Personal information', 'Reviews should not expose private personal information.', ['Phone numbers, email addresses, home addresses, payment details, or sensitive identifiers.'], ['A first name or public business phone number.', 'General descriptions of staff.'], $sourceUrl),
            $this->rule('dangerous_or_illegal_content', 'Illegal / dangerous content', 'Content that threatens harm or promotes/instructs illegal or dangerous acts may violate policy.', ['Threats of violence or property damage.', 'Instructions or promotion of illegal acts.'], ['A customer saying the business is a scam.', 'Safety complaints without threats or illegal instructions.'], $sourceUrl),
            $this->rule('sexually_explicit_content', 'Sexually explicit content', 'Sexually explicit content may violate policy.', ['Explicit sexual descriptions, pornography, or nude content.'], ['A vague adult-theme reference without explicit content.'], $sourceUrl),
            $this->rule('impersonation_or_misrepresentation', 'Impersonation', 'Content that impersonates others or misrepresents identity may violate policy.', ['Reviewer admits pretending to be someone else.', 'Clear false identity or affiliation claim.'], ['Anonymous reviews.', 'No profile photo.'], $sourceUrl),
            $this->rule('misinformation', 'Misinformation where applicable', 'Demonstrably harmful misinformation may violate policy in limited contexts.', ['Clearly false harmful claims in regulated or civic contexts.'], ['Disputed customer-experience facts.', 'Business disagreement with the review.'], $sourceUrl),
            $this->rule('not_reportable_negative_experience', 'No clear policy violation', 'Negative feedback, low ratings, and business disagreement are not reportable by themselves.', ['Review describes service, wait time, price, reservation, food, staff, or management experience.'], ['Low rating alone is not evidence.', 'Anger alone is not evidence.'], $sourceUrl),
        ];
    }

    /**
     * @param  array<int, string>  $evidenceExamples
     * @param  array<int, string>  $notEnoughExamples
     * @return array<string, mixed>
     */
    private function rule(string $key, string $label, string $shortExplanation, array $evidenceExamples, array $notEnoughExamples, string $sourceUrl): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'short_explanation' => $shortExplanation,
            'evidence_examples' => $evidenceExamples,
            'not_enough_examples' => $notEnoughExamples,
            'source_url' => $sourceUrl,
            'last_reviewed' => self::STATIC_POLICY_LAST_REVIEWED,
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
                    'policy_rule_pack',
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
