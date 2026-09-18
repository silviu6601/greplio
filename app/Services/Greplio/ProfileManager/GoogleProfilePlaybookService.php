<?php

namespace App\Services\Greplio\ProfileManager;

use App\Models\GoogleProfilePlaybook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Step 28A — the versioned Google Profile Optimization Playbook.
 *
 * Official Google guidance is fetched once per refresh by an operator command
 * and frozen into one immutable snapshot. Greplio never searches the web per
 * location, and raw pages never reach the analysis prompt: the prompt only
 * receives the structured sections of the frozen playbook plus verified
 * profile facts.
 */
class GoogleProfilePlaybookService
{
    /**
     * The bounded official sources the playbook is built from. Google guidance
     * takes precedence; no third-party research is required for the first
     * version.
     *
     * @var array<int, array{title: string, url: string, type: string, sections: array<int, string>}>
     */
    private const OFFICIAL_SOURCES = [
        [
            'title' => 'Google Business Profile Help: Tips to improve your local ranking on Google',
            'url' => 'https://support.google.com/business/answer/7091',
            'type' => 'official_google_local_ranking_guidance',
            'sections' => ['verification_and_eligibility', 'profile_completeness_accuracy', 'hours_and_special_hours', 'categories', 'contact_and_location', 'services_and_attributes', 'photos_and_logo', 'reviews_and_replies'],
        ],
        [
            'title' => 'Google Business Profile Help: Guidelines for representing your business on Google',
            'url' => 'https://support.google.com/business/answer/3038177',
            'type' => 'official_google_business_representation_guidelines',
            'sections' => ['profile_completeness_accuracy', 'categories', 'contact_and_location', 'hours_and_special_hours', 'prohibited_practices'],
        ],
        [
            'title' => 'Google Business Profile Help: Business eligibility and ownership guidelines',
            'url' => 'https://support.google.com/business/answer/13763036',
            'type' => 'official_google_business_eligibility_policy',
            'sections' => ['verification_and_eligibility', 'prohibited_practices'],
        ],
        [
            'title' => 'Google Business Profile Help: Create & manage posts on your Business Profile',
            'url' => 'https://support.google.com/business/answer/7342169',
            'type' => 'official_google_posts_guidance',
            'sections' => ['posts_and_updates'],
        ],
        [
            'title' => 'Google Business Profile Help: Manage your Business Profile photos & videos',
            'url' => 'https://support.google.com/business/answer/6103862',
            'type' => 'official_google_photos_guidance',
            'sections' => ['photos_and_logo'],
        ],
        [
            'title' => 'Google Business Profile Help: How to set Special hours',
            'url' => 'https://support.google.com/business/answer/6303076',
            'type' => 'official_google_special_hours_guidance',
            'sections' => ['hours_and_special_hours'],
        ],
    ];

    public function refreshEnabled(): bool
    {
        return (bool) config('services.greplio.google_profile_playbook_refresh_enabled', false);
    }

    public function refreshDays(): int
    {
        return max(1, (int) config('services.greplio.google_profile_playbook_refresh_days', 30));
    }

    /**
     * The playbook the next analysis must use: the frozen snapshot when one
     * exists, otherwise the bundled structured guidance.
     *
     * @return array<string, mixed>
     */
    public function active(): array
    {
        $pinned = $this->pinned();

        if ($pinned !== null) {
            $payload = $pinned->payload;

            return (is_array($payload) ? $payload : []) + [
                'pinned' => true,
                'pinned_version' => $pinned->version,
            ];
        }

        return $this->bundledPlaybook();
    }

    public function pinned(?string $version = null): ?GoogleProfilePlaybook
    {
        $version ??= (string) config('services.greplio.google_profile_playbook_version', '');
        $query = GoogleProfilePlaybook::query();

        if ($version !== '') {
            return $query->where('version', $version)->first();
        }

        return $query->orderByDesc('frozen_at')->orderByDesc('id')->first();
    }

    /**
     * Freeze one immutable snapshot. Idempotent for identical content.
     */
    public function freeze(bool $refresh = true): GoogleProfilePlaybook
    {
        if ($refresh && ! $this->refreshEnabled()) {
            throw new RuntimeException('google_profile_playbook_refresh_disabled');
        }

        $sources = $refresh ? $this->fetchOfficialSources() : $this->bundledSources();
        $payload = $this->buildPayload($sources);

        $existing = GoogleProfilePlaybook::query()->where('hash', $payload['hash'])->first();

        if ($existing !== null) {
            return $existing;
        }

        return GoogleProfilePlaybook::query()->create([
            'version' => $payload['version'],
            'hash' => $payload['hash'],
            'refreshed_at' => $payload['refreshed_at'],
            'frozen_at' => $payload['frozen_at'],
            'source_status' => $payload['source_status'],
            'official_sources' => $payload['sources'],
            'sections' => $payload['sections'],
            'payload' => $payload,
        ]);
    }

