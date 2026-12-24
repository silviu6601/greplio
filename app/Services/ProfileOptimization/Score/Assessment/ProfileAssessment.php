<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

use App\Services\ProfileOptimization\Score\ProfileScoreEngine;
use InvalidArgumentException;

/**
 * Deterministic evaluation of the versioned assessment catalogue. It reads
 * observations (what was seen, where and when) and never calls AI or a provider.
 */
class ProfileAssessment
{
    public const SCOPES = ['PUBLIC_PROVIDER', 'PUBLIC_WEBSITE', 'PUBLIC_GOOGLE_PROFILE', 'CONNECTED_GOOGLE', 'OWNER_CONFIRMED', 'COMPETITOR_BENCHMARK', 'AI_DERIVED_FROM_VERIFIED_EVIDENCE', 'HISTORICAL_SNAPSHOT'];

    public const STATUSES = ['observed', 'verified_absent', 'unavailable', 'provider_error', 'conflict', 'not_applicable'];

    /** @return array<string, array<string, mixed>> atomic checks keyed "area.check" */
    public function catalogue(): array
    {
        $checks = [];
        foreach (config('profile_assessment.areas') as $areaKey => $area) {
            foreach ($area['criteria'] as $criterion => [$share, $improvement, $items]) {
                foreach ($items as $key => $definition) {
                    [$label, $rule, $class, $sources, $flags] = array_pad(explode('|', $definition), 5, '');
                    $flags = array_filter(explode(',', $flags));
                    $checks["{$areaKey}.{$key}"] = [
                        'id' => "{$areaKey}.{$key}", 'area' => $areaKey, 'criterion' => $criterion, 'share' => $share,
                        'label' => $label, 'rule' => $rule, 'class' => $class, 'sources' => explode(',', $sources),
                        'access' => $access = $this->access("{$areaKey}.{$key}", $flags),
                        'public_measures' => config('profile_assessment.access.partial')["{$areaKey}.{$key}"] ?? null,
                        'owner_required' => in_array('owner', $flags, true), 'ai' => in_array('ai', $flags, true),
                        'scored' => $rule !== 'flag' && $area['parent'] !== null,
                        'parent' => $area['parent'], 'area_points' => $area['points'], 'improvement' => $improvement,
                        'outcome' => $area['outcome'], 'monitor' => $area['monitor'],
                    ];
                }
            }
        }

        return $checks;
    }

    /** @param array<int, string> $flags */
    private function access(string $id, array $flags): string
    {
        $connected = config('profile_assessment.access.connected');

        return match (true) {
            in_array($id, $connected, true) || in_array(explode('.', $id)[0].'.*', $connected, true) => 'CONNECTED_REQUIRED',
            array_key_exists($id, config('profile_assessment.access.partial')) => 'PUBLIC_PARTIALLY_OBSERVABLE',
            in_array('owner', $flags, true) => 'OWNER_CONFIRMATION_REQUIRED',
            default => 'PUBLIC_OBSERVABLE',
        };
    }

