<?php

namespace App\Services\Prospects;

use Illuminate\Support\Arr;

class ProspectEvidenceValidator
{
    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @return array<string, mixed>
     */
    public function registry(array $business, array $comparison, array $visibility): array
    {
        $evidence = [];

        foreach ([
            'business_name',
            'address',
            'category',
            'rating',
            'review_count',
            'description',
            'website',
            'phone',
            'work_hours',
            'services',
            'total_photos',
            'place_id',
            'cid',
        ] as $field) {
            $evidence['public_observation.'.$field] = $business[$field] ?? null;
        }

        $evidence['deterministic_comparison.review_count'] = $comparison['review_count'] ?? null;

        foreach ((array) ($comparison['competitors'] ?? []) as $index => $competitor) {
            foreach (['name', 'address', 'category', 'rating', 'review_count', 'sampled_best_position', 'selection_reason'] as $field) {
                $evidence['deterministic_comparison.competitors.'.$index.'.'.$field] = $competitor[$field] ?? null;
            }
        }

        foreach ((array) data_get($visibility, 'queries', []) as $index => $query) {
            foreach (['query', 'position', 'status', 'depth', 'language_code'] as $field) {
                $evidence['search_visibility.queries.'.$index.'.'.$field] = $query[$field] ?? null;
            }
        }

        return $evidence;
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $registry
     */
    public function validPriorityOutput(array $output, array $registry): bool
    {
        $opportunities = (array) ($output['opportunities'] ?? []);
        $text = mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR));

        if (trim((string) ($output['summary'] ?? '')) === ''
            || count($opportunities) > 3
            || preg_match('/\b(guaranteed?|lost revenue|customers lost|definitely increase|number one ranking|verified owner)\b/u', $text) === 1) {
            return false;
        }

        foreach ($opportunities as $opportunity) {
            if (! is_array($opportunity)) {
                return false;
            }

            $keys = array_values((array) ($opportunity['evidence_keys'] ?? []));

            if ($keys === [] || array_diff($keys, array_keys($registry)) !== []) {
                return false;
            }

            $evidenceNumbers = [];
            foreach ($keys as $key) {
                $this->collectNumbers($registry[$key], $evidenceNumbers);
            }

            $claim = (string) ($opportunity['observed'] ?? '').' '.(string) ($opportunity['comparison'] ?? '');
            preg_match_all('/\b\d+(?:\.\d+)?\b/', $claim, $matches);

            foreach ($matches[0] as $number) {
                if (! in_array($number, $evidenceNumbers, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $numbers
     */
    private function collectNumbers(mixed $value, array &$numbers): void
    {
        if (is_numeric($value)) {
            $numbers[] = (string) $value;
            $numbers[] = number_format((float) $value, 1, '.', '');
            $numbers[] = number_format((float) $value, 2, '.', '');

            return;
        }

        if (is_array($value)) {
            foreach (Arr::flatten($value) as $nested) {
                $this->collectNumbers($nested, $numbers);
            }
        }
    }
}