    /**
     * The structured, versioned guidance for one section code.
     *
     * @return array<string, mixed>|null
     */
    public function section(string $code): ?array
    {
        foreach ((array) ($this->active()['sections'] ?? []) as $section) {
            if (is_array($section) && ($section['code'] ?? null) === $code) {
                return $section;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function sources(): array
    {
        return array_values(array_filter(
            (array) ($this->active()['sources'] ?? $this->bundledSources()),
            'is_array',
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $playbook = $this->active();

        return [
            'version' => (string) ($playbook['version'] ?? 'unknown'),
            'hash' => isset($playbook['hash']) ? (string) $playbook['hash'] : null,
            'refreshed_at' => $playbook['refreshed_at'] ?? null,
            'source_status' => (string) ($playbook['source_status'] ?? 'unknown'),
            'pinned' => (bool) ($playbook['pinned'] ?? false),
            'sections' => count((array) ($playbook['sections'] ?? [])),
            'sources' => count((array) ($playbook['sources'] ?? [])),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchOfficialSources(): array
    {
        $sources = [];

        foreach (self::OFFICIAL_SOURCES as $source) {
            $fetchedAt = now();
            $entry = [
                'title' => $source['title'],
                'url' => $source['url'],
                'type' => $source['type'],
                'sections' => $source['sections'],
                'http_status' => null,
                'last_checked_at' => $fetchedAt->toIso8601String(),
                'version_hash' => null,
                'ok' => false,
            ];

            try {
                $response = Http::withHeaders(['User-Agent' => 'GreplioProfilePlaybook/1.0'])
                    ->timeout(20)
                    ->get($source['url']);

                $entry['http_status'] = $response->status();

                if ($response->successful()) {
                    $text = $this->normalizePageText((string) $response->body());

                    if (strlen($text) > 200) {
                        $entry['version_hash'] = hash('sha256', $text);
                        $entry['ok'] = true;
                    }
                }
            } catch (Throwable $exception) {
                $entry['error'] = Str::limit($exception->getMessage(), 120, '');
            }

            $sources[] = $entry;
        }

        return $sources;
    }

    private function normalizePageText(string $html): string
    {
        $text = (string) preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html);
        $text = (string) preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text);
        $text = (string) preg_replace('/<[^>]+>/', ' ', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function bundledSources(): array
    {
        return array_map(fn (array $source): array => [
            'title' => $source['title'],
            'url' => $source['url'],
            'type' => $source['type'],
            'sections' => $source['sections'],
            'http_status' => null,
            'last_checked_at' => null,
            'version_hash' => 'bundled:'.$source['type'].':v1',
            'ok' => false,
        ], self::OFFICIAL_SOURCES);
    }

    /**
     * @param  array<int, array<string, mixed>>  $sources
     * @return array<string, mixed>
     */
    private function buildPayload(array $sources): array
    {
        $sections = $this->sections();
        $liveCount = count(array_filter($sources, fn (array $source): bool => ($source['ok'] ?? false) === true));
        $sourceStatus = match (true) {
            $liveCount === count($sources) => 'live_cached',
            $liveCount > 0 => 'partial_cached',
            default => 'static_fallback',
        };
        $refreshedAt = collect($sources)->pluck('last_checked_at')->filter()->max();

        $content = [
            'sections' => $sections,
            'sources' => $sources,
            'source_status' => $sourceStatus,
        ];
        $hash = hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
        $version = 'google-profile-playbook:'.Carbon::parse($refreshedAt ?? now())->format('Ymd').'-'.substr($hash, 0, 12);

        return $content + [
            'version' => $version,
            'hash' => $hash,
            'refreshed_at' => $refreshedAt,
            'frozen_at' => now()->toIso8601String(),
            'prompt_rules' => $this->promptRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bundledPlaybook(): array
    {
        return $this->buildPayload($this->bundledSources()) + ['pinned' => false];
    }

    /**
     * The structured sections handed to the model. Every statement is grounded
     * in the official sources above; nothing promises rankings or removal.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sections(): array
    {
        return [
            [
                'code' => 'verification_and_eligibility',
                'title' => 'Verification and eligibility',
                'why_it_matters' => __('Verifying the business tells Google you are authorised to represent it.'),
                'guidance' => [
                    __('Verified businesses are more likely to show up in local search results.'),
                    __('An unverified or ineligible profile can be suspended or hidden.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/7091', 'https://support.google.com/business/answer/13763036'],
            ],
            [
                'code' => 'profile_completeness_accuracy',
                'title' => 'Complete and accurate information',
                'why_it_matters' => __('Businesses with complete and accurate information are more likely to show up in local search, and customers can see what you do, where you are and when you are open.'),
                'guidance' => [
                    __('Keep every field complete and accurate rather than adding more fields.'),
                    __('If information is inaccurate, the profile may not show for relevant searches.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/7091', 'https://support.google.com/business/answer/3038177'],
            ],
            [
                'code' => 'hours_and_special_hours',
                'title' => 'Hours and special hours',
                'why_it_matters' => __('Customers use hours to decide when to visit, and Google asks businesses to keep them up to date, including special hours.'),
                'guidance' => [
                    __('Regular hours should reflect when customers can actually visit.'),
                    __('Special hours keep holiday opening times accurate.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/7091', 'https://support.google.com/business/answer/6303076'],
            ],
            [
                'code' => 'categories',
                'title' => 'Primary and additional categories',
                'why_it_matters' => __('The primary category helps Google understand what the business is, so it can be matched to relevant searches.'),
                'guidance' => [
                    __('Pick the most specific primary category that describes the business.'),
                    __('Add additional categories only when they describe a real service the business offers.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/3038177', 'https://support.google.com/business/answer/7091'],
            ],
            [
                'code' => 'contact_and_location',
                'title' => 'Phone, website and address',
                'why_it_matters' => __('Customers need a working way to contact or find the business, and Google asks for accurate contact information.'),
                'guidance' => [
                    __('A missing or wrong phone number, website or address makes it harder for customers to act.'),
                    __('Service-area businesses should describe the areas they serve instead of publishing a private address.'),
                ],
                'default_capability' => 'NEEDS_CUSTOMER_INFO',
                'source_urls' => ['https://support.google.com/business/answer/7091', 'https://support.google.com/business/answer/3038177'],
            ],
            [
                'code' => 'services_and_attributes',
                'title' => 'Services and attributes',
                'why_it_matters' => __('Services and attributes describe what the business offers and what customers can expect, when the business type supports them.'),
                'guidance' => [
                    __('List real services the business offers, not keyword variations.'),
                    __('Only use attributes that are genuinely true, such as parking or Wi-Fi.'),
                ],
                'default_capability' => 'NEEDS_CUSTOMER_INFO',
                'source_urls' => ['https://support.google.com/business/answer/7091'],
            ],
            [
                'code' => 'business_description',
                'title' => 'Business description',
                'why_it_matters' => __('The description helps customers understand what the business does.'),
                'guidance' => [
                    __('Write a plain description of the business; avoid keyword lists and promotional claims.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/3038177'],
            ],
            [
                'code' => 'photos_and_logo',
                'title' => 'Photos, logo and cover',
                'why_it_matters' => __('Photos help customers recognise the business and see what to expect.'),
                'guidance' => [
                    __('Add real, recent photos of the business rather than stock or unrelated images.'),
                    __('A logo and a cover image make the profile recognisable in search and Maps.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/6103862'],
            ],
            [
                'code' => 'posts_and_updates',
                'title' => 'Google Posts and updates',
                'why_it_matters' => __('Recent posts show customers current information such as new offerings, events or changes.'),
                'guidance' => [
                    __('Posts should carry useful, current information for customers.'),
                    __('Greplio can draft and publish posts through the connected Google Business Profile workflow.'),
                ],
                'default_capability' => 'GREPLIO_CAN_DO',
                'source_urls' => ['https://support.google.com/business/answer/7342169'],
            ],
            [
                'code' => 'reviews_and_replies',
                'title' => 'Reviews and replies',
                'why_it_matters' => __('Replying to reviews shows customers that feedback is valued.'),
                'guidance' => [
                    __('Replies are written and published by a human; Greplio only drafts them.'),
                    __('A negative review is not a profile policy problem by itself.'),
                ],
                'default_capability' => 'GREPLIO_CAN_DO',
                'source_urls' => ['https://support.google.com/business/answer/7091'],
            ],
            [
                'code' => 'prohibited_practices',
                'title' => 'Prohibited profile practices',
                'why_it_matters' => __('Google may suspend profiles that misrepresent the business or abuse the guidelines.'),
                'guidance' => [
                    __('Do not add fake locations, fake names, keyword-stuffed names or misleading categories.'),
                    __('Do not offer incentives for reviews or gate which customers are asked.'),
                ],
                'default_capability' => 'OPEN_GOOGLE',
                'source_urls' => ['https://support.google.com/business/answer/3038177', 'https://support.google.com/business/answer/13763036'],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function promptRules(): array
    {
        return [
            'use_only_the_supplied_verified_profile_facts',
            'never_invent_missing_profile_information',
            'official_google_guidance_takes_precedence',
            'no_ranking_promises_and_no_guaranteed_outcomes',
            'no_keyword_stuffing_or_unsupported_seo_tricks',
            'prefer_an_action_greplio_can_actually_perform',
            'one_prioritized_plan_per_location_not_equal_weight_rows',
        ];
    }
}
