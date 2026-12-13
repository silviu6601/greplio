<?php

namespace App\Services\Prospects;

/**
 * The shared evidence and owner-action view of a Google Business Profile, used
 * by the public report and by profile management.
 *
 * Three things are kept apart for every field: what the evidence established,
 * what is needed from the owner, and therefore what can follow. Public data can
 * show that something was not found; only authorized profile data can confirm
 * that a field is empty.
 */
class ProfileChecklist
{
    public const STATES = [
        'observed' => ['Seen', 'The evidence shows this value.'],
        'not_found' => ['Not found publicly', 'Public data returned nothing. The field may still be filled in on Google.'],
        'confirmed_empty' => ['Empty on Google', 'Your connected profile confirms the field is empty.'],
        'needs_connection' => ['Needs your connected profile', 'This public audit cannot read it. Connecting your profile may let me read it, where the Google connection supports that field.'],
        'unsupported' => ['Not available to Greplio', 'Neither public data nor the current Google connection provides this.'],
        'not_checked' => ['Not checked', 'This audit did not collect it.'],
    ];

    /** Fields that only some kinds of business use. */
    private const CONDITIONAL_FIELDS = ['Service area', 'Videos', 'Offers', 'Events', 'Questions and answers'];

    /** Fields many businesses never need; not an immediate task. */
    private const OPTIONAL_FIELDS = ['Additional categories', 'Products', 'Special and holiday hours', 'Booking, menu and order links', 'Google posts'];

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $context  opening_hours, services, accessibility and attribute values already worded for customers
     *                                         Each row keeps four things apart: whether the field applies (applicability),
     *                                         what the evidence showed (state), whether the owner is needed
     *                                         (needs_owner) and what Greplio can actually do (execution).
     * @return array<int, array{field: string, state: string, label: string, value: string|null, owner_action: string|null, applicability: string, needs_owner: bool, execution: string}>
     */
    public function rows(array $snapshot, array $context, bool $connected = false): array
    {
        $rows = [];
        $add = function (string $field, string $state, ?string $value = null, ?string $action = null) use (&$rows): void {
            $optional = $action !== null && in_array($field, self::OPTIONAL_FIELDS, true);
            $rows[] = ['field' => $field, 'state' => $state, 'label' => self::STATES[$state][0], 'value' => $value, 'owner_action' => $optional ? 'Optional: '.lcfirst($action) : $action,
                'applicability' => match (true) {
                    in_array($field, self::CONDITIONAL_FIELDS, true) => 'conditional',
                    in_array($field, self::OPTIONAL_FIELDS, true) => 'optional',
                    default => 'core',
                },
                'needs_owner' => $action !== null,
                // Nothing is written to Google automatically yet.
                'execution' => $state === 'unsupported' ? 'none' : ($action === null ? 'read_only' : 'owner_publishes')];
        };
        $publicOk = data_get($snapshot, 'capability_matrix.public_observation') === 'available';
        $missing = fn (string $key): string => ! array_key_exists($key, $snapshot) || ! ($publicOk || $connected)
            ? 'not_checked'
            : ($connected ? 'confirmed_empty' : 'not_found');
        $text = fn (string $key): ?string => filled($snapshot[$key] ?? null) && is_scalar($snapshot[$key]) ? trim((string) $snapshot[$key]) : null;
        $field = function (string $label, string $key, ?string $value, ?string $action) use ($add, $missing): void {
            $value !== null && $value !== '' ? $add($label, 'observed', $value) : $add($label, $missing($key), null, $action);
        };

        $field('Primary category', 'category', $text('category'), 'Confirm your main business type');
        $extra = implode(', ', array_filter(array_map('strval', (array) ($snapshot['additional_categories'] ?? []))));
        $field('Additional categories', 'additional_categories', $extra, 'Confirm other business types that apply');
        $description = $text('description');
        $field('Business description', 'description', $description === null ? null : mb_strimwidth($description, 0, 140, '…'), 'Tell me what you offer and what makes you different');
        $field('Services', 'services', implode(', ', array_slice((array) ($context['services'] ?? []), 0, 6)), 'Confirm what you actually offer');
        $add('Products', 'unsupported', null, 'Tell me which products to feature');
        $field('Opening hours', 'work_hours', $context['opening_hours'] ?? null, 'Confirm your actual schedule');
        $add('Special and holiday hours', 'needs_connection', null, 'Tell me upcoming holiday hours');
        $field('Phone number', 'phone', $text('phone'), 'Give me the number customers should call');
        $field('Website', 'website', $text('website'), 'Share your website or social page, if you have one');
        $links = implode(', ', array_filter([$text('book_online_url') ? 'Booking link' : null, ! empty($snapshot['local_business_links']) ? 'Menu or order links' : null]));
        $field('Booking, menu and order links', 'local_business_links', $links, 'Share booking, menu or order links');
        $add('Service area', 'needs_connection');

        $accessibility = (array) ($context['accessibility'] ?? []);
        ($accessibility['available'] ?? []) !== []
            ? $add('Accessibility', 'observed', implode(', ', $accessibility['available']))
            : $add('Accessibility', 'not_found', ($accessibility['unavailable'] ?? []) !== [] ? 'Not reported: '.implode(', ', $accessibility['unavailable']) : null, 'Confirm the accessibility features you have');
        $field('Business attributes', 'available_attributes', $context['attributes'] ?? null, 'Confirm facts such as seating and payment options');

        is_numeric($snapshot['total_photos'] ?? null)
            ? $add('Photos', 'observed', (int) $snapshot['total_photos'].' public photos', 'Add recent photos of your business')
            : $add('Photos', 'not_checked');
        $add('Videos', 'needs_connection');
        is_numeric($snapshot['review_count'] ?? null)
            ? $add('Reviews', 'observed', (int) $snapshot['review_count'].' reviews, rated '.(is_numeric($snapshot['rating'] ?? null) ? number_format((float) $snapshot['rating'], 1) : 'n/a'))
            : $add('Reviews', 'not_checked');
        $posts = (array) ($snapshot['post_activity'] ?? []);
        ($posts['observed'] ?? false)
            ? $add('Google posts', 'observed', (int) ($posts['sampled_count'] ?? 0).' recent posts seen')
            : $add('Google posts', 'not_found', null, 'Tell me news or events worth sharing');
        $add('Questions and answers', 'unsupported');
        $add('Offers', 'unsupported');
        $add('Events', 'unsupported');

        return $rows;
    }

