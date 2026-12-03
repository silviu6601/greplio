<?php

namespace App\Services\ProfileAudit;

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
        'reservations',
        'appointments',
        'languages',
        'breakfast',
        'lunch',
        'dinner',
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
        $websiteServices = $this->websiteServices($website);
        $candidates = $this->candidates($confirmed, $websiteServices, $keywordEvidence, $competitorEvidence);
        $services = [];

        foreach ($existing as $existingService) {
            $slug = $this->slug($existingService['name']);
            $services[$slug] = [
                'id' => $slug,
                'name' => $existingService['name'],
                'description' => $existingService['description'] ?? '',
                'status' => 'existing_appropriate',
                'evidence' => ['authorized_profile.service_items'],
                'reason' => 'Already listed and no conflicting evidence requires a change.',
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
                'name' => trim((string) (is_array($service) ? ($service['name'] ?? '') : $service)),
                'description' => is_array($service) ? (string) ($service['description'] ?? '') : '',
            ])
            ->filter(fn (array $service): bool => $service['name'] !== '')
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
    private function websiteServices(array $website): array
    {
        $services = [];

        foreach ((array) ($website['pages'] ?? []) as $page) {
            $text = (string) ($page['text'] ?? '');
            $headings = (array) ($page['headings'] ?? []);

            foreach ($headings as $heading) {
                $heading = trim((string) $heading);

                if ($heading === '' || $this->attributeLike($heading) || mb_strlen($heading) > 80) {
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
                    if ($this->attributeLike($phrase)) {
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

        $sentence = trim((string) preg_replace('/\s+/u', ' ', $text));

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
        $normalize = static fn (string $value): string => (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($value)));

        return $normalize($left) !== $normalize($right);
    }
}