    /**
     * @param  array<string, mixed>  $observation
     * @return array{state: string, ratio: float|null, reason: string}
     */
    public function evaluate(array $check, ?array $observation, ?string $assessedAt = null): array
    {
        $result = fn (string $state, string $reason, ?float $ratio = null): array => compact('state', 'ratio', 'reason');

        if ($observation === null) {
            return $result('UNKNOWN', 'No evidence was collected for this check.');
        }

        $status = $observation['status'] ?? 'observed';
        $scope = $observation['scope'] ?? null;
        if (! in_array($status, self::STATUSES, true) || ($status === 'observed' && ! in_array($scope, self::SCOPES, true))) {
            throw new InvalidArgumentException("Invalid observation for {$check['id']}.");
        }

        if ($status === 'not_applicable') {
            return $result('NOT_APPLICABLE', 'Does not apply to this business.');
        }
        if ($status === 'provider_error') {
            return $result('UNKNOWN', 'The source could not be read.');
        }
        if ($status === 'unavailable') {
            return $result('UNKNOWN', 'The source does not provide this.');
        }
        if ($status === 'conflict') {
            return $result('UNKNOWN', 'Sources disagree; this needs confirmation.');
        }
        // Website-advertised or public data never counts as owner-confirmed.
        if ($check['owner_required'] && ! in_array($scope, ['OWNER_CONFIRMED', 'CONNECTED_GOOGLE'], true)) {
            return $result('UNKNOWN', 'Needs the owner to confirm.');
        }
        if ($status === 'verified_absent') {
            return $result('FAIL', 'Confirmed as missing.');
        }

        $value = $observation['value'] ?? null;
        if ($value === null || $value === '' || $value === []) {
            return $result('UNKNOWN', 'The source returned an empty value, which does not prove it is missing.');
        }

        [$rule, $argument] = array_pad(explode(':', $check['rule'], 2), 2, null);

        if ($rule === 'recency' || $rule === 'age') {
            $then = strtotime((string) $value);
            $now = strtotime((string) ($observation['observed_at'] ?? $assessedAt));
            // Placeholder epoch timestamps and future dates are not publication dates.
            if ($then === false || $now === false || $then < 31536000 || $then > $now + 86400) {
                return $result('UNKNOWN', 'No reliable date was available.');
            }
            $days = max(0, (int) floor(($now - $then) / 86400));
            if ($rule === 'age') {
                $formulas = config('profile_score.formulas');

                return $result($days <= $formulas['recency_pass_days'] ? 'PASS' : ($days <= $formulas['recency_partial_days'] ? 'PARTIAL' : 'FAIL'), "{$days} days old.");
            }
            $ratio = 0.0;
            foreach (config("profile_score.recency_steps.{$argument}") as $limit => $share) {
                if ($days <= $limit) {
                    $ratio = $share;
                    break;
                }
            }

            return $result($ratio >= 1 ? 'PASS' : ($ratio <= 0 ? 'FAIL' : 'PARTIAL'), "{$days} days old.", $ratio);
        }

        if ($rule === 'ratio') {
            if (! is_numeric($value) || $value < 0 || $value > 1) {
                throw new InvalidArgumentException("Invalid ratio for {$check['id']}.");
            }

            return $result($value >= 1 ? 'PASS' : ($value <= 0 ? 'FAIL' : 'PARTIAL'), round($value * 100).'% met.', (float) $value);
        }

        if ($rule === 'bool') {
            return match ($value) {
                true => $result('PASS', 'Met.'),
                false => $result('FAIL', 'Not met.'),
                'partial' => $result('PARTIAL', 'Partly met.'),
                default => $result('UNKNOWN', 'The value was not usable.'),
            };
        }

        if ($rule === 'state') {
            return in_array($value, ['PASS', 'PARTIAL', 'FAIL', 'UNKNOWN'], true)
                ? $result($value, 'Assessed from the cited evidence.')
                : $result('UNKNOWN', 'The value was not usable.');
        }

        return $result('UNKNOWN', 'Diagnostic only.');
    }