    /**
     * The same checklist for a connected profile, limited to the fields that
     * the location read itself returns, so an empty field is a confirmed fact.
     *
     * @param  array<string, mixed>  $profile  normalized authorized snapshot
     * @return array<int, array{field: string, state: string, label: string, value: string|null, owner_action: string|null}>
     */
    public function connectedRows(array $profile): array
    {
        $snapshot = [
            'category' => data_get($profile, 'primary_category.displayName'),
            'additional_categories' => array_filter(array_column((array) ($profile['secondary_categories'] ?? []), 'displayName')),
            'description' => $profile['description'] ?? null,
            'work_hours' => null,
            'phone' => $profile['primary_phone'] ?? null,
            'website' => $profile['website'] ?? null,
        ];
        $hours = data_get($profile, 'regular_hours.periods') ? 'Listed on Google' : null;

        return array_values(array_filter(
            $this->rows($snapshot, ['opening_hours' => $hours], connected: true),
            fn (array $row): bool => in_array($row['field'], ['Primary category', 'Additional categories', 'Business description', 'Opening hours', 'Phone number', 'Website'], true),
        ));
    }

    /**
     * @param  array<int, array{state: string}>  $rows
     * @return array<int, array{label: string, meaning: string}>
     */
    public function legend(array $rows): array
    {
        return array_values(array_map(
            fn (array $state): array => ['label' => $state[0], 'meaning' => $state[1]],
            array_intersect_key(self::STATES, array_flip(array_column($rows, 'state'))),
        ));
    }
}
