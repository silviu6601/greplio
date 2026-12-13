<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Services\BusinessManager\BusinessActionRegistry;
use InvalidArgumentException;

class ProfileChangeValidator
{
    public function __construct(
        private readonly BusinessActionRegistry $registry,
        private readonly DescriptionPreparationService $descriptions,
    ) {}

    public function validate(BusinessAction $action): void
    {
        $definition = $this->registry->get($action->registry_key);
        $field = (string) data_get($definition, 'execution_contract.field');
        $value = $action->proposed_value;

        match ($field) {
            'profile.description' => $this->validateDescription($value),
            'categories.primaryCategory.name' => $this->validateCategory($value),
            'serviceItems' => $this->validateServices($value),
            'regularHours' => $this->validateHours($value),
            'phoneNumbers.primaryPhone' => $this->validatePhone($value),
            'websiteUri' => $this->validateWebsite($value),
            'storefrontAddress' => $this->validateAddress($value),
            'attributes' => $this->validateAttribute($value),
            'categories.additionalCategories' => $this->validateAdditionalCategories($value),
            'specialHours' => $this->validateSpecialHours($value),
            'placeActionLink' => $this->validatePlaceAction($value),
            'media' => $this->validatePhoto($value),
            default => throw new InvalidArgumentException('The profile field is not executable.'),
        };
    }

    public function currentValueHash(mixed $value): string
    {
        return hash('sha256', json_encode($this->canonicalize($value), JSON_THROW_ON_ERROR));
    }

    /**
     * Immutable fingerprint of the proposal displayed for customer approval.
     * This deliberately excludes later approval metadata.
     */
    public function reviewFingerprint(BusinessAction $action): string
    {
        return hash('sha256', json_encode([
            'action_uuid' => (string) $action->uuid,
            'tenant_id' => $action->tenant_id,
            'location_id' => $action->location_id,
            'google_location_id' => (string) $action->location?->google_location_id,
            'registry_key' => (string) $action->registry_key,
            'proposal_version' => (int) ($action->proposal_version ?? 1),
            'current_value_hash' => (string) $action->current_value_hash,
            'proposed_value' => $this->canonicalize($action->proposed_value),
            'execution_contract' => $this->canonicalize($action->execution_contract),
            'approval_requirement' => $action->approval_requirement,
        ], JSON_THROW_ON_ERROR));
    }

    private function validateDescription(mixed $value): void
    {
        $description = is_array($value) ? (string) ($value['text'] ?? '') : '';

        foreach ($this->descriptions->validatePrepared($description) as $error) {
            throw new InvalidArgumentException($error);
        }
    }

    private function validateCategory(mixed $value): void
    {
        $name = is_array($value) ? (string) ($value['name'] ?? '') : '';

        if (preg_match('/^categories\/gcid:[a-z0-9_]+$/', $name) !== 1) {
            throw new InvalidArgumentException('The category is not a valid Google category resource name.');
        }
    }

    private function validateServices(mixed $value): void
    {
        $services = is_array($value) ? ($value['serviceItems'] ?? null) : null;

        if (! is_array($services) || $services === []) {
            throw new InvalidArgumentException('At least one verified service is required.');
        }

        foreach ($services as $service) {
            if (! is_array($service) || $service === []) {
                throw new InvalidArgumentException('Each service must use the provider-supported object structure.');
            }
        }
    }

    private function validateAdditionalCategories(mixed $value): void
    {
        $categories = (array) data_get($value, 'additionalCategories', []);
        $this->validateCategory(['name' => data_get($value, 'primaryCategory')]);

        if ($categories === [] || count($categories) > 9) {
            throw new InvalidArgumentException('Between one and nine additional categories are allowed.');
        }

        foreach ($categories as $category) {
            $this->validateCategory($category);
        }
    }