    /**
     * @param  array<string, mixed>  $business  report_id, place_id, cid, address, category, vertical
     * @param  array<string, array<string, mixed>>  $observations
     * @return array<string, mixed>
     */
    public function assess(array $business, array $observations, string $assessedAt, string $scope = 'connected'): array
    {
        $catalogue = $this->catalogue();
        if ($unknown = array_diff(array_keys($observations), array_keys($catalogue))) {
            throw new InvalidArgumentException('Unknown check: '.implode(', ', $unknown));
        }

        if (! in_array($scope, ['public', 'connected'], true)) {
            throw new InvalidArgumentException("Unknown scope {$scope}.");
        }
        if ($scope === 'public') {
            // A public variant accepts public evidence for the narrower question it states.
            foreach ($catalogue as &$check) {
                $check['owner_required'] = $check['owner_required'] && $check['access'] !== 'PUBLIC_PARTIALLY_OBSERVABLE';
            }
            unset($check);
        }
        $inScope = fn (array $check): bool => $scope === 'connected' || str_starts_with($check['access'], 'PUBLIC_');

        $states = [];
        foreach ($catalogue as $id => $check) {
            $excluded = in_array($business['vertical'] ?? null, config("profile_assessment.not_applicable.{$check['area']}", []), true);
            $states[$id] = $excluded
                ? ['state' => 'NOT_APPLICABLE', 'ratio' => null, 'reason' => 'Does not apply to this kind of business.']
                : $this->evaluate($check, $observations[$id] ?? null, $assessedAt);
        }

        // A criterion's share is divided among the checks that apply to this business.
        $applicable = [];
        foreach ($catalogue as $id => $check) {
            if ($check['scored'] && $states[$id]['state'] !== 'NOT_APPLICABLE') {
                $group = "{$check['area']}.{$check['criterion']}";
                $applicable[$group] = ($applicable[$group] ?? 0) + 1;
            }
        }

        $shared = [];
        foreach (config('profile_assessment.implied') as $second => $first) {
            if ($states[$first]['state'] === 'FAIL' && $states[$second]['state'] === 'FAIL') {
                $shared[$second] = $first;
            }
        }
        $weight = fn (array $check): float => ($count = $applicable["{$check['area']}.{$check['criterion']}"] ?? 0) === 0 || ! $check['scored']
            || $states[$check['id']]['state'] === 'NOT_APPLICABLE' || isset($shared[$check['id']]) ? 0.0 : $check['area_points'] * $check['share'] / 100 / $count;

        $config = config('profile_score');
        $config['version'] = config('profile_assessment.version');
        $results = [];
        foreach ($config['categories'] as &$category) {
            $category['checks'] = [];
        }
        unset($category);
        foreach ($catalogue as $id => $check) {
            if (! $check['scored']) {
                continue;
            }
            $key = str_replace('.', '_', "{$check['area']}_{$id}");
            $config['categories'][$check['parent']]['checks'][$key] = ['weight' => $inScope($check) ? $weight($check) : 0];
            $results["{$check['parent']}.{$key}"] = ['state' => $states[$id]['state'], ...($states[$id]['ratio'] === null ? [] : ['ratio' => $states[$id]['ratio']])];
        }

        // In public scope a parent counts only for the part that can be seen publicly, so nothing is scaled up.
        $all = $seen = [];
        $total = $assessedAll = 0.0;
        foreach ($catalogue as $id => $check) {
            if (($share = $weight($check)) > 0) {
                $all[$check['parent']] = ($all[$check['parent']] ?? 0) + $share;
                $seen[$check['parent']] = ($seen[$check['parent']] ?? 0) + ($inScope($check) ? $share : 0);
                $total += $share;
                $assessedAll += $inScope($check) && in_array($states[$id]['state'], ['PASS', 'PARTIAL', 'FAIL'], true) ? $share : 0;
            }
        }
        foreach ($config['categories'] as $key => &$category) {
            $category['weight'] = isset($all[$key]) ? $category['weight'] * $seen[$key] / $all[$key] : $category['weight'];
        }
        unset($category);

        $engine = new ProfileScoreEngine($config);
        $score = $engine->score($results, filled($business['place_id'] ?? null));
        $score['standard_status'] = config('profile_assessment.status');

        $records = [];
        foreach ($catalogue as $id => $check) {
            $o = $observations[$id] ?? [];
            $state = $states[$id]['state'];
            $records[] = [
                'assessment_id' => hash('sha256', implode('|', [$business['report_id'] ?? '', $id, config('profile_assessment.version'), $assessedAt])),
                'standard_version' => config('profile_assessment.version'), 'business_id' => $business['report_id'] ?? null,
                'place_id' => $business['place_id'] ?? null, 'cid' => $business['cid'] ?? null, 'location' => $business['address'] ?? null,
                'area' => $check['area'], 'check' => $id, 'label' => $check['label'], 'class' => $check['class'],
                'applicable' => $state !== 'NOT_APPLICABLE', 'evidence_status' => $o['status'] ?? null, 'evidence_source' => $o['source'] ?? null, 'evidence_ref' => $o['ref'] ?? null,
                'observed_at' => $o['observed_at'] ?? null, 'evidence_scope' => $o['scope'] ?? null, 'value_observed' => $o['value'] ?? null,
                'expected' => $check['label'], 'benchmark' => $o['benchmark'] ?? null, 'state' => $state,
                'ratio' => $states[$id]['ratio'], 'weight' => $inScope($check) ? $weight($check) : 0, 'full_weight' => $weight($check),
                'access' => $check['access'], 'in_scope' => $inScope($check), 'public_measures' => $check['public_measures'], 'shared_with' => $shared[$id] ?? null,
                'confidence' => $state === 'UNKNOWN' ? 'none' : ($o['confidence'] ?? ($check['ai'] ? 'medium' : 'high')),
                'explanation' => $o['note'] ?? $states[$id]['reason'],
                'improvement' => in_array($state, ['FAIL', 'PARTIAL'], true) ? $check['improvement'] : null,
                'owner_confirmation_required' => $state === 'UNKNOWN' && $check['owner_required'],
                'capability' => $check['monitor']['can'], 'publication_status' => 'not_published',
            ];
        }

        return [...$score, 'scope' => $scope, 'full_availability' => $total > 0 ? $assessedAll / $total * 100 : 0.0, 'assessed_at' => $assessedAt, 'business' => $business, 'areas' => $this->areas($records), 'records' => $records,
            'priorities' => $this->priorities($records), 'alerts' => $this->alerts($records, $observations)];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array<string, array<string, mixed>>
     */
    private function areas(array $records): array
    {
        $engine = new ProfileScoreEngine;
        $areas = [];
        foreach (config('profile_assessment.areas') as $key => $area) {
            $rows = array_filter($records, fn (array $r): bool => $r['area'] === $key);
            $applicable = array_sum(array_column(array_filter($rows, fn (array $r): bool => $r['applicable']), 'weight'));
            $assessed = array_filter($rows, fn (array $r): bool => in_array($r['state'], ['PASS', 'PARTIAL', 'FAIL'], true) && $r['weight'] > 0);
            $weight = array_sum(array_column($assessed, 'weight'));
            $earned = array_sum(array_map(fn (array $r): float => $r['weight'] * ($r['ratio'] ?? config("profile_score.points.{$r['state']}")), $assessed));
            $coverage = $applicable > 0 ? $weight / $applicable * 100 : null;
            $rowsApply = array_filter($rows, fn (array $r): bool => $r['applicable']);
            $status = match (true) {
                $rowsApply === [] => 'not_applicable',
                $area['parent'] === null => 'status_only',
                $applicable <= 0 => 'needs_connection',
                $assessed === [] => 'not_assessed',
                $coverage + 1e-9 < config('profile_score.category_coverage_minimum') => 'insufficient_evidence',
                default => 'scored',
            };
            $score = $coverage !== null && $coverage + 1e-9 >= config('profile_score.category_coverage_minimum') ? $earned / $weight * 100 : null;
            $areas[$key] = [
                'title' => $area['title'], 'status' => $status, 'parent' => $area['parent'], 'points' => $area['points'], 'checks' => count($rows),
                'states' => array_count_values(array_column($rows, 'state')), 'coverage' => $coverage,
                'score' => $score, 'display' => $engine->display($score), 'band' => $engine->band($score, $coverage ?? 0.0),
            ];
        }

        return $areas;
    }

    /**
     * Integrity concerns, reported beside the score and never deducted from it. Only confirmed
     * evidence takes the configured severity; anything public or disputed goes to the owner first.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, array<string, mixed>>  $observations
     * @return array<int, array<string, mixed>>
     */
    private function alerts(array $records, array $observations): array
    {
        $alerts = [];
        foreach ($records as $record) {
            $o = $observations[$record['check']] ?? [];
            if ($record['area'] !== 'integrity' || ! ($o['concern'] ?? false)) {
                continue;
            }
            $confirmed = ($o['status'] ?? 'observed') === 'observed' && in_array($o['scope'] ?? null, ['CONNECTED_GOOGLE', 'OWNER_CONFIRMED'], true);
            $alerts[] = [
                'type' => 'PROFILE_INTEGRITY_ALERT', 'check' => $record['check'], 'label' => $record['label'],
                'severity' => $confirmed ? config('profile_assessment.integrity_severity.'.substr($record['check'], 10), 'informational') : 'needs_owner_confirmation',
                'evidence_ref' => $o['ref'] ?? null, 'evidence_scope' => $o['scope'] ?? null, 'observed_at' => $o['observed_at'] ?? null,
                'explanation' => $record['explanation'],
            ];
        }
        $order = ['critical', 'important', 'needs_owner_confirmation', 'informational'];
        usort($alerts, fn (array $x, array $y): int => array_search($x['severity'], $order, true) <=> array_search($y['severity'], $order, true));

        return $alerts;
    }

    /**
     * Verified deficiencies only: points at stake times customer value, divided by effort.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array<string, mixed>>
     */
    private function priorities(array $records): array
    {
        $found = [];
        foreach ($records as $record) {
            if (! in_array($record['state'], ['FAIL', 'PARTIAL'], true) || $record['weight'] <= 0) {
                continue;
            }
            $parent = config("profile_assessment.areas.{$record['area']}.parent");
            $plan = config("profile_score.priority.{$parent}");
            $lost = $record['weight'] * (1 - ($record['ratio'] ?? config("profile_score.points.{$record['state']}")));
            $found[$record['area']] ??= ['area' => $record['area'], 'checks' => [], 'points_at_stake' => 0.0, 'value' => 0.0, 'needs' => $plan['needs'], 'improvement' => $record['improvement']];
            $found[$record['area']]['checks'][] = $record['check'];
            $found[$record['area']]['points_at_stake'] += $lost;
            $found[$record['area']]['value'] += $lost * $plan['customer_value'] / $plan['effort'];
        }
        usort($found, fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return $found;
    }

    public function vertical(?string $category): ?string
    {
        $category = mb_strtolower((string) $category);
        foreach (config('profile_assessment.verticals') as $key => $vertical) {
            foreach ($vertical['words'] as $word) {
                if (preg_match('/\b'.preg_quote(trim($word), '/').'/', $category) === 1) {
                    return $key;
                }
            }
        }

        return null;
    }
}
