<?php

namespace App\Services\ProfileAudit;

use App\Services\Prospects\QueryTaxonomy;

class ServiceDiscoveryService
{
    /**
     * Terms that describe attributes or facility features rather than a
     * selectable Google service. They must never become service additions.
     *
     * @var array<int, string>
     */
    private const ATTRIBUTE_LIKE = [
        'wifi',
        'wi-fi',
        'parking',
        'free parking',
        'patio',
        'patio seating',
        'outdoor seating',
        'wheelchair',
        'wheelchair accessible',
        'accessible entrance',
        'restroom',
        'credit cards',
        'debit cards',
        'contactless',
        'delivery',
        'takeout',
        'takeaway',
        'pickup',
        'curbside',
        'appointment',
        'reservations',
        'appointments',
        'languages',
        'breakfast',
        'lunch',
        'dinner',
    ];

    /**
     * Website navigation and non-service section labels must never become a
     * proposed Google service item.
     *
     * @var array<int, string>
     */
    private const NAVIGATION_LIKE = [
        'about',
        'about us',
        'contact',
        'contact us',
        'home',
        'testimonials',
        'reviews',
        'gallery',
        'blog',
        'news',
        'faq',
        'faqs',
        'privacy',
        'privacy policy',
        'terms',
        'terms and conditions',
        'schedule an appointment',
        'schedule appointment',
        'book now',
        'book online',
        'make an appointment',
        'hours',
        'location',
        'locations',
        'directions',
        'menu',
        'our menu',
        'order online',
        'shop',
        'careers',
        'jobs',
        'new patient',
        'patient forms',
        'insurance',
        'meet the team',
        'our team',
    ];

    /**
     * Placeholder and coming-soon markers that are never a real service.
     *
     * @var array<int, string>
     */
    private const PLACEHOLDER_LIKE = [
        'coming soon',
        'under construction',
        'placeholder',
        'lorem ipsum',
        'to be announced',
        'tbd',
        'something',
        'future space',
        'future',
        'page not found',
    ];

    /**
     * Promotional and slogan markers that must not become a service when no
     * concrete service signal is present.
     *
     * @var array<int, string>
     */
    private const SLOGAN_LIKE = [
        'our',
        'your',
        'we',
        'client',
        'testimonial',
        'best',
        'quality',
        'experience',
        'welcome',
        'discover',
        'trusted',
        'professional',
        'amazing',
        'spectacular',
        'truly',
        'world class',
        'premier',
        'finest',
        'great',
        'excellent',
        'modern',
        'promotion',
        'difference',
        'expect',
        'choose',
        'comfort',
        'control',
        'state of the art',
    ];

