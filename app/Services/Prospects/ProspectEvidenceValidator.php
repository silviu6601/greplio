<?php

namespace App\Services\Prospects;

use Illuminate\Support\Arr;

class ProspectEvidenceValidator
{
    public ?string $lastValidationError = null;

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    public function registry(array $business, array $comparison, array $visibility, array $comprehensive = []): array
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

        foreach ((array) data_get($visibility, 'measured', []) as $index => $scan) {
            foreach (['query', 'sampled_points', 'found', 'top_three', 'top_ten', 'best_position'] as $field) {
                $evidence['search_visibility.measured.'.$index.'.'.$field] = $scan[$field] ?? null;
            }
        }

        foreach ((array) ($comprehensive['evidence_graph'] ?? []) as $key => $item) {
            $evidence[$key] = is_array($item) && array_key_exists('value', $item)
                ? $item['value']
                : $item;
        }

        foreach ((array) ($comprehensive['section_analysis'] ?? []) as $section) {
            if (is_array($section) && filled($section['section'] ?? null)) {
                $evidence['deterministic_comparison.section_analysis.'.$section['section']] = $section;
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
        $this->lastValidationError = null;
        $opportunities = (array) ($output['opportunities'] ?? []);
        $text = mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR));

        if (trim((string) ($output['summary'] ?? '')) === ''
            || count($opportunities) > 12
            || $this->containsUnsafeClaim($text)
            || ReviewPolicyGuard::anyViolation($output)) {
            $this->lastValidationError = 'summary, count, unsafe claim or review policy check failed';

            return false;
        }

        foreach ($opportunities as $opportunity) {
            if (! is_array($opportunity)) {
                $this->lastValidationError = 'opportunity is not an object';

                return false;
            }

            $keys = array_values((array) ($opportunity['evidence_keys'] ?? []));

            if ($keys === [] || array_diff($keys, array_keys($registry)) !== []) {
                $this->lastValidationError = 'evidence key missing or outside the exact registry';

                return false;
            }

            $evidenceNumbers = [];
            foreach ($keys as $key) {
                $this->collectNumbers($registry[$key], $evidenceNumbers);
            }

            $claim = (string) ($opportunity['observed'] ?? '').' '.(string) ($opportunity['comparison'] ?? '');
            $claim = (string) preg_replace('/\+?\d[\d\s().-]{6,}\d/u', ' phone ', $claim);
            $claim = (string) preg_replace('/\b[1-5][- ]star\b/iu', ' star ', $claim);
            $claim = (string) preg_replace('/\b24\/7\b/u', ' all hours ', $claim);
            $claim = (string) preg_replace('/\b\d{1,2}:\d{2}(?::\d{2})?\s*(?:[ap]\.?m\.?)?\b/iu', ' time ', $claim);
            $claim = (string) preg_replace('/\btop\s+\d+\s*[–-]\s*\d+\b/iu', ' top items ', $claim);
            $claim = (string) preg_replace(
                '/\b\d{1,3}\s+(?:\w+\s+)?(queries?|competitors?|comparators?|samples?|photos?|images?|listings?|services?|items?|keywords?|pages?|locations?|matches?)\b/iu',
                ' count ',
                $claim,
            );
            $claim = (string) preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $claim);
            $claim = (string) preg_replace('/(?<=\b\d)\.(?=\d{3}\b)|(?<=\b\d\d)\.(?=\d{3}\b)|(?<=\b\d\d\d)\.(?=\d{3}\b)/', '', $claim);
            $claim = (string) preg_replace('/(?<=\d),(?=\d{1,2}\b)/', '.', $claim);
            preg_match_all('/\b\d+(?:\.\d+)?\b/', $claim, $matches);

            foreach ($matches[0] as $number) {
                if (! in_array($number, $evidenceNumbers, true)) {
                    $this->lastValidationError = "numeric claim [{$number}] is not present in referenced evidence";

                    return false;
                }
            }
        }

        return true;
    }

    private function containsUnsafeClaim(string $text): bool
    {
        preg_match_all(
            '/\b(guaranteed?|lost revenue|customers lost|definitely increase|number one ranking|verified owner)\b/u',
            $text,
            $matches,
            PREG_OFFSET_CAPTURE,
        );

        foreach ((array) ($matches[0] ?? []) as [$match, $offset]) {
            $prefix = substr($text, max(0, (int) $offset - 50), min(50, (int) $offset));

            if (preg_match('/\b(no|not|cannot|never|without|rather than|doesn[’\']t|isn[’\']t)\b(?:\s+\w+){0,2}\s*$/u', $prefix) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $numbers
     */
    private function collectNumbers(mixed $value, array &$numbers): void
    {
        if ($value === null || $value === []) {
            $numbers[] = '0';

            return;
        }

        if (is_numeric($value)) {
            $numbers[] = (string) $value;
            $numbers[] = number_format((float) $value, 1, '.', '');
            $numbers[] = number_format((float) $value, 2, '.', '');

            return;
        }

        if (is_string($value)) {
            preg_match_all('/\b\d+(?:\.\d+)?\b/', $value, $matches);

            foreach ($matches[0] as $number) {
                $numbers[] = (string) $number;
            }

            return;
        }

        if (is_array($value)) {
            foreach (Arr::flatten($value) as $nested) {
                $this->collectNumbers($nested, $numbers);
            }
        }
    }
}
