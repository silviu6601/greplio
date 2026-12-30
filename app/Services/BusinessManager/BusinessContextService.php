<?php

namespace App\Services\BusinessManager;

use App\Models\BusinessAiState;
use App\Models\BusinessFact;
use App\Models\BusinessManagerEvent;
use App\Models\Location;
use App\Services\BusinessTwin\ServiceAliases;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BusinessContextService
{
    private const REQUIRED_FACTS = [
        'primary_category',
        'services',
        'opening_hours',
        'website',
        'business_description',
        'review_summary',
        'media',
    ];

    public function __construct(
        private readonly GoogleBusinessConnectionService $googleBusiness,
        private readonly GoogleProfileReadService $profiles,
    ) {}

    public function state(Location $location): BusinessAiState
    {
        return BusinessAiState::query()->firstOrCreate(
            ['location_id' => $location->getKey()],
            [
                'tenant_id' => $location->tenant_id,
                'status' => $location->isGoogleConnected() ? 'active' : 'disconnected',
                'assessment_status' => 'idle',
                'assessment_frequency' => 'weekly',
                'next_assessment_at' => now(),
            ],
        );
    }

    /**
     * Retrieve only provider-supported identity/location fields. Unsupported
     * profile fields are recorded as unknown, never invented.
     *
     * @return array<int, array<string, mixed>>
     */
    public function refresh(Location $location, bool $reuseFresh = true): array
    {
        $state = $this->state($location);

        if (! $location->isGoogleConnected()) {
            $state->forceFill([
                'status' => 'disconnected',
                'assessment_status' => 'idle',
                'next_assessment_at' => null,
            ])->save();
            $this->recordUnknownFacts($location);

            return $this->snapshot($location);
        }

        if ($reuseFresh && $this->providerFactsAreFresh($location)) {
            return $this->snapshot($location);
        }

        $selection = $this->googleBusiness->locationChannelSelection($location);
        $channel = $selection['selected_channel'];

        if ($channel === null) {
            throw new \RuntimeException('The connected Google business could not be verified.');
        }

        DB::transaction(function () use ($location, $channel): void {
            $now = now();
            $freshUntil = $now->copy()->addHours(12);
            $this->putFact($location, 'business_name', ['text' => $channel['name']], 'identity', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:GET /social-account/by-type', 'bundle.social Google Business channel', $now, verifiedAt: $now, freshUntil: $freshUntil);
            $this->putFact($location, 'google_location_id', ['id' => $channel['id']], 'identity', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:socialAccount.externalId', 'bundle.social Google Business channel', $now, verifiedAt: $now, freshUntil: $freshUntil);

            if (filled($channel['address'] ?? null)) {
                $this->putFact($location, 'address', ['text' => $channel['address']], 'identity', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:GET /social-account/by-type', 'bundle.social Google Business channel', $now, verifiedAt: $now, freshUntil: $freshUntil);
            } else {
                $this->putUnknown($location, 'address', 'identity');
            }

            if (filled($channel['avatar_url'] ?? null)) {
                $this->putFact($location, 'media', ['avatar_url' => $channel['avatar_url']], 'media', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:GET /social-account/by-type', 'bundle.social Google Business channel', $now, verifiedAt: $now, freshUntil: $freshUntil);
            } else {
                $this->putUnknown($location, 'media', 'media');
            }
        });

        $this->persistAuthorizedProfileFacts($location);
        $this->recordUnknownFacts($location);

        return $this->snapshot($location);
    }

    /**
     * Enrich the durable business context with the authorized Google profile
     * fields the connected provider actually returns. A profile read failure
     * never discards the identity facts already collected and never invents a
     * missing value; those facts simply remain unknown.
     */
    private function persistAuthorizedProfileFacts(Location $location): void
    {
        try {
            $snapshot = $this->profiles->freshSnapshot($location);
        } catch (\Throwable) {
            return;
        }

        if ($snapshot->status === 'failed' || (array) ($snapshot->normalized ?? []) === []) {
            return;
        }

        $normalized = (array) $snapshot->normalized;
        $now = now();
        $freshUntil = $now->copy()->addHours(12);

        $category = data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name'));

        if (filled($category)) {
            $this->putFact($location, 'primary_category', ['name' => (string) $category], 'profile', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);
        }

        $put = fn (string $key, array $value, string $category = 'profile') => $this->putFact($location, $key, $value, $category, BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);

        // Only services set on the profile. An empty list is a known answer, not a missing one.
        if (array_key_exists('service_items', $normalized)) {
            $put('services', ['items' => $this->authorizedServices($normalized)]);
        }
        $suggestions = collect((array) data_get($normalized, 'primary_category.serviceTypes', []))->pluck('displayName')->filter()->values()->all();

        if ($suggestions !== []) {
            // Google's catalogue for the category: possibilities, never offerings.
            $put('category_service_suggestions', ['items' => $suggestions, 'offered' => 'unconfirmed']);
        }

        foreach ([
            'primary_phone' => 'primary_phone', 'additional_phones' => 'additional_phones', 'secondary_categories' => 'additional_categories',
            'special_hours' => 'special_hours', 'current_attributes' => 'attributes_set', 'place_actions' => 'action_links',
            'service_area' => 'service_area', 'search_keywords' => 'google_search_terms', 'food_menus' => 'food_menus',
        ] as $field => $key) {
            if (filled(data_get($normalized, $field))) {
                $put($key, ['value' => data_get($normalized, $field)]);
            }
        }

        if (filled(data_get($normalized, 'regular_hours'))) {
            $this->putFact($location, 'opening_hours', ['regular_hours' => data_get($normalized, 'regular_hours')], 'profile', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);
        }

        if (filled(data_get($normalized, 'website'))) {
            $this->putFact($location, 'website', ['url' => (string) data_get($normalized, 'website')], 'profile', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);
        }

        if (filled(data_get($normalized, 'description'))) {
            $this->putFact($location, 'business_description', ['text' => (string) data_get($normalized, 'description')], 'profile', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);
        }

        if (is_numeric(data_get($normalized, 'media_count'))) {
            $this->putFact($location, 'media', [
                'avatar_url' => $this->currentAvatar($location),
                'media_count' => (int) data_get($normalized, 'media_count'),
            ], 'media', BusinessFact::VERIFIED_PROVIDER, 'bundle.social:google_profile_read', 'Authorized Google Business Profile', $now, verifiedAt: $now, freshUntil: $freshUntil);
        }
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<int, string>
     */
    private function authorizedServices(array $normalized): array
    {
        return collect((array) data_get($normalized, 'service_items', []))
            ->map(function (mixed $service): string {
                if (! is_array($service)) {
                    return (string) $service;
                }
                $type = (string) data_get($service, 'structuredServiceItem.serviceTypeId');

                return (string) (data_get($service, 'freeFormServiceItem.label.displayName') ?: ($service['name'] ?? $service['displayName'] ?? '')
                    ?: Str::of($type)->after(':')->replace('_', ' ')->ucfirst());
            })
            ->filter(fn (string $service): bool => trim($service) !== '')->unique()->values()->all();
    }

    private function currentAvatar(Location $location): ?string
    {
        $media = BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'media')
            ->current()
            ->first();

        return is_array($media?->value) ? (string) ($media->value['avatar_url'] ?? '') : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function snapshot(Location $location): array
    {
        return BusinessFact::query()
            ->whereBelongsTo($location)
            ->current()
            // Matching data, not a fact about the business.
            ->where('category', '!=', ServiceAliases::CATEGORY)
            ->orderBy('category')
            ->orderBy('key')
            ->get()
            ->map(fn (BusinessFact $fact): array => [
                'key' => $fact->key,
                'category' => $fact->category,
                'value' => $fact->value,
                'source_type' => $fact->source_type,
                'source_reference' => $fact->source_reference,
                'source_title' => $fact->source_title,
                'observed_at' => $fact->observed_at?->toIso8601String(),
                'confirmed_at' => $fact->confirmed_at?->toIso8601String(),
                'verified_at' => $fact->verified_at?->toIso8601String(),
                'fresh_until' => $fact->fresh_until?->toIso8601String(),
                'verification_status' => $fact->verification_status,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public function putFact(
        Location $location,
        string $key,
        array $value,
        string $category,
        string $sourceType,
        string $sourceReference,
        string $sourceTitle,
        \DateTimeInterface $observedAt,
        ?\DateTimeInterface $confirmedAt = null,
        ?\DateTimeInterface $verifiedAt = null,
        ?\DateTimeInterface $freshUntil = null,
    ): BusinessFact {
        return DB::transaction(function () use ($location, $key, $value, $category, $sourceType, $sourceReference, $sourceTitle, $observedAt, $confirmedAt, $verifiedAt, $freshUntil): BusinessFact {
            $current = BusinessFact::query()
                ->whereBelongsTo($location)
                ->where('key', $key)
                ->current()
                ->lockForUpdate()
                ->first();

            if ($current?->source_type === BusinessFact::VERIFIED_PROVIDER
                && $sourceType === BusinessFact::AI_HYPOTHESIS) {
                throw new \LogicException('An AI hypothesis cannot replace a verified provider fact.');
            }

            if ($current?->source_type === BusinessFact::VERIFIED_PROVIDER
                && $sourceType === BusinessFact::CUSTOMER_CONFIRMED
                && in_array($key, ['business_name', 'google_location_id', 'address'], true)) {
                throw new \LogicException('A customer confirmation cannot replace a verified provider identity fact.');
            }

            if ($current !== null
                && $current->source_type === $sourceType
                && $current->source_reference === $sourceReference
                && $current->source_title === $sourceTitle
                && $current->value === $value
                && ($sourceType === BusinessFact::UNKNOWN || $current->fresh_until?->isFuture())) {
                return $current;
            }

            $version = (int) BusinessFact::query()->whereBelongsTo($location)->where('key', $key)->max('version') + 1;
            $current?->forceFill(['superseded_at' => now()])->save();

            $fact = BusinessFact::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'key' => $key,
                'version' => $version,
                'category' => $category,
                'value' => $value,
                'source_type' => $sourceType,
                'source_reference' => $sourceReference,
                'source_title' => $sourceTitle,
                'observed_at' => $observedAt,
                'confirmed_at' => $confirmedAt,
                'verified_at' => $verifiedAt,
                'fresh_until' => $freshUntil,
                'retention_expires_at' => in_array($sourceType, [
                    BusinessFact::VERIFIED_PROVIDER,
                    BusinessFact::PUBLIC_OBSERVATION,
                ], true)
                    ? now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30)))
                    : null,
                'verification_status' => match ($sourceType) {
                    BusinessFact::VERIFIED_PROVIDER => 'verified',
                    BusinessFact::CUSTOMER_CONFIRMED => 'customer_confirmed',
                    BusinessFact::PUBLIC_OBSERVATION => 'observed',
                    BusinessFact::AI_HYPOTHESIS => 'hypothesis',
                    default => 'unknown',
                },
            ]);

            BusinessManagerEvent::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'event' => 'business_fact_updated',
                'subject_type' => $fact->getMorphClass(),
                'subject_id' => $fact->getKey(),
                'data' => ['key' => $key, 'source_type' => $sourceType, 'version' => $version],
            ]);

            return $fact;
        });
    }

    public function pause(Location $location, string $status = 'paused'): void
    {
        $state = $this->state($location);
        $state->forceFill([
            'status' => $status,
            'assessment_status' => 'idle',
            'next_assessment_at' => null,
        ])->save();
        BusinessManagerEvent::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'event' => 'business_manager_'.$status,
            'subject_type' => $state->getMorphClass(),
            'subject_id' => $state->getKey(),
        ]);
    }

    private function providerFactsAreFresh(Location $location): bool
    {
        $facts = BusinessFact::query()
            ->whereBelongsTo($location)
            ->whereIn('key', ['business_name', 'google_location_id'])
            ->current()
            ->get();

        // A profile read after these facts were saved holds answers they still call unknown.
        $readSince = $facts->isNotEmpty() && $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')
            ->where('captured_at', '>', $facts->min('observed_at'))->exists();

        return ! $readSince && $facts->count() === 2
            && $facts->every(fn (BusinessFact $fact): bool => $fact->source_type === BusinessFact::VERIFIED_PROVIDER
                && $fact->fresh_until !== null
                && $fact->fresh_until->isFuture());
    }

    private function recordUnknownFacts(Location $location): void
    {
        foreach (self::REQUIRED_FACTS as $key) {
            if (! BusinessFact::query()->whereBelongsTo($location)->where('key', $key)->current()->exists()) {
                $this->putUnknown($location, $key, str_starts_with($key, 'media') ? 'media' : 'profile');
            }
        }
    }

    private function putUnknown(Location $location, string $key, string $category): void
    {
        $this->putFact(
            $location,
            $key,
            ['unknown' => true],
            $category,
            BusinessFact::UNKNOWN,
            'not_available_from_current_integration',
            'Unknown — not supplied by the connected provider',
            now(),
        );
    }
}