    /**
     * Website section labels that are not selectable services. Checked as
     * substrings because real headings contain context around the label.
     *
     * @var array<int, string>
     */
    private const NON_SERVICE_PATTERNS = [
        'testimonial',
        'service area',
        'service areas',
        'suburbs',
        'neighborhoods',
        'promotion has been applied',
        'why choose',
        'what you can expect',
        'experience the difference',
        'comfort you can come home',
        'full capabilities',
        'client testimonials',
        'why you should',
        'products',
        'our work',
        'our story',
    ];

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $website
     * @param  array<int, array<string, mixed>>  $keywordEvidence
     * @param  array<int, array<string, mixed>>  $competitorEvidence
     * @return array<string, mixed>
     */
    public function discover(
        array $profile,
        array $facts = [],
        array $website = [],
        array $keywordEvidence = [],
        array $competitorEvidence = [],
    ): array {
        $existing = $this->existingServices($profile);
        $confirmed = $this->confirmedServices($facts);
        $websiteServices = $this->websiteServices($website, (string) data_get($profile, 'business_name'));
        // A search that only adds a place or "near me" to the category is not a service.
        $keywordEvidence = array_values(array_filter($keywordEvidence, fn (mixed $item): bool => is_array($item)
            && ! (filled($profile['business_name'] ?? null) && str_contains(mb_strtolower((string) ($item['keyword'] ?? '')), mb_strtolower((string) $profile['business_name'])))
            && app(QueryTaxonomy::class)->namesAnOffering(
                (string) ($item['keyword'] ?? $item['service'] ?? ''),
                [...$profile, 'category' => data_get($profile, 'primary_category.displayName') ?? data_get($profile, 'category')],
            )));
        $candidates = $this->candidates($confirmed, $websiteServices, $keywordEvidence, $competitorEvidence);
        $services = [];

        foreach ($existing as $existingService) {
            $slug = $this->slug($existingService['name']);
            $services[$slug] = [
                'id' => $slug,
                'name' => $existingService['name'],
                'description' => $existingService['description'] ?? '',
                'status' => 'not_evaluated',
                'evidence' => ['authorized_profile.service_items'],
                'reason' => 'Already listed; quality has not yet been semantically assessed.',
            ];
        }

        foreach ($candidates as $candidate) {
            $slug = $this->slug($candidate['name']);

            if ($this->attributeLike($candidate['name'])) {
                continue;
            }

            if (isset($services[$slug])) {
                if (filled($candidate['description'] ?? null)
                    && $this->semanticDifference((string) ($services[$slug]['description'] ?? ''), (string) $candidate['description'])) {
                    $services[$slug]['status'] = 'needs_improvement';
                    $services[$slug]['proposed_description'] = $candidate['description'];
                    $services[$slug]['reason'] = 'A more specific verified description is available.';
                    $services[$slug]['evidence'] = $candidate['evidence'];
                } elseif ($services[$slug]['status'] === 'not_evaluated') {
                    $services[$slug]['status'] = 'existing_appropriate';
                    $services[$slug]['evidence'] = array_values(array_unique(array_merge((array) $services[$slug]['evidence'], (array) $candidate['evidence'])));
                    $services[$slug]['reason'] = 'Corroborated by independent website or confirmed evidence.';
                }

                continue;
            }

            $status = match ((string) ($candidate['source'] ?? '')) {
                'confirmed' => 'missing',
                'website' => 'possible_confirmation',
                'keyword' => 'market_opportunity',
                'competitor' => 'market_opportunity',
                default => 'possible_confirmation',
            };
            $services[$slug] = [
                'id' => $slug,
                'name' => $candidate['name'],
                'description' => '',
                'proposed_description' => $candidate['description'] ?? null,
                'status' => $status,
                'evidence' => $candidate['evidence'],
                'reason' => match ($status) {
                    'missing' => 'Customer-confirmed offering that is not visible on the profile.',
                    'market_opportunity' => 'Search or competitor evidence only; not proof the business offers this service.',
                    default => 'Advertised on the business website but not observed on the profile; confirmation is required.',
                },
            ];
        }

        return [
            'services' => array_values($services),
            'existing_preserved' => array_map(fn (array $service): string => $service['name'], $existing),
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<int, array{name: string, description: ?string}>
     */
    private function existingServices(array $profile): array
    {
        return collect((array) data_get($profile, 'service_items', []))
            ->map(fn (mixed $service): array => [
                'name' => trim((string) (is_array($service)
                    ? ($service['name'] ?? $service['title'] ?? $service['displayName'] ?? $service['service'] ?? '')
                    : $service)),
                'description' => is_array($service) ? (string) ($service['description'] ?? '') : '',
            ])
            ->filter(fn (array $service): bool => $service['name'] !== ''
                && ! $this->attributeLike($service['name'])
                && ! $this->navigationLike($service['name'])
                && ! $this->nonServiceLike($service['name']))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<int, array{name: string, description: ?string, evidence: array<int, string>}>
     */
    private function confirmedServices(array $facts): array
    {
        $fact = collect($facts)->firstWhere('key', 'services');

        if (! is_array($fact)
            || ! in_array($fact['verification_status'] ?? null, ['customer_confirmed', 'verified'], true)
            || blank($fact['fresh_until'] ?? null)
            || strtotime((string) $fact['fresh_until']) <= time()) {
            return [];
        }

        $names = (array) data_get($fact, 'value.services', data_get($fact, 'value', []));

        return collect($names)
            ->filter(fn (mixed $name): bool => is_string($name) && trim($name) !== '')
            ->map(fn (string $name): array => [
                'name' => trim($name),
                'description' => null,
                'evidence' => ['business_fact.services'],
                'source' => 'confirmed',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $website
     * @return array<int, array{name: string, description: ?string, evidence: array<int, string>}>
     */
    private function websiteServices(array $website, string $businessName): array
    {
        $services = [];
        $normalizedBusiness = $this->normalize($businessName);

        foreach ((array) ($website['pages'] ?? []) as $page) {
            $text = (string) ($page['text'] ?? '');
            $headings = (array) ($page['headings'] ?? []);

            foreach ($headings as $heading) {
                $heading = trim((string) $heading);

                if ($heading === ''
                    || $this->attributeLike($heading)
                    || $this->nonServiceLike($heading)
                    || $this->promotionalLike($heading)
                    || $this->genericHeadingLike($heading)
                    || preg_match('/[.!?®™:]\s*$/u', $heading) === 1
                    || mb_strlen($heading) > 80) {
                    continue;
                }

                if ($this->navigationLike($heading) || $this->isBusinessTitle($heading, $normalizedBusiness)) {
                    continue;
                }

                $services[$this->slug($heading)] = [
                    'name' => $heading,
                    'description' => $this->descriptionFor($heading, $text),
                    'evidence' => [(string) ($page['evidence_key'] ?? 'website')],
                    'source' => 'website',
                ];
            }

            foreach ([$text] as $chunk) {
                foreach ($this->servicePhrases((string) $chunk) as $phrase) {
                    if ($this->attributeLike($phrase)
                        || $this->navigationLike($phrase)
                        || $this->nonServiceLike($phrase)
                        || $this->promotionalLike($phrase)
                        || $this->genericHeadingLike($phrase)
                        || preg_match('/[.!?®™:]\s*$/u', $phrase) === 1) {
                        continue;
                    }

                    $services[$this->slug($phrase)] = [
                        'name' => $phrase,
                        'description' => $this->descriptionFor($phrase, $text),
                        'evidence' => [(string) ($page['evidence_key'] ?? 'website')],
                        'source' => 'website',
                    ];
                }
            }
        }

        return array_values($services);
    }

    /**
     * @return array<int, string>
     */
    private function servicePhrases(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $phrases = [];

        foreach (preg_split('/\r?\n|[.;]|\s{2,}/', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));

            if ($line === '' || mb_strlen($line) > 90) {
                continue;
            }

            if (preg_match('/[“"”]/u', $line) === 1) {
                continue;
            }

            if (preg_match('/\b(service|offering|provide|special|treat|repair|install|clean|restore|design|build|diagnos|therapy|exam|consult|care)\b/i', $line) === 1
                && preg_match('/\b[a-z]{3,}\b/i', $line) === 1) {
                $phrases[] = mb_substr($line, 0, 80);
            }
        }

        return array_values(array_unique(array_slice($phrases, 0, 30)));
    }

    private function descriptionFor(string $phrase, string $text): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        $sentences = preg_split('/(?<=[.!?])\s+/', trim((string) preg_replace('/\s+/u', ' ', $text))) ?: [];
        $keywords = $this->tokens($phrase);
        $match = collect($sentences)->first(function (string $sentence) use ($keywords): bool {
            return collect($keywords)->contains(fn (string $keyword): bool => str_contains(mb_strtolower($sentence), $keyword));
        });
        $sentence = $match ?? ($sentences[0] ?? trim($text));

        return mb_substr($sentence, 0, 180) !== '' ? mb_substr($sentence, 0, 180) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $keywordEvidence
     * @param  array<int, array<string, mixed>>  $competitorEvidence
     * @return array<int, array{name: string, description: ?string, evidence: array<int, string>, source: string}>
     */
    private function candidates(array $confirmed, array $website, array $keywordEvidence, array $competitorEvidence): array
    {
        $candidates = array_merge($confirmed, $website);

        foreach ($keywordEvidence as $item) {
            $name = trim((string) ($item['keyword'] ?? $item['service'] ?? ''));

            if ($name === '' || $this->attributeLike($name)) {
                continue;
            }

            $candidates[] = [
                'name' => $name,
                'description' => null,
                'evidence' => ['local_keyword_evidence'],
                'source' => 'keyword',
            ];
        }

        foreach ($competitorEvidence as $item) {
            $name = trim((string) ($item['service'] ?? $item['name'] ?? ''));

            if ($name === '' || $this->attributeLike($name)) {
                continue;
            }

            $candidates[] = [
                'name' => $name,
                'description' => null,
                'evidence' => ['competitor_observation'],
                'source' => 'competitor',
            ];
        }

        return $candidates;
    }

    private function attributeLike(string $value): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $value)));

        return in_array($value, self::ATTRIBUTE_LIKE, true)
            || collect(self::ATTRIBUTE_LIKE)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    private function promotionalLike(string $value): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $value)));

        return collect(['promotion', 'promotions', 'coupon', 'coupons', 'discount', 'discounts', 'specials', 'sale'])
            ->contains(fn (string $term): bool => str_contains($value, $term));
    }

    private function genericHeadingLike(string $value): bool
    {
        return in_array($this->normalize($value), [
            'services',
            'our services',
            'work',
            'our work',
            'products',
            'our products',
        ], true);
    }

    private function navigationLike(string $value): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $value)));

        if (in_array($value, self::NAVIGATION_LIKE, true)) {
            return true;
        }

        return collect(self::NON_SERVICE_PATTERNS)->contains(
            fn (string $pattern): bool => str_contains($value, $pattern),
        );
    }

    /**
     * A heading or phrase that reads as a placeholder, slogan or promotional
     * statement rather than a concrete, selectable service.
     */
    private function nonServiceLike(string $value): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $value)));

        if ($value === '') {
            return true;
        }

        foreach (self::PLACEHOLDER_LIKE as $term) {
            if (str_contains($value, $term)) {
                return true;
            }
        }

        if (preg_match('/^(we|our|your)\s+(build|create|make|deliver|provide|help|are|believe|understand|know)\b/i', $value) === 1) {
            return true;
        }

        $hasServiceSignal = preg_match(
            '/\b(service|services|repair|install|installation|clean|cleaning|restore|restoration|design|designing|build|building|diagnos|therapy|exam|examination|consult|consultation|care|treatment|filling|crown|implant|extraction|whitening|orthodontic|root canal|pediatric|surgery|oil change|brake|tire|alignment|inspection|engine|transmission|heating|cooling|ac repair|furnace|plumbing|drain|sewer|water heater|roof|siding|window|door|electrical|wiring|lighting)\b/i',
            $value,
        ) === 1;

        return ! $hasServiceSignal
            && collect(self::SLOGAN_LIKE)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    private function isBusinessTitle(string $value, string $normalizedBusiness): bool
    {
        if ($normalizedBusiness === '' || mb_strlen($normalizedBusiness) < 8) {
            return false;
        }

        return str_starts_with($this->normalize($value), $normalizedBusiness);
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', ' ', $value)));
    }

    private function slug(string $value): string
    {
        $tokens = collect(preg_split('/\s+/', mb_strtolower(trim($value))) ?: [])
            ->map(fn (string $token): string => (string) preg_replace('/[^a-z0-9]/', '', $token))
            ->filter(fn (string $token): bool => $token !== '')
            ->sort()
            ->values()
            ->all();

        return implode('-', $tokens);
    }

    private function semanticDifference(string $left, string $right): bool
    {
        $a = $this->tokens($left);
        $b = $this->tokens($right);

        if ($a === [] || $b === []) {
            return true;
        }

        $shared = count(array_intersect($a, $b));

        return $shared / max(1, min(count($a), count($b))) < 0.7;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $value): array
    {
        return collect(preg_split('/\s+/', mb_strtolower(trim($value))) ?: [])
            ->map(fn (string $token): string => (string) preg_replace('/[^a-z0-9]/', '', $token))
            ->filter(fn (string $token): bool => $token !== '' && mb_strlen($token) > 1)
            ->unique()
            ->values()
            ->all();
    }
}
