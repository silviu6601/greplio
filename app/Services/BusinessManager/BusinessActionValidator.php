<?php

namespace App\Services\BusinessManager;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\Location;

class BusinessActionValidator
{
    public function __construct(
        private readonly BusinessActionRegistry $registry,
        private readonly BusinessContextService $context,
    ) {}

    /**
     * @param  array<int, string>  $evidenceKeys
     * @return array<string, mixed>
     */
    public function validateAssessmentAction(Location $location, string $actionKey, array $evidenceKeys): array
    {
        $definition = $this->registry->get($actionKey);
        $facts = BusinessFact::query()
            ->whereBelongsTo($location)
            ->current()
            ->whereIn('key', array_values(array_unique([
                ...$definition['required_facts'],
                ...$evidenceKeys,
            ])))
            ->get()
            ->keyBy('key');

        foreach ($definition['required_facts'] as $requiredFact) {
            if (! $facts->has($requiredFact)) {
                throw new \LogicException("Required fact [{$requiredFact}] is unavailable.");
            }
        }

        if ($definition['allowed_operation'] === 'profile_update') {
            foreach ($definition['required_facts'] as $requiredFact) {
                $this->assertFactSuitable($facts->get($requiredFact), $definition);
            }
        }

        return $definition;
    }

    public function validateForExecution(BusinessAction $action): void
    {
        $location = $action->location;

        if (! $location instanceof Location || ! $location->isGoogleConnected()) {
            throw new \LogicException('The Google location is not connected.');
        }

        $state = $this->context->state($location);

        if ($state->isPaused()) {
            throw new \LogicException('The Business AI Manager is paused for this location.');
        }

        $definition = $this->registry->get($action->registry_key);

        if ($definition['allowed_operation'] !== 'profile_update') {
            throw new \LogicException('This action is not executable on the Google profile.');
        }

        if ($action->status !== 'approved' || $action->authorized_at === null) {
            throw new \LogicException('Specific customer authorization is required before execution.');
        }

        if (! is_array($action->current_value) || ! is_array($action->proposed_value)) {
            throw new \LogicException('The action is missing its current or proposed value.');
        }

        $facts = BusinessFact::query()
            ->whereBelongsTo($location)
            ->current()
            ->whereIn('key', $definition['required_facts'])
            ->get()
            ->keyBy('key');

        foreach ($definition['required_facts'] as $requiredFact) {
            $this->assertFactSuitable($facts->get($requiredFact), $definition);
        }

        $capability = $definition['required_capability'];

        if ($capability !== null) {
            $snapshot = $location->profileSnapshots()
                ->where('provider', 'bundle_social')
                ->where('expires_at', '>', now())
                ->latest('captured_at')
                ->first();
            $stateValue = data_get($snapshot?->capability_matrix, $capability);
            $allowed = match ($capability) {
                'description', 'website', 'primary_phone', 'primary_category', 'regular_hours' => in_array($stateValue, ['available', 'not_set'], true),
                // Google omits empty lists from a successful location read.
                'secondary_categories', 'special_hours' => in_array($stateValue, ['available', 'not_set', 'unknown'], true),
                default => $stateValue === 'available',
            };

            if (! $allowed) {
                throw new \LogicException("Provider capability [{$capability}] is not confirmed.");
            }

            if (data_get($definition, 'execution_contract.requires_category_validation') === true) {
                $categoryName = (string) data_get($action->proposed_value, 'name');
                $validCategories = collect((array) data_get($snapshot?->normalized, 'category_validation', []))
                    ->pluck('name')
                    ->all();

                if (! in_array($categoryName, $validCategories, true)) {
                    throw new \LogicException('The proposed category is not a validated provider category.');
                }
            }

            if (data_get($definition, 'execution_contract.requires_available_attribute') === true) {
                $attributeName = (string) data_get($action->proposed_value, 'name');
                $available = collect((array) data_get($snapshot?->normalized, 'available_attributes', []))
                    ->pluck('parent')
                    ->all();

                if (! in_array($attributeName, $available, true)) {
                    throw new \LogicException('The proposed attribute is not available for this location.');
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function assertFactSuitable(?BusinessFact $fact, array $definition): void
    {
        if (! $fact instanceof BusinessFact) {
            throw new \LogicException('A required business fact is missing.');
        }

        if ($fact->verification_status === 'unknown' || (bool) data_get($fact->value, 'unknown', false)) {
            throw new \LogicException("Business fact [{$fact->key}] is unknown.");
        }

        if ($fact->fresh_until === null || $fact->fresh_until->isPast()) {
            throw new \LogicException("Business fact [{$fact->key}] is stale.");
        }

        if (! in_array($fact->source_type, $definition['accepted_sources'], true)) {
            throw new \LogicException("Business fact [{$fact->key}] has an unsuitable source.");
        }
    }
}
