<?php

namespace App\Services\ProfileAudit;

use Illuminate\Support\Carbon;

/**
 * Deterministic evaluator for versioned audit rules.
 *
 * This class performs only mechanical checks: presence, emptiness, numeric
 * comparison, collection counting, timestamp age, duplicate detection,
 * sampled-ranking coverage, and field-change detection. It never makes network
 * calls, never invokes AI, and never interprets executable rule content.
 *
 * Missing and empty are deliberately distinct: a missing key is `unknown`,
 * while an explicit null, empty string, or empty array is `confirmed_empty`,
 * and a numeric zero is `explicit_zero`. A rule only triggers when its own
 * evidence and completeness requirements are met.
 */
class DeterministicAuditEvaluator
{
    public const RESULT_TRIGGERED = 'triggered';

    public const RESULT_NOT_TRIGGERED = 'not_triggered';

    public const RESULT_INSUFFICIENT_EVIDENCE = 'insufficient_evidence';

    public const RESULT_NOT_APPLICABLE = 'not_applicable';

    public const STATE_OBSERVED = 'observed';

    public const STATE_CONFIRMED_EMPTY = 'confirmed_empty';

    public const STATE_EXPLICIT_ZERO = 'explicit_zero';

    public const STATE_UNKNOWN = 'unknown';

    public function __construct(
        private readonly DeterministicAuditRuleRegistry $registry,
    ) {}

