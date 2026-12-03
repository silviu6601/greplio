<?php

namespace App\Services\ProfileAudit;

class AttributeOpportunityService
{
    /**
     * Sensitive or self-identification attributes are never inferred. They are
     * excluded from automatic question generation.
     *
     * @var array<int, string>
     */
    private const SENSITIVE = [
        'lgbtq',
        'women-owned',
        'black-owned',
        'veteran',
        'latinx',
        'asian-owned',
        'native-american',
        'disability-owned',
        'self-identification',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const RELEVANCE = [
        'Accessibility' => ['wheelchair', 'accessible', 'entrance', 'assistive', 'hearing', 'braille'],
        'Parking' => ['parking', 'garage', 'lot', 'street', 'valet'],
        'Payments' => ['credit', 'debit', 'cash', 'contactless', 'card', 'pay', 'wallet'],
        'Amenities' => ['wifi', 'restroom', 'seating', 'outdoor', 'patio', 'tv', 'pet', 'kids', 'family'],
        'Service options' => ['delivery', 'pickup', 'takeout', 'takeaway', 'curbside', 'dine-in', 'appointment', 'reservation', 'book'],
        'Languages' => ['language', 'spanish', 'bilingual', 'multilingual'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $availableAttributes
     * @param  array<string, mixed>  $currentAttributes
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function opportunities(array $availableAttributes, array $currentAttributes, array $context = []): array
    {
        $currentMap = $this->currentMap($currentAttributes);
        $haystack = mb_strtolower((string) ($context['website_text'] ?? '').' '.($context['category'] ?? ''));
        $questions = [];

        foreach ($availableAttributes as $attribute) {
            if (! is_array($attribute) || blank($attribute['parent'] ?? null)) {
                continue;
            }

            $name = (string) $attribute['parent'];
            $group = (string) ($attribute['groupDisplayName'] ?? 'Other');
            $display = (string) ($attribute['displayName'] ?? $name);

            if ($this->sensitive($name, $display, $group) || array_key_exists($name, $currentMap)) {
                continue;
            }

            $keywords = self::RELEVANCE[$group] ?? null;

            if ($keywords === null) {
                continue;
            }

            if (! $this->matches($haystack, $keywords)) {
                continue;
            }

            $type = $this->type($attribute);

            if ($type === 'unsupported') {
                continue;
            }

            $questions[] = [
                'attribute_id' => $name,
                'group' => $group,
                'display_name' => $display,
                'value_type' => $type,
                'options' => $this->options($attribute, $type),
                'unknown' => true,
                'never_assume_false' => true,
                'reason' => $this->reason($group, $display),
            ];
        }

        return [
            'questions' => $questions,
            'sensitive_excluded' => $this->sensitiveExcluded($availableAttributes),
        ];
    }

    /**
     * @param  array<string, mixed>  $attribute
     */
    private function type(array $attribute): string
    {
        $valueType = mb_strtoupper((string) ($attribute['valueType'] ?? 'BOOL'));
        $metadata = (array) ($attribute['valueMetadata'] ?? []);

        return match (true) {
            $valueType === 'BOOL' => 'boolean',
            in_array($valueType, ['ENUM', 'ENUMERATION'], true) && count($metadata) > 1 => 'enum',
            in_array($valueType, ['ENUM', 'ENUMERATION'], true) => 'enum',
            str_contains($valueType, 'MULTI') => 'multi_enum',
            in_array($valueType, ['URL', 'LINK'], true) => 'url',
            default => 'unsupported',
        };
    }

    /**
     * @param  array<string, mixed>  $attribute
     * @return array<int, mixed>
     */
    private function options(array $attribute, string $type): array
    {
        if (in_array($type, ['boolean', 'url'], true)) {
            return [];
        }

        return collect((array) ($attribute['valueMetadata'] ?? []))
            ->map(fn (mixed $entry): mixed => is_array($entry) ? ($entry['value'] ?? null) : $entry)
            ->filter(fn (mixed $value): bool => $value !== null)
            ->values()
            ->all();
    }

    private function reason(string $group, string $display): string
    {
        return match ($group) {
            'Accessibility' => 'This accessibility detail is not set, so it remains unknown rather than assumed.',
            'Payments' => 'Customers may filter by this payment method, but it is not currently set.',
            'Parking' => 'Parking availability affects how customers can visit.',
            'Amenities' => 'This amenity is relevant to your business and is not currently set.',
            'Service options' => 'This service option is relevant and is not currently set.',
            'Languages' => 'Supported languages are relevant and not currently set.',
            default => "This \"{$display}\" attribute is relevant and not currently set.",
        };
    }

    private function sensitive(string $name, string $display, string $group): bool
    {
        $value = mb_strtolower($name.' '.$display.' '.$group);

        return collect(self::SENSITIVE)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    /**
     * @param  array<int, array<string, mixed>>  $availableAttributes
     * @return array<int, string>
     */
    private function sensitiveExcluded(array $availableAttributes): array
    {
        return collect($availableAttributes)
            ->filter(fn (array $attribute): bool => $this->sensitive((string) ($attribute['parent'] ?? ''), (string) ($attribute['displayName'] ?? ''), (string) ($attribute['groupDisplayName'] ?? '')))
            ->map(fn (array $attribute): string => (string) $attribute['parent'])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $currentAttributes
     * @return array<string, mixed>
     */
    private function currentMap(array $currentAttributes): array
    {
        $map = [];

        foreach ($currentAttributes as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $name = (string) ($attribute['name'] ?? $attribute['parent'] ?? '');

            if ($name !== '') {
                $map[$name] = $attribute['values'] ?? $attribute['value'] ?? null;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $keywords
     */
    private function matches(string $haystack, array $keywords): bool
    {
        return collect($keywords)->contains(fn (string $keyword): bool => str_contains($haystack, $keyword));
    }
}