    private function validateSpecialHours(mixed $value): void
    {
        $periods = (array) data_get($value, 'specialHourPeriods', []);

        if ($periods === []) {
            throw new InvalidArgumentException('At least one special date is required.');
        }

        foreach ($periods as $period) {
            $date = (array) data_get($period, 'startDate', []);

            if (! checkdate((int) ($date['month'] ?? 0), (int) ($date['day'] ?? 0), (int) ($date['year'] ?? 0))
                || (! data_get($period, 'closed') && (! $this->validTime($period['openTime'] ?? null) || ! $this->validTime($period['closeTime'] ?? null)))) {
                throw new InvalidArgumentException('A special date or its times are invalid.');
            }
        }
    }

    private function validatePlaceAction(mixed $value): void
    {
        $this->validateWebsite(['uri' => data_get($value, 'uri')]);

        if (! in_array(data_get($value, 'placeActionType'), ['APPOINTMENT', 'ONLINE_APPOINTMENT', 'DINING_RESERVATION', 'FOOD_ORDERING', 'FOOD_DELIVERY', 'FOOD_TAKEOUT', 'SHOP_ONLINE'], true)) {
            throw new InvalidArgumentException('Google does not support this link type.');
        }
    }

    private function validatePhoto(mixed $value): void
    {
        if (blank(data_get($value, 'path')) || blank(data_get($value, 'category')) || blank(data_get($value, 'sha256'))) {
            throw new InvalidArgumentException('An uploaded photo and its category are required.');
        }
    }

    private function validateHours(mixed $value): void
    {
        $periods = is_array($value) ? ($value['periods'] ?? null) : null;

        if (! is_array($periods) || $periods === []) {
            throw new InvalidArgumentException('Structured regular opening hours are required.');
        }

        $days = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];

        foreach ($periods as $period) {
            if (! is_array($period)
                || ! in_array($period['openDay'] ?? null, $days, true)
                || ! in_array($period['closeDay'] ?? null, $days, true)
                || ! $this->validTime($period['openTime'] ?? null)
                || ! $this->validTime($period['closeTime'] ?? null)) {
                throw new InvalidArgumentException('Opening hours contain an invalid day or time.');
            }
        }
    }

    private function validTime(mixed $value): bool
    {
        if (is_array($value)) {
            $hours = $value['hours'] ?? null;
            $minutes = $value['minutes'] ?? 0;

            return is_int($hours) && $hours >= 0 && $hours <= 24
                && is_int($minutes) && $minutes >= 0 && $minutes <= 59;
        }

        return is_string($value) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value) === 1;
    }

    private function validateAddress(mixed $value): void
    {
        $lines = array_filter((array) data_get($value, 'addressLines', []), fn (mixed $line): bool => is_string($line) && trim($line) !== '' && mb_strlen($line) <= 200);

        if ($lines === [] || count($lines) > 5 || blank(data_get($value, 'locality')) || preg_match('/^[A-Z]{2}$/', (string) data_get($value, 'regionCode')) !== 1) {
            throw new InvalidArgumentException('Give the street address and the city.');
        }
    }

    private function validatePhone(mixed $value): void
    {
        $phone = is_array($value) ? (string) ($value['primaryPhone'] ?? '') : '';

        if (preg_match('/^\+[1-9]\d{7,14}$/', $phone) !== 1) {
            throw new InvalidArgumentException('Use the international format with the country code, for example +1 512 555 0100.');
        }
    }

    private function validateWebsite(mixed $value): void
    {
        $website = is_array($value) ? (string) ($value['uri'] ?? '') : '';
        $scheme = parse_url($website, PHP_URL_SCHEME);

        if (! filter_var($website, FILTER_VALIDATE_URL) || ! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('The website must be an absolute HTTP or HTTPS URL.');
        }
    }

    private function validateAttribute(mixed $value): void
    {
        if (! is_array($value) || ! is_string($value['name'] ?? null) || ! str_starts_with($value['name'], 'attributes/')) {
            throw new InvalidArgumentException('A provider attribute resource is required.');
        }
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
}