    /**
     * Evaluate every active catalogue rule against compact normalized evidence.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function evaluateAll(array $payload): array
    {
        return $this->evaluate(
            collect($this->registry->definitions())
                ->filter(fn (array $rule): bool => (bool) ($rule['active'] ?? true))
                ->all(),
            $payload,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(array $rules, array $payload): array
    {
        $findings = [];

        foreach ($rules as $rule) {
            $findings[] = $this->evaluateRule($rule, $payload);
        }

        return $findings;
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    public function triggered(array $findings): array
    {
        return array_values(array_filter(
            $findings,
            fn (array $finding): bool => ($finding['result'] ?? null) === self::RESULT_TRIGGERED,
        ));
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function evaluateRule(array $rule, array $payload): array
    {
        $evaluator = (string) ($rule['evaluator'] ?? '');
        $operator = (string) ($rule['operator'] ?? '');
        $threshold = $rule['threshold'] ?? null;

        [$result, $observed, $state, $evidence] = match ($evaluator) {
            'empty' => $this->empty($rule, $payload),
            'boolean' => $this->boolean($rule, $payload),
            'numeric_compare' => $this->numericCompare($rule, $payload),
            'count_compare' => $this->countCompare($rule, $payload),
            'newest_age_days' => $this->newestAgeDays($rule, $payload),
            'duplicates' => $this->duplicates($rule, $payload),
            'coverage_percent' => $this->coveragePercent($rule, $payload),
            'field_change' => $this->fieldChange($rule, $payload),
            default => [self::RESULT_NOT_APPLICABLE, null, self::STATE_UNKNOWN, []],
        };

        return [
            'rule_id' => $rule['id'] ?? null,
            'rule_version' => $rule['version'] ?? $this->registry->version(),
            'feature_key' => $rule['feature_key'] ?? null,
            'description' => $rule['description'] ?? null,
            'classification' => $rule['classification'] ?? 'unknown',
            'severity' => $rule['severity'] ?? 'low',
            'result' => $result,
            'observed_value' => $observed,
            'expected_value' => $threshold,
            'operator' => $operator,
            'evidence_state' => $state,
            'evidence_ids' => $evidence,
            'observation_date' => Carbon::now('UTC')->toIso8601String(),
            'scope' => 'normalized audit evidence',
            'completeness' => match ($result) {
                self::RESULT_TRIGGERED, self::RESULT_NOT_TRIGGERED => 'sufficient',
                self::RESULT_NOT_APPLICABLE => 'not_applicable',
                default => 'missing',
            },
            'customer_message' => $rule['customer_message'] ?? null,
            'action_key' => $rule['action_key'] ?? null,
            'requires_owner_approval' => (bool) ($rule['requires_owner_approval'] ?? false),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function empty(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present) {
            return $this->missing($rule, 'required field was not observed');
        }

        $isEmpty = in_array($state, [self::STATE_CONFIRMED_EMPTY, self::STATE_EXPLICIT_ZERO], true);
        $expectsEmpty = ($rule['threshold'] ?? 'empty') === 'empty';
        $triggered = $expectsEmpty ? $isEmpty : ! $isEmpty;

        return [
            $triggered ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $value,
            $state,
            $this->evidenceId((string) ($rule['path'] ?? ''), $value),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function boolean(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present || ! is_bool($value)) {
            return $this->missing($rule, 'required boolean flag was not observed');
        }

        $expected = (bool) ($rule['threshold'] ?? false);

        return [
            $value === $expected ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $value,
            self::STATE_OBSERVED,
            $this->evidenceId((string) ($rule['path'] ?? ''), $value),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function numericCompare(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present || ! is_numeric($value)) {
            return $this->missing($rule, 'required numeric field was not observed');
        }

        $number = $this->number($value);
        $threshold = $this->number($rule['threshold'] ?? null);

        return [
            $this->compare($number, (string) ($rule['operator'] ?? ''), $threshold)
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $number,
            $state,
            $this->evidenceId((string) ($rule['path'] ?? ''), $number),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function countCompare(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present) {
            if ((bool) ($rule['missing_is_insufficient'] ?? true)) {
                return $this->missing($rule, 'collection was not observed');
            }

            $value = [];
            $state = self::STATE_CONFIRMED_EMPTY;
        }

        if (! is_array($value)) {
            return $this->missing($rule, 'field is not a collection');
        }

        $count = count($value);

        return [
            $this->compare($count, (string) ($rule['operator'] ?? ''), (int) ($rule['threshold'] ?? 0))
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $count,
            $count === 0 ? self::STATE_CONFIRMED_EMPTY : self::STATE_OBSERVED,
            $this->evidenceId((string) ($rule['path'] ?? ''), $count),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function newestAgeDays(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present) {
            return $this->missing($rule, 'collection was not observed');
        }

        if (! is_array($value)) {
            return $this->missing($rule, 'field is not a collection');
        }

        if ($value === []) {
            return [self::RESULT_NOT_APPLICABLE, null, self::STATE_CONFIRMED_EMPTY, []];
        }

        $field = (string) ($rule['timestamp_field'] ?? 'timestamp');
        $newest = null;

        foreach ($value as $item) {
            $timestamp = is_array($item) ? ($item[$field] ?? null) : null;
            $parsed = $this->parseTimestamp($timestamp);

            if ($parsed === null) {
                continue;
            }

            if ($newest === null || $parsed->greaterThan($newest)) {
                $newest = $parsed;
            }
        }

        if ($newest === null) {
            return $this->missing($rule, 'no parseable timestamps were observed');
        }

        $ageDays = (int) $newest->diffInDays(Carbon::now('UTC'));
        $threshold = (int) ($rule['threshold'] ?? 0);

        return [
            $this->compare($ageDays, (string) ($rule['operator'] ?? '>'), $threshold)
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $ageDays,
            self::STATE_OBSERVED,
            $this->evidenceId((string) ($rule['path'] ?? '').'.newest', $ageDays),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function duplicates(array $rule, array $payload): array
    {
        [$value, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present) {
            return $this->missing($rule, 'collection was not observed');
        }

        if (! is_array($value)) {
            return $this->missing($rule, 'field is not a collection');
        }

        $field = $rule['dedupe_field'] ?? null;
        $counts = [];

        foreach ($value as $item) {
            $key = is_string($field) && is_array($item)
                ? (string) ($item[$field] ?? '')
                : $this->comparable($item);

            if ($key === '') {
                continue;
            }

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $duplicates = array_values(array_filter($counts, fn (int $count): bool => $count > 1));
        $triggered = $duplicates !== [];

        return [
            $triggered ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $duplicates,
            self::STATE_OBSERVED,
            $this->evidenceId((string) ($rule['path'] ?? '').'.duplicates', $duplicates),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function coveragePercent(array $rule, array $payload): array
    {
        [$points, $present, $state] = $this->resolve((string) ($rule['path'] ?? ''), $payload);

        if (! $present || ! is_array($points)) {
            return $this->missing($rule, 'ranking observations were not available');
        }

        $valid = [];

        foreach ($points as $point) {
            if (! is_array($point)) {
                continue;
            }

            if (($point['status'] ?? null) === 'provider_failure') {
                continue;
            }

            $valid[] = $point;
        }

        if ($valid === []) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, self::STATE_UNKNOWN, []];
        }

        $within = max(1, (int) ($rule['within'] ?? 3));
        $inRange = collect($valid)
            ->filter(fn (array $point): bool => is_numeric($point['position'] ?? null)
                && (int) $point['position'] >= 1
                && (int) $point['position'] <= $within)
            ->count();
        $percent = (float) round(($inRange / count($valid)) * 100, 2);
        $threshold = (float) ($rule['threshold'] ?? 0);

        return [
            $this->compare($percent, (string) ($rule['operator'] ?? '<'), $threshold)
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $percent,
            self::STATE_OBSERVED,
            $this->evidenceId((string) ($rule['path'] ?? '').'.coverage', $percent),
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function fieldChange(array $rule, array $payload): array
    {
        $currentPath = (string) ($rule['current_path'] ?? '');
        $previousPath = (string) ($rule['previous_path'] ?? '');
        [$current, $currentPresent] = $this->resolve($currentPath, $payload);
        [$previous, $previousPresent] = $this->resolve($previousPath, $payload);

        if (! $currentPresent || ! $previousPresent) {
            return $this->missing($rule, 'both current and previous values must be observed');
        }

        $operator = (string) ($rule['operator'] ?? 'changed');

        if ($operator === 'decreased') {
            if (! is_numeric($current) || ! is_numeric($previous)) {
                return $this->missing($rule, 'both values must be numeric to detect a decrease');
            }

            $triggered = (float) $current < (float) $previous;
            $observed = ['current' => (float) $current, 'previous' => (float) $previous];
        } else {
            $changed = $this->comparable($current) !== $this->comparable($previous);
            $triggered = $operator === 'unchanged' ? ! $changed : $changed;
            $observed = ['changed' => $changed, 'current' => $current, 'previous' => $previous];
        }

        return [
            $triggered ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $observed,
            self::STATE_OBSERVED,
            [
                $this->evidenceId($currentPath, $current)[0],
                $this->evidenceId($previousPath, $previous)[0],
            ],
        ];
    }

    /**
     * @return array{0: string, 1: null, 2: string, 3: array<int, string>}
     */
    private function missing(array $rule, string $reason): array
    {
        return [
            (bool) ($rule['missing_is_insufficient'] ?? true)
                ? self::RESULT_INSUFFICIENT_EVIDENCE
                : self::RESULT_NOT_TRIGGERED,
            null,
            self::STATE_UNKNOWN,
            [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: mixed, 1: bool, 2: string}
     */
    private function resolve(string $path, array $payload): array
    {
        if ($path === '') {
            return [null, false, self::STATE_UNKNOWN];
        }

        $segments = explode('.', $path);
        $cursor = $payload;

        foreach ($segments as $index => $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return [null, false, self::STATE_UNKNOWN];
            }

            $cursor = $cursor[$segment];

            if ($index === array_key_last($segments)) {
                break;
            }
        }

        $state = match (true) {
            $cursor === null, $cursor === '', $cursor === [] => self::STATE_CONFIRMED_EMPTY,
            $cursor === 0 || $cursor === 0.0 || $cursor === '0' => self::STATE_EXPLICIT_ZERO,
            default => self::STATE_OBSERVED,
        };

        return [$cursor, true, $state];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceId(string $path, mixed $value): array
    {
        return [substr(hash('sha256', $path.'|'.json_encode($value, JSON_THROW_ON_ERROR)), 0, 24)];
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function compare(int|float $left, string $operator, int|float $right): bool
    {
        return match ($operator) {
            '>', 'is_after' => $left > $right,
            '>=', 'is_at_least' => $left >= $right,
            '<', 'is_before' => $left < $right,
            '<=', 'is_at_most' => $left <= $right,
            '==', 'equals', 'is' => $left == $right,
            '!=', 'not_equals' => $left != $right,
            default => false,
        };
    }

    private function comparable(mixed $value): string
    {
        if (is_scalar($value) || $value === null) {
            return mb_strtolower((string) $value);
        }

        if (is_array($value)) {
            ksort($value);
        }

        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function parseTimestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }
}
