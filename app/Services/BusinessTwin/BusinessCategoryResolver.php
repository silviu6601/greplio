<?php

namespace App\Services\BusinessTwin;

use App\Models\GoogleCategoryLabel;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Resolves the canonical Google category identities of a location and their official
 * localized labels. Identity and label are never the same thing: a label is only a display
 * string, while the identity is the stable `categories/gcid:...` value that Google itself
 * uses.
 */
class BusinessCategoryResolver
{
    public const STATUS_LOCALIZED = 'authoritative_localized';

    public const STATUS_ID_ONLY = 'canonical_id_only';

    public const STATUS_LABEL_ONLY = 'label_only';

    public const STATUS_AMBIGUOUS = 'ambiguous';

    public const STATUS_UNRESOLVED = 'unresolved';

    public const STATUS_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public function __construct(
        private readonly BundleSocialClient $client,
        private readonly BusinessMarketResolver $market,
    ) {}

    /**
     * @return array{primary: array<string, mixed>|null, additional: array<int, array<string, mixed>>, status: string}
     */
    public function resolve(Location $location): array
    {
        $snapshot = $this->connectedSnapshot($location);
        $primary = $this->primaryIdentity($snapshot);
        $additional = $this->additionalIdentities($snapshot);
        $public = $this->publicIdentities($location);

        // Retained authorized identities win; the public listing fills gaps only when the
        // connected profile did not carry an identity for the same position.
        if ($primary === null && isset($public['primary'])) {
            $primary = $public['primary'];
        }
        $additional = $this->mergeAdditional($additional, $public['additional'] ?? []);
        // The primary category is never an additional category: the same identity cannot be both.
        $primaryId = (string) ($primary['canonical_id'] ?? '');
        if ($primaryId !== '') {
            $additional = array_values(array_filter(
                $additional,
                fn (array $identity): bool => $this->canonicalId((string) ($identity['canonical_id'] ?? '')) !== $this->canonicalId($primaryId),
            ));
        }

        $market = $this->market->resolve($location);
        $region = (string) ($market['country_code'] ?? '');
        $language = (string) ($market['language'] ?? '');

        $primary = $primary === null ? null : $this->localize($location, $primary, $region, $language);
        $additional = array_map(
            fn (array $identity): array => $this->localize($location, $identity, $region, $language),
            $additional,
        );

        return [
            'primary' => $primary,
            'additional' => $additional,
            'status' => $this->status([$primary, ...$additional]),
        ];
    }

    public function connectedSnapshot(Location $location): ?ProfileSnapshot
    {
        return $location->isGoogleConnected()
            ? $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first()
            : null;
    }

    /** @return array{primary: array<string, mixed>|null, additional: array<int, array<string, mixed>>} */
    public function publicIdentities(Location $location): array
    {
        $twin = app(BusinessTwinService::class)->latest($location);
        $public = (array) $twin?->public_profile;
        $ids = array_values(array_filter(array_map(
            fn (mixed $id): string => $this->canonicalId((string) $id),
            (array) data_get($public, 'categories.category_ids', []),
        )));
        $labels = array_values(array_filter(array_map('trim', (array) data_get($public, 'categories.additional', []))));
        $primaryLabel = trim((string) data_get($public, 'categories.primary', ''));

        $additional = [];
        foreach ($ids as $index => $id) {
            $additional[] = [
                'canonical_id' => $id,
                'original_label' => $labels[$index] ?? null,
                'source' => 'dataforseo:my_business_info',
                'observed_at' => $twin?->profile_observed_at?->toIso8601String(),
                'resolution' => self::STATUS_ID_ONLY,
            ];
        }

        return [
            'primary' => $primaryLabel === '' ? null : [
                'canonical_id' => $ids[0] ?? null,
                'original_label' => $primaryLabel,
                'source' => 'dataforseo:my_business_info',
                'observed_at' => $twin?->profile_observed_at?->toIso8601String(),
                'resolution' => ($ids[0] ?? null) === null ? self::STATUS_LABEL_ONLY : self::STATUS_ID_ONLY,
            ],
            'additional' => $additional,
        ];
    }

