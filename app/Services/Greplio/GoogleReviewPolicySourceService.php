<?php

namespace App\Services\Greplio;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleReviewPolicySourceService
{
    private const CACHE_KEY = 'greplio.google_review_policy_sources.v1';

    private const CHANGE_LOG_CACHE_KEY = 'greplio.google_review_policy_change_log.v1';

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
            'policy_category_version' => hash('sha256', json_encode(array_keys($this->safePolicySummaries()), JSON_THROW_ON_ERROR)),
            'fallback_policy_pack_version' => self::STATIC_POLICY_PACK_VERSION,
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
        $previousSnapshot = $this->snapshot();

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

        if (! $dryRun && $previousSnapshot['policy_snapshot_version'] !== $snapshot['policy_snapshot_version']) {
            $change = [
                'previous_policy_version' => $previousSnapshot['policy_snapshot_version'],
                'policy_version' => $snapshot['policy_snapshot_version'],
                'policy_category_version' => $snapshot['policy_category_version'],
                'checked_at' => $snapshot['policy_last_checked_at'],
                'source_urls' => collect($snapshot['policy_sources'])->pluck('url')->all(),
                'fallback_policy_pack_version' => self::STATIC_POLICY_PACK_VERSION,
            ];
            Cache::forever(self::CHANGE_LOG_CACHE_KEY, collect(Cache::get(self::CHANGE_LOG_CACHE_KEY, []))->prepend($change)->take(20)->values()->all());
            Log::info('greplio.google_policy.category_pack_changed', $change);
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

    /** @return array<int, array<string, mixed>> */
    public function changeLog(): array
    {
        return collect(Cache::get(self::CHANGE_LOG_CACHE_KEY, []))
            ->filter(fn (mixed $item): bool => is_array($item))
            ->values()
            ->all();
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
            $this->rule('low_quality_information', 'Low quality information', 'Review is off-topic, contains ads, or is gibberish or repetitive.', ['Wrong business or wrong location.', 'Advertising, solicitation, unrelated links, or promotional text.', 'Gibberish, meaningless, or repetitive duplicate content.'], ['A negative review.', 'A review that says "scam".', 'Service, event, reservation, price, food, or staff complaints.'], $sourceUrl),
            $this->rule('profanity', 'Profanity', 'Review contains swear words, or has pornographic or sexually explicit language.', ['Swear words used to attack, offend, or emphasize criticism.', 'Pornographic or sexually explicit language.'], ['A normal negative complaint.', 'Mild criticism without profanity or sexual content.'], $sourceUrl),
            $this->rule('harmful', 'Harmful', 'Review contains content that encourages, promotes or provides instructions for self-harm, misuse of dangerous items or substances, or details or encourages graphic violence to people or animals.', ['Self-harm instructions or promotion.', 'Instructions for misuse of dangerous items or substances.', 'Graphic violence encouragement or details.'], ['Bad service.', 'Overbooking or disorganization.', 'A casual use of the word dangerous.'], $sourceUrl),
            $this->rule('bullying_or_harassment', 'Bullying or harassment', 'Review personally attacks a specific individual.', ['Targeted attack against a named person, staff member, owner, or identifiable individual.'], ['General criticism of staff or service.', 'Angry feedback without a personal attack.'], $sourceUrl),
            $this->rule('discrimination_or_hate_speech', 'Discrimination or hate speech', 'Review has harmful language about an individual or group based on identity.', ['Harmful language about race, religion, nationality, gender, sexuality, disability, or other protected identity.'], ['A customer alleging they experienced discrimination.', 'A business dispute.'], $sourceUrl),
            $this->rule('personal_information', 'Personal information', 'Review contains personal information, such as an address or phone number.', ['Personal address, private phone, private email, sensitive identifiers, medical, financial, or other private details.'], ['Public business contact details.', 'A first name without private details.'], $sourceUrl),
            $this->rule('not_helpful', 'Not helpful', 'Review doesn\'t help people decide whether to go to this place.', ['Empty or meaningless non-review text.', 'Irrelevant comment with no visit/useful signal.'], ['Every negative review.', 'Specific service or event criticism.'], $sourceUrl),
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
