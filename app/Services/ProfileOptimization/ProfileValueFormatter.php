<?php

namespace App\Services\ProfileOptimization;

use Illuminate\Support\Str;

/**
 * Turns structured profile values into the complete plain-language lines an
 * owner reads before approving. Nothing is summarised away and no raw data
 * structure is ever shown.
 */
class ProfileValueFormatter
{
    public const LINK_TYPES = [
        'APPOINTMENT' => 'Appointment',
        'ONLINE_APPOINTMENT' => 'Online appointment',
        'DINING_RESERVATION' => 'Table reservation',
        'FOOD_ORDERING' => 'Food ordering',
        'FOOD_DELIVERY' => 'Food delivery',
        'FOOD_TAKEOUT' => 'Takeaway',
        'SHOP_ONLINE' => 'Online shop',
    ];

    /**
     * @param  array<string, string>  $attributeNames  resource name => label
     * @return array<int, string>
     */
    public function lines(string $area, mixed $value, array $attributeNames = []): array
    {
        if (is_array($value) && array_keys($value) === ['value']) {
            $value = $value['value'];
        }

        if (blank($value)) {
            return [];
        }

        $lines = match ($area) {
            'description' => [(string) (is_array($value) ? ($value['text'] ?? '') : $value)],
            'primary_category' => [(string) (is_array($value) ? ($value['displayName'] ?? $this->readable((string) ($value['name'] ?? ''))) : $value)],
            'additional_categories' => array_map(
                fn (mixed $category): string => (string) (data_get($category, 'displayName') ?: $this->readable((string) data_get($category, 'name'))),
                array_values((array) (data_get($value, 'additionalCategories') ?? $value)),
            ),
            'services' => array_map(fn (mixed $item): string => $this->service($item), array_values((array) (data_get($value, 'serviceItems') ?? $value))),
            'attributes', 'accessibility' => array_map(
                fn (mixed $attribute): string => ($attributeNames[(string) data_get($attribute, 'name')] ?? $this->readable((string) data_get($attribute, 'name')))
                    .': '.match (data_get($attribute, 'values.0')) {
                        true => 'Yes', false => 'No', default => implode(', ', array_filter((array) data_get($attribute, 'values'), is_scalar(...)))
                    },
                array_is_list((array) $value) ? (array) $value : [$value],
            ),
            'regular_hours' => array_map(fn (mixed $period): string => ucfirst(strtolower((string) data_get($period, 'openDay'))).': '
                .$this->time(data_get($period, 'openTime')).'–'.$this->time(data_get($period, 'closeTime')), (array) data_get($value, 'periods', [])),
            'special_hours' => array_map(fn (mixed $period): string => sprintf('%04d-%02d-%02d', data_get($period, 'startDate.year'), data_get($period, 'startDate.month'), data_get($period, 'startDate.day'))
                .': '.(data_get($period, 'closed') ? 'Closed' : $this->time(data_get($period, 'openTime')).'–'.$this->time(data_get($period, 'closeTime'))), (array) data_get($value, 'specialHourPeriods', [])),
            'address' => array_values(array_filter([
                ...array_map('strval', (array) data_get($value, 'addressLines', [])),
                trim(implode(' ', array_filter([data_get($value, 'locality') ? data_get($value, 'locality').(data_get($value, 'administrativeArea') ? ',' : '') : null, data_get($value, 'administrativeArea'), data_get($value, 'postalCode')]))),
            ])),
            'phone' => [(string) (is_array($value) ? ($value['primaryPhone'] ?? '') : $value)],
            'website' => [(string) (is_array($value) ? ($value['uri'] ?? '') : $value)],
            'links' => array_map(
                fn (mixed $link): string => (self::LINK_TYPES[(string) data_get($link, 'placeActionType')] ?? 'Link').': '.data_get($link, 'uri'),
                array_is_list((array) $value) ? (array) $value : [$value],
            ),
            'photos' => is_array($value) && isset($value['category'])
                ? array_values(array_filter([$this->readable((string) $value['category']).' photo: '.($value['original_name'] ?? basename((string) ($value['path'] ?? ''))), (string) ($value['description'] ?? '')]))
                : [(string) (is_scalar($value) ? $value : '')],
            default => is_scalar($value) ? [(string) $value] : [],
        };

        return array_values(array_filter($lines, filled(...)));
    }

    public function serviceName(mixed $item): string
    {
        return (string) (data_get($item, 'freeFormServiceItem.label.displayName')
            ?: $this->readable((string) data_get($item, 'structuredServiceItem.serviceTypeId')));
    }

    public function service(mixed $item): string
    {
        $name = $this->serviceName($item);
        $description = (string) (data_get($item, 'freeFormServiceItem.label.description') ?: data_get($item, 'structuredServiceItem.description'));

        return $description === '' ? $name : $name.' — '.$description;
    }

    public function time(mixed $value): string
    {
        return is_array($value)
            ? sprintf('%02d:%02d', $value['hours'] ?? 0, $value['minutes'] ?? 0)
            : substr((string) $value, 0, 5);
    }

    private function readable(string $resource): string
    {
        $last = Str::afterLast(Str::afterLast($resource, '/'), ':');

        return ucfirst(strtolower(str_replace('_', ' ', preg_replace('/^(has|is|job_type_id)_/', '', $last) ?? $last)));
    }
}
