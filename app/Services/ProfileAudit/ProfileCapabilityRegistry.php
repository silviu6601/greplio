<?php

namespace App\Services\ProfileAudit;

class ProfileCapabilityRegistry
{
    private const DEFINITION_DATE = '2026-12-02';

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitionsFor(array $profile, string $mode = 'connected'): array
    {
        $definitions = collect($this->baseDefinitions())
            ->filter(fn (array $definition): bool => $this->appliesToProfile($definition, $profile, $mode))
            ->keyBy('id')
            ->all();
        $seen = [];

        foreach ((array) data_get($profile, 'available_attributes', []) as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $id = (string) ($attribute['parent'] ?? data_get($attribute, 'attribute.name', ''));

            if ($id === '' || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $key = 'attribute.'.substr(hash('sha256', $id), 0, 16);
            $deprecated = (bool) ($attribute['deprecated'] ?? false);
            $definitions[$key] = [
                ...$this->definition(
                    id: $key,
                    googleIdentifier: $id,
                    section: $this->attributeSection((string) ($attribute['groupDisplayName'] ?? 'Other attributes')),
                    dataType: (string) ($attribute['valueType'] ?? data_get($attribute, 'attribute.valueType', 'UNKNOWN')),
                    supportedValues: $this->attributeValues($attribute),
                    readCapability: $mode === 'connected' ? 'documented' : 'public_observed',
                    createCapability: $mode === 'connected' ? 'supported' : 'not_available',
                    updateCapability: $mode === 'connected' ? 'supported' : 'not_available',
                    deleteCapability: 'not_available',
                    endpoint: $mode === 'connected'
                        ? 'PATCH /api/v1/misc/google-business/location/attributes'
                        : 'POST /v3/business_data/google/my_business_info/live',
                    risk: $this->attributeRisk((string) ($attribute['groupDisplayName'] ?? '')),
                    approval: 'specific_customer_authorization',
                    implementationStatus: $mode === 'connected' ? 'typed_dynamic_attribute' : 'public_observation',
                ),
                'label' => (string) ($attribute['displayName'] ?? data_get($attribute, 'attribute.displayName', $id)),
                'group' => (string) ($attribute['groupDisplayName'] ?? 'Other attributes'),
                'repeatable' => (bool) ($attribute['repeatable'] ?? false),
                'status' => $deprecated ? 'deprecated' : 'supported',
                'authorized_path' => null,
                'public_path' => null,
                'attribute_id' => $id,
            ];
        }

        return $definitions;
    }

    public function version(): string
    {
        return (string) config('profile_audit.registry_version', '2026.12.02.1');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function baseDefinitions(): array
    {
        $definitions = [
            'business_name' => $this->definition(
                'business_name', 'title', 'Business identity', 'string',
                null, 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'primary_category' => $this->definition(
                'primary_category', 'categories.primaryCategory.name', 'Categories', 'provider_category',
                null, 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'secondary_categories' => $this->definition(
                'secondary_categories', 'categories.additionalCategories', 'Categories', 'array<provider_category>',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'description' => $this->definition(
                'description', 'profile.description', 'Business description', 'string',
                ['max_characters' => 750], 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location', 'medium', 'specific_customer_authorization',
            ),
            'opening_date' => $this->definition(
                'opening_date', 'openInfo.openingDate', 'Business identity', 'date',
                null, 'supported', 'supported', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'open_status' => $this->definition(
                'open_status', 'openInfo.status', 'Business identity', 'string',
                ['OPEN', 'CLOSED_PERMANENTLY', 'CLOSED_TEMPORARILY'], 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'address' => $this->definition(
                'address', 'storefrontAddress', 'Business identity', 'structured_address',
                null, 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'coordinates' => $this->definition(
                'coordinates', 'latlng', 'Business identity', 'latlng',
                null, 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'service_area' => $this->definition(
                'service_area', 'serviceArea', 'Business identity', 'service_area',
                null, 'supported', 'not_available', 'supported', 'not_available',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'relationships' => $this->definition(
                'relationships', 'relationshipData', 'Business identity', 'relationship_data',
                null, 'supported', 'not_available', 'not_available', 'not_available',
                'GET /api/v1/misc/google-business/location', 'high', 'none',
            ),
            'verification_status' => $this->definition(
                'verification_status', 'metadata.hasVoiceOfMerchant', 'Verification and status', 'boolean',
                null, 'documented', 'not_available', 'not_available', 'not_available',
                'GET /api/v1/misc/google-business/location', 'high', 'none', 'provider_metadata_only',
            ),
            'pending_google_edits' => $this->definition(
                'pending_google_edits', 'metadata.hasPendingEdits', 'Verification and status', 'boolean',
                null, 'documented', 'not_available', 'not_available', 'not_available',
                'GET /api/v1/misc/google-business/location', 'high', 'none', 'provider_metadata_only',
            ),
            'primary_phone' => $this->definition(
                'primary_phone', 'phoneNumbers.primaryPhone', 'Contact and conversion', 'phone',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'additional_phones' => $this->definition(
                'additional_phones', 'phoneNumbers.additionalPhones', 'Contact and conversion', 'array<phone>',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'website' => $this->definition(
                'website', 'websiteUri', 'Contact and conversion', 'url',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location', 'high', 'specific_customer_authorization',
            ),
            'regular_hours' => $this->definition(
                'regular_hours', 'regularHours', 'Opening hours', 'opening_hours',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location/hours', 'high', 'specific_customer_authorization',
            ),
            'special_hours' => $this->definition(
                'special_hours', 'specialHours', 'Opening hours', 'special_opening_hours',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location/hours', 'high', 'specific_customer_authorization',
            ),
            'more_hours' => $this->definition(
                'more_hours', 'moreHours', 'Opening hours', 'array<additional_hours>',
                null, 'supported', 'supported', 'supported', 'supported',
                'PATCH /api/v1/misc/google-business/location/hours', 'high', 'specific_customer_authorization',
                null, 'At least one category-provided moreHoursType must apply.',
            ),
            'services' => $this->definition(
                'services', 'serviceItems', 'Services and products', 'service_items',
                null, 'supported', 'eligibility_dependent', 'eligibility_dependent', 'eligibility_dependent',
                'PATCH /api/v1/misc/google-business/location/service-list', 'high', 'specific_customer_authorization',
                'implemented_when_capability_confirmed',
            ),
            'food_menus' => $this->definition(
                'food_menus', 'foodMenus', 'Services and products', 'food_menus',
                null, 'supported', 'eligibility_dependent', 'eligibility_dependent', 'eligibility_dependent',
                'PATCH /api/v1/misc/google-business/location/food-menus', 'medium', 'specific_customer_authorization',
                'read_only_adapter', null, ['restaurant', 'cafe', 'coffee', 'bakery', 'food', 'pizza', 'bar'],
            ),
            'media' => $this->definition(
                'media', 'mediaItems', 'Photos and video', 'media_inventory',
                null, 'supported', 'documented', 'documented', 'documented',
                'GET /api/v1/misc/google-business/media', 'medium', 'customer_upload', 'read_only_adapter',
            ),
            'reviews' => $this->definition(
                'reviews', 'reviews', 'Reviews and reputation', 'review_summary',
                null, 'eligibility_dependent', 'not_available', 'not_available', 'not_available',
                'GET /api/v1/misc/google-business/reviews', 'medium', 'none', 'recent_import_only',
            ),
            'public_qanda' => $this->definition(
                'public_qanda', 'public_questions_and_answers', 'Questions and answers', 'public_observation',
                null, 'eligibility_dependent', 'retired', 'retired', 'retired',
                'POST /v3/business_data/google/questions_and_answers/live', 'medium', 'none', 'public_observation_not_implemented',
            ),
            'posts' => $this->definition(
                'posts', 'localPosts', 'Posts and content', 'post_history',
                null, 'documented', 'deferred', 'deferred', 'deferred',
                'GET /api/v1/misc/google-business/posts', 'medium', 'specific_customer_authorization', 'deferred',
            ),
            'place_actions' => $this->definition(
                'place_actions', 'placeActionLinks', 'Contact and conversion', 'place_action_links',
                null, 'documented_unverified', 'documented', 'documented', 'documented',
                'GET /api/v1/misc/google-business/location/place-action-links', 'high',
                'specific_customer_authorization', 'not_verified',
            ),
            'performance' => $this->definition(
                'performance', 'performanceMetrics', 'Search visibility', 'metric_series',
                null, 'eligibility_dependent', 'not_available', 'not_available', 'not_available',
                'Google Business Profile Performance API', 'medium', 'none', 'not_implemented',
            ),
            'website_evidence' => $this->definition(
                'website_evidence', 'business_website', 'Website evidence', 'controlled_web_pages',
                null, 'supported', 'not_available', 'not_available', 'not_available',
                'Controlled website fetch', 'low', 'none',
            ),
            'lodging' => $this->definition(
                'lodging', 'lodging', 'Specialized capabilities', 'specialized_contract',
                null, 'eligibility_dependent', 'documented', 'documented', 'documented',
                'Google Lodging API', 'high', 'specific_customer_authorization', 'not_implemented',
                null, ['hotel', 'lodging', 'resort', 'motel', 'guest house'],
            ),
            'health_specialization' => $this->definition(
                'health_specialization', 'health_data', 'Specialized capabilities', 'specialized_contract',
                null, 'eligibility_dependent', 'not_available', 'not_available', 'not_available',
                'Provider metadata only', 'high', 'none', 'deferred',
                null, ['dentist', 'dental', 'doctor', 'clinic', 'health', 'medical', 'physician'],
            ),
        ];

        $paths = [
            'business_name' => ['authorized' => 'title', 'public' => 'business_name'],
            'primary_category' => ['authorized' => 'primary_category', 'public' => 'category'],
            'secondary_categories' => ['authorized' => 'secondary_categories'],
            'description' => ['authorized' => 'description', 'public' => 'description'],
            'opening_date' => ['authorized' => 'opening_date'],
            'open_status' => ['authorized' => 'open_status'],
            'address' => ['authorized' => 'address', 'public' => 'address'],
            'coordinates' => ['authorized' => 'coordinates', 'public' => 'location'],
            'service_area' => ['authorized' => 'service_area'],
            'relationships' => ['authorized' => 'relationship_data'],
            'verification_status' => ['authorized' => 'metadata.voice_of_merchant'],
            'pending_google_edits' => ['authorized' => 'metadata.has_pending_edits'],
            'primary_phone' => ['authorized' => 'primary_phone', 'public' => 'phone'],
            'additional_phones' => ['authorized' => 'additional_phones'],
            'website' => ['authorized' => 'website', 'public' => 'website'],
            'regular_hours' => ['authorized' => 'regular_hours', 'public' => 'work_hours'],
            'special_hours' => ['authorized' => 'special_hours'],
            'more_hours' => ['authorized' => 'more_hours'],
            'services' => ['authorized' => 'service_items', 'public' => 'services'],
            'food_menus' => ['authorized' => 'food_menus'],
            'media' => ['authorized' => 'media_items', 'public' => 'total_photos'],
            'reviews' => ['authorized' => 'reviews', 'public' => 'review_count'],
            'place_actions' => ['authorized' => 'place_actions'],
            'public_qanda' => ['public' => 'questions_and_answers'],
            'performance' => ['authorized' => 'performance'],
        ];

        foreach ($paths as $id => $definitionPaths) {
            $definitions[$id]['authorized_path'] = $definitionPaths['authorized'] ?? null;
            $definitions[$id]['public_path'] = $definitionPaths['public'] ?? null;
        }

        return $definitions;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $profile
     */
    private function appliesToProfile(array $definition, array $profile, string $mode): bool
    {
        if ($mode === 'public'
            && blank($definition['public_path'])
            && $definition['id'] !== 'website_evidence'
            && $definition['section'] !== 'Specialized capabilities'
            && ! str_starts_with((string) $definition['id'], 'attribute.')) {
            return false;
        }

        $categories = (array) data_get($definition, 'category_applicability', []);

        if ($categories === []) {
            return true;
        }

        $category = mb_strtolower((string) (
            data_get($profile, 'primary_category.displayName')
            ?? data_get($profile, 'primary_category.name')
            ?? data_get($profile, 'category')
            ?? ''
        ));

        return collect($categories)->contains(fn (string $token): bool => str_contains($category, $token));
    }

    /**
     * @param  array<int, mixed>|null  $supportedValues
     * @param  array<int, string>  $categoryApplicability
     * @return array<string, mixed>
     */
    private function definition(
        string $id,
        string $googleIdentifier,
        string $section,
        string $dataType,
        ?array $supportedValues,
        string $readCapability,
        string $createCapability,
        string $updateCapability,
        string $deleteCapability,
        string $endpoint,
        string $risk,
        string $approval,
        ?string $implementationStatus = null,
        ?string $eligibility = null,
        array $categoryApplicability = [],
    ): array {
        return [
            'id' => $id,
            'google_identifier' => $googleIdentifier,
            'section' => $section,
            'provider' => 'google_business_profile',
            'documentation_url' => 'https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations',
            'endpoint' => $endpoint,
            'data_type' => $dataType,
            'supported_values' => $supportedValues,
            'category_applicability' => $categoryApplicability,
            'geographic_applicability' => 'provider_dynamic',
            'eligibility_requirements' => $eligibility,
            'read_capability' => $readCapability,
            'create_capability' => $createCapability,
            'update_capability' => $updateCapability,
            'delete_capability' => $deleteCapability,
            'required_permissions' => ['business.manage'],
            'verification_method' => 'Read back the exact field and compare its normalized value.',
            'risk' => $risk,
            'approval_requirements' => $approval,
            'retention_class' => 'provider_content',
            'discovery_date' => self::DEFINITION_DATE,
            'last_verified_date' => self::DEFINITION_DATE,
            'capability_version' => $this->version(),
            'status' => 'supported',
            'implementation_status' => $implementationStatus ?? 'implemented',
            'authorized_path' => null,
            'public_path' => null,
        ];
    }

    private function attributeSection(string $group): string
    {
        return match (true) {
            in_array($group, ['Accessibility', 'Parking'], true) => 'Accessibility and parking',
            in_array($group, ['Payments', 'Service options', 'Planning'], true) => 'Service options and payments',
            in_array($group, ['Offerings', 'Dining options', 'Amenities', 'Children', 'Pets'], true) => 'Amenities and offerings',
            $group === 'Place page URLs' => 'Contact and conversion',
            $group === 'From the business' => 'Business identity',
            default => 'Attributes',
        };
    }

    /**
     * @param  array<string, mixed>  $attribute
     * @return array<int, mixed>|null
     */
    private function attributeValues(array $attribute): ?array
    {
        $values = collect((array) ($attribute['valueMetadata'] ?? []))
            ->map(fn (array $metadata): mixed => $metadata['value'] ?? null)
            ->filter(fn (mixed $value): bool => $value !== null)
            ->values()
            ->all();

        return $values === [] ? null : $values;
    }

    private function attributeRisk(string $group): string
    {
        return in_array($group, ['From the business', 'Accessibility', 'Payments', 'Place page URLs'], true)
            ? 'high'
            : 'medium';
    }
}
