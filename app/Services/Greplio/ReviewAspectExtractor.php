<?php

namespace App\Services\Greplio;

use App\Models\Review;
use Illuminate\Support\Str;

class ReviewAspectExtractor
{
    /** @var array<string, string> */
    private const LABELS = [
        'atmosphere' => 'Atmosphere',
        'dietary restrictions' => 'Dietary restrictions',
        'food' => 'Food',
        'group size' => 'Group size',
        'kid friendliness' => 'Kid friendliness',
        'kid-friendliness' => 'Kid friendliness',
        'meal type' => 'Meal type',
        'noise level' => 'Noise level',
        'parking' => 'Parking',
        'parking options' => 'Parking options',
        'parking space' => 'Parking space',
        'price per person' => 'Price per person',
        'recommendation' => 'Recommendation',
        'recommended dishes' => 'Recommended dishes',
        'service' => 'Service',
        'seating type' => 'Seating type',
        'vegetarian offerings' => 'Vegetarian offerings',
        'wait time' => 'Wait time',
        'wheelchair accessibility' => 'Wheelchair accessibility',
    ];

    /**
     * @return array<int, array{label: string, value: int|string}>
     */
    public function extract(Review $review): array
    {
        $payload = is_array($review->raw_payload) ? $review->raw_payload : [];
        $items = [];

        foreach (['review_highlights', 'review_aspects', 'review_attributes', 'aspects', 'details'] as $key) {
            $candidate = data_get($payload, $key);

            if (is_array($candidate)) {
                $items = [...$items, ...$this->listItems($candidate)];
            }
        }

        $aspects = [];

        foreach ($items as $item) {
            $label = $this->label($item['feature'] ?? $item['label'] ?? $item['name'] ?? $item['key'] ?? null);
            $value = $this->value($item['assessment'] ?? $item['value'] ?? $item['rating'] ?? $item['score'] ?? $item['text'] ?? null);

            if ($label === null || $value === null || ($label === 'Meal type' && Str::lower((string) $value) === 'other')) {
                continue;
            }

            $aspects[$label] = ['label' => $label, 'value' => $value];
        }

        return array_values($aspects);
    }

    /** @return array<int, array<string, mixed>> */
    private function listItems(array $value): array
    {
        if (array_is_list($value)) {
            return array_values(array_filter($value, 'is_array'));
        }

        return collect($value)
            ->map(fn (mixed $itemValue, string|int $itemLabel): array => [
                'label' => (string) $itemLabel,
                'value' => $itemValue,
            ])
            ->all();
    }

    private function label(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $key = Str::of((string) $value)
            ->replace(['_', '-'], ' ')
            ->squish()
            ->lower()
            ->toString();

        return self::LABELS[$key] ?? null;
    }

    private function value(mixed $value): int|string|null
    {
        if (! is_scalar($value)) {
            return null;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^\d(?:\.0)?$/', trim($value)) === 1)) {
            $rating = (int) $value;

            return $rating >= 1 && $rating <= 5 ? $rating : null;
        }

        $clean = Str::of((string) $value)
            ->replaceMatches('/https?:\/\/\S+/iu', '')
            ->replaceMatches('/[^\p{L}\p{N}\s$€£¥%+.,&\/'."'".'’()–—-]/u', ' ')
            ->squish()
            ->limit(80, '')
            ->toString();

        return $clean === '' ? null : $clean;
    }
}
