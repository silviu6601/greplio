<?php

namespace App\Services\ProfileAudit;

use App\Constants\EvidenceState;
use App\Services\Prospects\LocalVisibilityService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Deterministic evaluator for versioned audit rules.
 *
 * The evaluator consumes a canonical evidence graph: a map keyed by
 * `evidence_key`, where every item carries its canonical state, value,
 * business identity, provider, snapshot identity, observation date and
 * collection completeness. It never derives an evidence state from a raw
 * value, never calls the network, and never runs AI.
 *
 * Input evidence item shape:
 *   evidence_id, evidence_key, state (EvidenceState), value,
 *   business_identity, provider, snapshot_id, observed_at, fresh_until,
 *   completeness ('complete'|'partial'|'unknown'), scope (optional),
 *   source_reference (optional).
 */
class DeterministicAuditEvaluator
{
    public const RESULT_TRIGGERED = 'triggered';

    public const RESULT_NOT_TRIGGERED = 'not_triggered';

    public const RESULT_INSUFFICIENT_EVIDENCE = 'insufficient_evidence';

    public const RESULT_NOT_APPLICABLE = 'not_applicable';

    public const RESULT_INVALID_RULE = 'invalid_rule';

    private const EVALUATORS = [
        'empty', 'boolean', 'numeric_compare', 'count_compare',
        'newest_age_days', 'duplicates', 'coverage_percent', 'field_change',
    ];

    private const OPERATORS = [
        'empty' => ['is'],
        'boolean' => ['is'],
        'numeric_compare' => ['>', '>=', '<', '<=', '==', '!='],
        'count_compare' => ['>', '>=', '<', '<=', '==', '!='],
        'newest_age_days' => ['>', '>=', '<', '<=', '==', '!='],
        'duplicates' => ['has_duplicates'],
        'coverage_percent' => ['>', '>=', '<', '<=', '==', '!='],
        'field_change' => ['changed', 'unchanged', 'decreased'],
    ];

    private const CLASSIFICATIONS = [
        'official_google_requirement',
        'official_google_recommendation',
        'confirmed_technical_defect',
        'greplio_best_practice',
        'competitive_opportunity',
        'ai_semantic_suggestion',
        'data_quality_issue',
    ];

