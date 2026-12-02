<?php

namespace App\Services\ProfileAudit;

use App\Models\ProfileCapabilityChange;
use App\Models\User;

class ProfileCapabilityDriftService
{
    /**
     * Compare provider definitions. Business values are intentionally excluded
     * because a preference change is not an API contract change.
     *
     * @param  array<int, array<string, mixed>>  $current
     * @param  array<int, array<string, mixed>>  $previous
     * @return array<int, ProfileCapabilityChange>
     */
    public function observe(
        array $current,
        array $previous = [],
        ?string $category = null,
        ?string $region = null,
        ?string $language = null,
    ): array {
        $currentMap = $this->definitions($current);
        $previousMap = $this->definitions($previous);
        $changes = [];

        foreach ($currentMap as $key => $definition) {
            if (! isset($previousMap[$key])) {
                $changes[] = $this->record('added', $key, null, $definition, $category, $region, $language);

                continue;
            }

            $old = $previousMap[$key];

            if (($old['value_type'] ?? null) !== ($definition['value_type'] ?? null)) {
                $changes[] = $this->record('type_changed', $key, $old, $definition, $category, $region, $language);
            } elseif (($old['deprecated'] ?? false) !== ($definition['deprecated'] ?? false)) {
                $changes[] = $this->record(
                    $definition['deprecated'] ? 'deprecated' : 'restored',
                    $key,
                    $old,
                    $definition,
                    $category,
                    $region,
                    $language,
                );
            } elseif (($old['values'] ?? []) !== ($definition['values'] ?? [])) {
                $changes[] = $this->record('enum_changed', $key, $old, $definition, $category, $region, $language);
            }
        }

        foreach (array_diff_key($previousMap, $currentMap) as $key => $definition) {
            $changes[] = $this->record('removed', $key, $definition, null, $category, $region, $language);
        }

        if ($previousMap === []) {
            // First observation is a lifecycle checkpoint, not a new-feature alert.
            $this->record(
                'catalogue_observed',
                'attributes.catalog',
                null,
                ['count' => count($currentMap), 'definitions_hash' => hash('sha256', json_encode($currentMap, JSON_THROW_ON_ERROR))],
                $category,
                $region,
                $language,
                'https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations.attributes',
            );
        }

        return array_values(array_filter($changes));
    }

    public function validate(ProfileCapabilityChange $change, User $admin, ?string $notes = null): ProfileCapabilityChange
    {
        abort_unless($admin->isAdmin(), 403);

        if ($change->status !== 'pending') {
            throw new \LogicException('Only pending capability changes can be validated.');
        }

        $change->forceFill([
            'status' => 'validated',
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'resolution_notes' => $notes,
        ])->save();

        return $change->refresh();
    }

    public function approve(ProfileCapabilityChange $change, User $admin, ?string $notes = null): ProfileCapabilityChange
    {
        abort_unless($admin->isAdmin(), 403);

        if ($change->status !== 'validated') {
            throw new \LogicException('A capability change must be validated before approval.');
        }

        $change->forceFill([
            'status' => 'approved',
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'resolution_notes' => $notes ?? $change->resolution_notes,
        ])->save();

        return $change->refresh();
    }

    public function reject(ProfileCapabilityChange $change, User $admin, string $notes): ProfileCapabilityChange
    {
        abort_unless($admin->isAdmin(), 403);

        $change->forceFill([
            'status' => 'rejected',
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'resolution_notes' => $notes,
        ])->save();

        return $change->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $definitions
     * @return array<string, array<string, mixed>>
     */
    private function definitions(array $definitions): array
    {
        $map = [];

        foreach ($definitions as $definition) {
            $key = (string) ($definition['parent'] ?? data_get($definition, 'name', data_get($definition, 'attribute.name', '')));

            if ($key === '') {
                continue;
            }

            $map[$key] = [
                'key' => $key,
                'display_name' => (string) ($definition['displayName'] ?? data_get($definition, 'attribute.displayName', '')),
                'group' => (string) ($definition['groupDisplayName'] ?? ''),
                'value_type' => (string) ($definition['valueType'] ?? data_get($definition, 'attribute.valueType', 'UNKNOWN')),
                'deprecated' => (bool) ($definition['deprecated'] ?? false),
                'repeatable' => (bool) ($definition['repeatable'] ?? false),
                'values' => collect((array) ($definition['valueMetadata'] ?? []))
                    ->pluck('value')
                    ->filter(fn (mixed $value): bool => $value !== null)
                    ->values()
                    ->all(),
            ];
        }

        ksort($map);

        return $map;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function record(
        string $type,
        string $key,
        ?array $old,
        ?array $new,
        ?string $category,
        ?string $region,
        ?string $language,
        string $sourceUrl = 'https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations.attributes',
    ): ProfileCapabilityChange {
        $hash = hash('sha256', json_encode([$type, $key, $old, $new, $category, $region, $language], JSON_THROW_ON_ERROR));

        return ProfileCapabilityChange::query()->firstOrCreate(
            ['change_hash' => $hash],
            [
                'provider' => 'google_business_profile',
                'category_key' => $category,
                'region_code' => $region,
                'language_code' => $language,
                'capability_key' => $key,
                'change_type' => $type,
                'old_definition' => $old,
                'new_definition' => $new,
                'source_url' => $sourceUrl,
                'status' => 'pending',
            ],
        );
    }
}