    /**
     * Fetch and cache the official localized label for one canonical identity. The request is
     * made only with exact `names` identities, never with a display-name filter.
     *
     * @param  array<string, mixed>  $identity
     * @return array<string, mixed>
     */
    private function localize(Location $location, array $identity, string $region, string $language): array
    {
        $id = (string) ($identity['canonical_id'] ?? '');
        $id = $this->canonicalId($id);
        $identity['canonical_id'] = $id;

        if ($id === '') {
            return $identity + ['resolution' => self::STATUS_LABEL_ONLY, 'localized_label' => null];
        }

        $cached = GoogleCategoryLabel::query()
            ->where('canonical_id', $id)
            ->where('region', $region)
            ->where('language', $language)
            ->first();
        $stale = $cached !== null && ($cached->observed_at === null || $cached->observed_at->lt(now()->subDays((int) config('services.business_twin.category_label_stale_days', 30))));
        if ($cached !== null && ! $stale) {
            $identity['localized_label'] = $cached->localized_label;
            $identity['localized_source'] = $cached->source;
            $identity['localized_observed_at'] = $cached->observed_at?->toIso8601String();
            $identity['resolution'] = self::STATUS_LOCALIZED;

            return $identity;
        }
        if ($cached !== null && $stale && ! $this->client->isConfigured()) {
            // Still the best known label when the provider cannot be asked again.
            $identity['localized_label'] = $cached->localized_label;
            $identity['localized_source'] = $cached->source;
            $identity['localized_observed_at'] = $cached->observed_at?->toIso8601String();
            $identity['resolution'] = self::STATUS_LOCALIZED;

            return $identity;
        }

        if (! $this->client->isConfigured() || ! $location->isGoogleConnected() || blank($location->bundle_team_id) || $region === '' || $language === '') {
            return $identity + ['resolution' => self::STATUS_ID_ONLY, 'localized_label' => null];
        }

        try {
            $answer = $this->client->getGoogleBusinessAvailableCategories(
                (string) $location->bundle_team_id,
                $region,
                $language,
                names: [$id],
            );
            $rows = $this->catalogRows($answer);
            $label = null;
            foreach ($rows as $row) {
                if ($this->canonicalId((string) ($row['name'] ?? $row['id'] ?? '')) === $id) {
                    $label = trim((string) ($row['displayName'] ?? $row['localizedDisplayName'] ?? $row['display_name'] ?? ''));
                    break;
                }
            }

            if ($label === '') {
                return $identity + ['resolution' => self::STATUS_ID_ONLY, 'localized_label' => null];
            }

            GoogleCategoryLabel::query()->updateOrCreate(
                ['canonical_id' => $id, 'region' => $region, 'language' => $language],
                [
                    'localized_label' => $label,
                    'original_label' => $identity['original_label'] ?? null,
                    'source' => 'bundle_social:categories/available',
                    'payload' => $answer,
                    'observed_at' => now(),
                ],
            );
            $identity['localized_label'] = $label;
            $identity['localized_source'] = 'bundle_social:categories/available';
            $identity['localized_observed_at'] = now()->toIso8601String();
            $identity['resolution'] = self::STATUS_LOCALIZED;

            return $identity;
        } catch (BundleSocialException|Throwable $exception) {
            report($exception);

            return $identity + ['resolution' => self::STATUS_ID_ONLY, 'localized_label' => null, 'localized_error' => Str::limit($exception->getMessage(), 160)];
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function catalogRows(array $answer): array
    {
        foreach (['items', 'categories', 'data', 'results'] as $key) {
            if (is_array($answer[$key] ?? null) && $answer[$key] !== []) {
                $value = $answer[$key];
                if (is_array(reset($value))) {
                    return array_values($value);
                }
            }
        }

        return [];
    }

    /** @return array<string, mixed>|null */
    private function primaryIdentity(?ProfileSnapshot $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $normalized = (array) $snapshot->normalized;
        $category = (array) data_get($normalized, 'primary_category', []);
        $id = $this->canonicalId((string) ($category['name'] ?? ''));
        if ($id === '') {
            // `category_validation` also carries the identity and display name.
            $validated = collect((array) data_get($normalized, 'category_validation', []))
                ->first(fn (array $row): bool => $this->canonicalId((string) ($row['name'] ?? '')) !== '');
            $id = $validated === null ? '' : $this->canonicalId((string) $validated['name']);
            $category = $validated ?? $category;
        }
        $label = trim((string) ($category['displayName'] ?? $category['localizedDisplayName'] ?? ''));
        if ($id === '' && $label === '') {
            return null;
        }

        return [
            'canonical_id' => $id,
            'original_label' => $label !== '' ? $label : null,
            'source' => 'bundle_social:profile',
            'observed_at' => $snapshot->captured_at?->toIso8601String(),
            'resolution' => $id === '' ? self::STATUS_LABEL_ONLY : self::STATUS_ID_ONLY,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function additionalIdentities(?ProfileSnapshot $snapshot): array
    {
        if ($snapshot === null) {
            return [];
        }
        $rows = [];
        foreach ((array) data_get($snapshot->normalized, 'secondary_categories', []) as $category) {
            if (! is_array($category)) {
                continue;
            }
            $id = $this->canonicalId((string) ($category['name'] ?? ''));
            $label = trim((string) ($category['displayName'] ?? $category['localizedDisplayName'] ?? ''));
            if ($id === '' && $label === '') {
                continue;
            }
            $rows[] = [
                'canonical_id' => $id,
                'original_label' => $label !== '' ? $label : null,
                'source' => 'bundle_social:profile',
                'observed_at' => $snapshot->captured_at?->toIso8601String(),
                'resolution' => $id === '' ? self::STATUS_LABEL_ONLY : self::STATUS_ID_ONLY,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $additional
     * @param  array<int, array<string, mixed>>  $public
     * @return array<int, array<string, mixed>>
     */
    private function mergeAdditional(array $additional, array $public): array
    {
        $known = array_flip(array_filter(array_map(fn (array $row): string => (string) ($row['canonical_id'] ?? ''), $additional)));
        foreach ($public as $row) {
            $id = (string) ($row['canonical_id'] ?? '');
            if ($id !== '' && isset($known[$id])) {
                continue;
            }
            $additional[] = $row;
            $known[$id] = true;
        }

        // Deduplicate by exact canonical identity, keeping the authorized source first.
        $kept = [];
        foreach ($additional as $row) {
            $id = (string) ($row['canonical_id'] ?? '');
            if ($id === '') {
                $id = 'label:'.Str::lower(Str::ascii((string) ($row['original_label'] ?? '')));
            }
            $kept[$id] ??= $row;
        }

        return array_values($kept);
    }

    /** @param  array<int, array<string, mixed>|null>  $identities */
    private function status(array $identities): string
    {
        $statuses = array_values(array_filter(array_map(
            fn (?array $identity): ?string => $identity['resolution'] ?? null,
            $identities,
        )));
        if ($statuses === []) {
            return self::STATUS_UNRESOLVED;
        }
        if (in_array(self::STATUS_LOCALIZED, $statuses, true)) {
            return self::STATUS_LOCALIZED;
        }
        if (in_array(self::STATUS_AMBIGUOUS, $statuses, true)) {
            return self::STATUS_AMBIGUOUS;
        }
        if (in_array(self::STATUS_ID_ONLY, $statuses, true)) {
            return self::STATUS_ID_ONLY;
        }

        return self::STATUS_LABEL_ONLY;
    }

    private function canonicalId(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        // Google category identities always normalize to `categories/gcid:<slug>` regardless of
        // whether the provider sent `categories/gcid:...` or just `gcid:...`. Numeric DataForSEO
        // category ids stay distinct and are never compared as though they were the same format.
        if (preg_match('/gcid:([a-z0-9_]+)/', $value, $matches) === 1) {
            return 'categories/gcid:'.$matches[1];
        }

        return $value;
    }
}