    private const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public function __construct(
        private readonly DeterministicAuditRuleRegistry $registry,
        private readonly LocalVisibilityService $localVisibility,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function evaluateAll(
        array $evidence,
        array $context = [],
        ?CarbonInterface $referenceTime = null,
    ): array {
        return $this->evaluate(
            collect($this->registry->definitions())
                ->filter(fn (array $rule): bool => (bool) ($rule['active'] ?? true))
                ->all(),
            $evidence,
            $context,
            $referenceTime,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(
        array $rules,
        array $evidence,
        array $context = [],
        ?CarbonInterface $referenceTime = null,
    ): array {
        $referenceTime ??= Carbon::now('UTC');
        $findings = [];

        foreach ($rules as $rule) {
            $errors = $this->validateRule($rule);

            if ($errors !== []) {
                $findings[] = $this->finding($rule, self::RESULT_INVALID_RULE, null, EvidenceState::UNKNOWN->value, [], [
                    'validation_errors' => $errors,
                ]);

                continue;
            }

            $findings[] = $this->evaluateRule($rule, $evidence, $context, $referenceTime);
        }

        return $this->dedupeOverlapping($findings);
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
     * @return array<int, string>
     */
    public function validateRule(array $rule): array
    {
        $errors = [];
        $evaluator = (string) ($rule['evaluator'] ?? '');

        if (! in_array($evaluator, self::EVALUATORS, true)) {
            $errors[] = "Unknown evaluator '{$evaluator}'.";
        }

        if ($evaluator !== '' && ! in_array((string) ($rule['operator'] ?? ''), self::OPERATORS[$evaluator] ?? [], true)) {
            $errors[] = "Operator '{$rule['operator']}' is invalid for evaluator '{$evaluator}'.";
        }

        if (! in_array((string) ($rule['classification'] ?? ''), self::CLASSIFICATIONS, true)) {
            $errors[] = "Unknown classification '{$rule['classification']}'.";
        }

        if (! in_array((string) ($rule['severity'] ?? ''), self::SEVERITIES, true)) {
            $errors[] = "Unknown severity '{$rule['severity']}'.";
        }

        $paths = (array) ($rule['evidence_paths'] ?? []);

        if ($paths === [] && $evaluator !== 'field_change') {
            $errors[] = 'At least one evidence path is required.';
        }

        if ($evaluator === 'field_change') {
            if (blank($rule['current_path'] ?? null) || blank($rule['previous_path'] ?? null)) {
                $errors[] = 'field_change requires both current_path and previous_path.';
            }
        } elseif (blank($rule['path'] ?? null)) {
            $errors[] = 'A primary evidence path is required.';
        }

        $threshold = $rule['threshold'] ?? null;

        if (in_array($evaluator, ['numeric_compare', 'count_compare', 'newest_age_days', 'coverage_percent'], true)
            && ! is_numeric($threshold)) {
            $errors[] = 'A numeric threshold is required.';
        }

        if ($evaluator === 'boolean' && ! is_bool($threshold)) {
            $errors[] = 'A boolean threshold is required.';
        }

        if ($evaluator === 'empty' && ! in_array($threshold, ['empty', 'present'], true)) {
            $errors[] = "Threshold must be 'empty' or 'present'.";
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function evaluateRule(array $rule, array $evidence, array $context, CarbonInterface $referenceTime): array
    {
        $applicability = $this->applicability($rule, $context);

        if ($applicability !== null) {
            return $this->finding($rule, $applicability, null, EvidenceState::NOT_APPLICABLE->value, []);
        }

        $paths = $rule['evaluator'] === 'field_change'
            ? [(string) $rule['current_path'], (string) $rule['previous_path']]
            : (array) ($rule['evidence_paths'] ?? [(string) ($rule['path'] ?? '')]);
        $items = $this->resolveItems($paths, $evidence);
        $eligibility = $this->eligibility($rule, $items, $context, $referenceTime);

        if ($eligibility !== null) {
            return $eligibility;
        }

        [$result, $observed, $state, $evidenceIds] = $this->run($rule, $items, $referenceTime);

        return $this->finding($rule, $result, $observed, $state, $evidenceIds);
    }

    private function applicability(array $rule, array $context): ?string
    {
        foreach ((array) ($rule['applicable_conditions'] ?? []) as $condition => $expected) {
            if (! array_key_exists($condition, $context) || $context[$condition] !== $expected) {
                return self::RESULT_NOT_APPLICABLE;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $paths
     * @param  array<string, array<string, mixed>>  $evidence
     * @return array<string, array<string, mixed>>
     */
    private function resolveItems(array $paths, array $evidence): array
    {
        $items = [];

        foreach ($paths as $path) {
            $items[$path] = is_array($evidence[$path] ?? null) ? $evidence[$path] : null;
        }

        return $items;
    }

    /**
     * @param  array<string, array<string, mixed>|null>  $items
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function eligibility(array $rule, array $items, array $context, CarbonInterface $referenceTime): ?array
    {
        $requiredStates = (array) ($rule['required_states'] ?? []);
        $minCompleteness = (string) ($rule['min_completeness'] ?? 'unknown');
        $completenessRank = ['unknown' => 0, 'partial' => 1, 'complete' => 2];
        $maxAgeDays = is_numeric($rule['max_evidence_age_days'] ?? null) ? (int) $rule['max_evidence_age_days'] : null;

        foreach ($items as $path => $item) {
            if ($item === null) {
                return $this->finding($rule, self::RESULT_INSUFFICIENT_EVIDENCE, null, EvidenceState::UNKNOWN->value, []);
            }

            $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

            if ($requiredStates !== [] && ! in_array($state, $requiredStates, true)) {
                $result = in_array($state, [EvidenceState::UNSUPPORTED->value, EvidenceState::NOT_APPLICABLE->value], true)
                    ? self::RESULT_NOT_APPLICABLE
                    : self::RESULT_INSUFFICIENT_EVIDENCE;

                return $this->finding($rule, $result, $item['value'] ?? null, $state, [$item['evidence_id'] ?? '']);
            }

            if ($requiredStates === [] && in_array($state, [
                EvidenceState::RETRIEVAL_FAILED->value,
                EvidenceState::UNSUPPORTED->value,
                EvidenceState::NOT_APPLICABLE->value,
            ], true)) {
                return $this->finding($rule, self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']);
            }

            $completeness = (string) ($item['completeness'] ?? 'unknown');

            if (($completenessRank[$completeness] ?? 0) < ($completenessRank[$minCompleteness] ?? 0)) {
                return $this->finding($rule, self::RESULT_INSUFFICIENT_EVIDENCE, $item['value'] ?? null, $state, [$item['evidence_id'] ?? '']);
            }

            if ($maxAgeDays !== null && filled($item['observed_at'] ?? null)) {
                $observedAt = $this->parseTimestamp($item['observed_at']);

                if ($observedAt !== null && $observedAt->diffInDays($referenceTime) > $maxAgeDays) {
                    return $this->finding($rule, self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']);
                }
            }

            if (filled($context['business_identity'] ?? null)
                && filled($item['business_identity'] ?? null)
                && $item['business_identity'] !== $context['business_identity']) {
                return $this->finding($rule, self::RESULT_NOT_APPLICABLE, null, $state, [$item['evidence_id'] ?? '']);
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function run(array $rule, array $items, CarbonInterface $referenceTime): array
    {
        $evaluator = (string) $rule['evaluator'];
        $primary = $this->primaryItem($rule, $items);

        return match ($evaluator) {
            'empty' => $this->empty($rule, $primary),
            'boolean' => $this->boolean($rule, $primary),
            'numeric_compare' => $this->numericCompare($rule, $primary),
            'count_compare' => $this->countCompare($rule, $primary),
            'newest_age_days' => $this->newestAgeDays($rule, $primary, $referenceTime),
            'duplicates' => $this->duplicates($rule, $primary),
            'coverage_percent' => $this->coveragePercent($rule, $primary),
            'field_change' => $this->fieldChange($rule, $items),
            default => [self::RESULT_INVALID_RULE, null, EvidenceState::UNKNOWN->value, []],
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function primaryItem(array $rule, array $items): array
    {
        $key = (string) ($rule['path'] ?? (array_key_first($items) ?? ''));

        return $items[$key] ?? [];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function empty(array $rule, array $item): array
    {
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);
        $value = $item['value'] ?? null;

        if (in_array($state, [EvidenceState::UNKNOWN->value, EvidenceState::RETRIEVAL_FAILED->value], true)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, $value, $state, [$item['evidence_id'] ?? '']];
        }

        $isEmpty = in_array($state, [EvidenceState::CONFIRMED_EMPTY->value, EvidenceState::EXPLICIT_ZERO->value], true);
        $expectsEmpty = ($rule['threshold'] ?? 'empty') === 'empty';

        return [
            ($expectsEmpty ? $isEmpty : ! $isEmpty) ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $value,
            $state,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function boolean(array $rule, array $item): array
    {
        $value = $item['value'] ?? null;
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

        if (! is_bool($value)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        return [
            $value === (bool) ($rule['threshold'] ?? false) ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $value,
            EvidenceState::OBSERVED->value,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function numericCompare(array $rule, array $item): array
    {
        $value = $item['value'] ?? null;
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

        if (! is_numeric($value)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        $number = (float) $value;

        return [
            $this->compare($number, (string) $rule['operator'], (float) $rule['threshold'])
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $number,
            $state,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function countCompare(array $rule, array $item): array
    {
        $value = $item['value'] ?? null;
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

        if (! is_array($value)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        $count = count($value);

        return [
            $this->compare($count, (string) $rule['operator'], (int) $rule['threshold'])
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $count,
            $count === 0 ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function newestAgeDays(array $rule, array $item, CarbonInterface $referenceTime): array
    {
        $value = $item['value'] ?? null;
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

        if (! is_array($value)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        if ($value === []) {
            return [self::RESULT_NOT_APPLICABLE, null, EvidenceState::CONFIRMED_EMPTY->value, []];
        }

        $field = (string) ($rule['timestamp_field'] ?? 'observed_at');
        $newest = null;

        foreach ($value as $entry) {
            $timestamp = is_array($entry) ? ($entry[$field] ?? null) : $entry;
            $parsed = $this->parseTimestamp($timestamp);

            if ($parsed === null) {
                continue;
            }

            if ($parsed->greaterThan($referenceTime)) {
                continue;
            }

            if ($newest === null || $parsed->greaterThan($newest)) {
                $newest = $parsed;
            }
        }

        if ($newest === null) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        $ageDays = (int) $newest->diffInDays($referenceTime);

        return [
            $this->compare($ageDays, (string) $rule['operator'], (int) $rule['threshold'])
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $ageDays,
            EvidenceState::OBSERVED->value,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function duplicates(array $rule, array $item): array
    {
        $value = $item['value'] ?? null;
        $state = (string) ($item['state'] ?? EvidenceState::UNKNOWN->value);

        if (! is_array($value)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $state, [$item['evidence_id'] ?? '']];
        }

        $field = $rule['dedupe_field'] ?? null;
        $counts = [];

        foreach ($value as $entry) {
            $key = is_string($field) && is_array($entry)
                ? (string) ($entry[$field] ?? '')
                : $this->comparable($entry);

            if ($key === '') {
                continue;
            }

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $duplicates = array_values(array_filter($counts, fn (int $count): bool => $count > 1));

        return [
            $duplicates !== [] ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $duplicates,
            EvidenceState::OBSERVED->value,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * Delegates to the canonical LocalVisibilityService so there is exactly one
     * ranking formula. Only completed, unambiguous observations are counted.
     *
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function coveragePercent(array $rule, array $item): array
    {
        $points = $item['value'] ?? null;

        if (! is_array($points)) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, $item['state'] ?? EvidenceState::UNKNOWN->value, [$item['evidence_id'] ?? '']];
        }

        $visibility = $this->localVisibility->compute([
            'geographic' => [['points' => $points]],
            'search_depth' => (int) ($rule['search_depth'] ?? 20),
        ]);

        if (! $visibility['sufficient_evidence']) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, EvidenceState::UNKNOWN->value, [$item['evidence_id'] ?? '']];
        }

        $within = (int) ($rule['within'] ?? 3);
        $observed = $within === 10 ? $visibility['top_ten_observations'] : $visibility['top_three_observations'];
        $valid = $visibility['valid_observations'];
        $percent = $valid > 0 ? round(($observed / $valid) * 100, 2) : null;

        if ($percent === null) {
            return [self::RESULT_INSUFFICIENT_EVIDENCE, null, EvidenceState::UNKNOWN->value, [$item['evidence_id'] ?? '']];
        }

        return [
            $this->compare((float) $percent, (string) $rule['operator'], (float) $rule['threshold'])
                ? self::RESULT_TRIGGERED
                : self::RESULT_NOT_TRIGGERED,
            $percent,
            EvidenceState::OBSERVED->value,
            [$item['evidence_id'] ?? ''],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array{0: string, 1: mixed, 2: string, 3: array<int, string>}
     */
    private function fieldChange(array $rule, array $items): array
    {
        $current = $items[$rule['current_path']] ?? [];
        $previous = $items[$rule['previous_path']] ?? [];
        $operator = (string) $rule['operator'];
        $currentValue = $current['value'] ?? null;
        $previousValue = $previous['value'] ?? null;

        if ($operator === 'decreased') {
            if (! is_numeric($currentValue) || ! is_numeric($previousValue)) {
                return [self::RESULT_INSUFFICIENT_EVIDENCE, null, EvidenceState::UNKNOWN->value, []];
            }

            $triggered = (float) $currentValue < (float) $previousValue;
            $observed = ['current' => (float) $currentValue, 'previous' => (float) $previousValue];
        } else {
            $changed = $this->comparable($currentValue) !== $this->comparable($previousValue);
            $triggered = $operator === 'unchanged' ? ! $changed : $changed;
            $observed = ['changed' => $changed, 'current' => $currentValue, 'previous' => $previousValue];
        }

        return [
            $triggered ? self::RESULT_TRIGGERED : self::RESULT_NOT_TRIGGERED,
            $observed,
            EvidenceState::OBSERVED->value,
            array_values(array_filter([$current['evidence_id'] ?? '', $previous['evidence_id'] ?? ''])),
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<int, string>  $evidenceIds
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function finding(
        array $rule,
        string $result,
        mixed $observed,
        string $state,
        array $evidenceIds,
        array $extra = [],
    ): array {
        return [
            'rule_id' => $rule['id'] ?? null,
            'rule_version' => $rule['version'] ?? $this->registry->version(),
            'feature_key' => $rule['feature_key'] ?? null,
            'description' => $rule['description'] ?? null,
            'classification' => $rule['classification'] ?? 'unknown',
            'severity' => $rule['severity'] ?? 'low',
            'result' => $result,
            'observed_value' => $observed,
            'expected_value' => $rule['threshold'] ?? null,
            'operator' => $rule['operator'] ?? null,
            'evidence_state' => $state,
            'evidence_ids' => $evidenceIds,
            'completeness' => in_array($result, [self::RESULT_TRIGGERED, self::RESULT_NOT_TRIGGERED], true)
                ? 'sufficient'
                : ($result === self::RESULT_NOT_APPLICABLE ? 'not_applicable' : 'missing'),
            'customer_message' => $rule['customer_message'] ?? null,
            'action_key' => $rule['action_key'] ?? null,
            'requires_owner_approval' => (bool) ($rule['requires_owner_approval'] ?? false),
            ...$extra,
        ];
    }

    /**
     * Deduplicate overlapping symptoms so one root cause is not presented as
     * several separate problems. A zero value already implies the limited
     * variant; only the most specific rule survives.
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    private function dedupeOverlapping(array $findings): array
    {
        $overlapGroups = [
            ['public_photo_count_zero', 'public_photo_count_limited'],
        ];

        foreach ($overlapGroups as $group) {
            $specific = $group[0];
            $specificTriggered = collect($findings)
                ->firstWhere(fn (array $finding): bool => $finding['rule_id'] === $specific && $finding['result'] === self::RESULT_TRIGGERED);

            if ($specificTriggered === null) {
                continue;
            }

            $findings = collect($findings)
                ->filter(function (array $finding) use ($specific, $group): bool {
                    return ! (in_array($finding['rule_id'], $group, true)
                        && $finding['rule_id'] !== $specific
                        && $finding['result'] === self::RESULT_TRIGGERED);
                })
                ->values()
                ->all();
        }

        return $findings;
    }

    private function compare(int|float $left, string $operator, int|float $right): bool
    {
        return match ($operator) {
            '>' => $left > $right,
            '>=' => $left >= $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            '==', 'is' => $left == $right,
            '!=', 'not_equals' => $left != $right,
            default => false,
        };
    }

    private function comparable(mixed $value): string
    {
        return hash('sha256', json_encode($this->canonicalize($value), JSON_THROW_ON_ERROR));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $result = [];

            foreach ($value as $key => $entry) {
                $result[$key] = $this->canonicalize($entry);
            }

            if (! $isList) {
                ksort($result);
            }

            return $result;
        }

        if (is_string($value)) {
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));

            if (preg_match('#^https?://#i', $value)) {
                return $this->canonicalUrl($value);
            }

            return mb_strtolower($value);
        }

        return $value;
    }

    private function canonicalUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || blank($parts['host'] ?? null)) {
            return mb_strtolower($url);
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = mb_strtolower((string) $parts['host']);
        $port = $parts['port'] ?? null;

        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);
        unset($query['utm_source'], $query['utm_medium'], $query['utm_campaign'], $query['utm_term'], $query['utm_content'], $query['gclid']);
        ksort($query);

        return "{$scheme}://{$host}".($port !== null ? ":{$port}" : '').$path
            .($query !== [] ? '?'.http_build_query($query) : '');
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
