<?php

namespace App\Services\ProfileOptimization\Score;

use InvalidArgumentException;

/**
 * Pure, deterministic calculation of the Greplio Profile Optimization Score.
 * It reads atomic check results and the versioned configuration, nothing else.
 */
class ProfileScoreEngine
{
    public const STATES = ['PASS', 'PARTIAL', 'FAIL', 'UNKNOWN', 'NOT_APPLICABLE'];

    /** @param array<string, mixed>|null $config */
    public function __construct(private readonly ?array $config = null) {}

    /**
     * @param  array<string, array<string, mixed>>  $results  keyed "category.check": state, optional ratio (0..1) for continuous checks
     * @return array<string, mixed>
     */
    public function score(array $results, bool $identityConfirmed = true): array
    {
        $config = $this->config ?? config('profile_score');
        $categories = [];
        $applicableTotal = $assessedTotal = $earnedTotal = 0.0;

        foreach ($config['categories'] as $key => $category) {
            $applicable = $assessed = $earned = 0.0;
            $checks = [];

            foreach ($category['checks'] as $checkKey => $definition) {
                $result = $results["{$key}.{$checkKey}"] ?? ['state' => 'UNKNOWN'];
                $state = $result['state'] ?? 'UNKNOWN';

                if (! in_array($state, self::STATES, true)) {
                    throw new InvalidArgumentException("Invalid state for {$key}.{$checkKey}.");
                }

                $ratio = null;

                if ($state !== 'NOT_APPLICABLE') {
                    $applicable += $definition['weight'];
                }

                if (isset($config['points'][$state])) {
                    $ratio = $result['ratio'] ?? $config['points'][$state];

                    if (! is_numeric($ratio) || ! is_finite((float) $ratio) || $ratio < 0 || $ratio > 1) {
                        throw new InvalidArgumentException("Invalid ratio for {$key}.{$checkKey}.");
                    }

                    $assessed += $definition['weight'];
                    $earned += $definition['weight'] * $ratio;
                }

                $checks[$checkKey] = [...$result, 'state' => $state, 'weight' => $definition['weight'], 'ratio' => $ratio,
                    'earned_points' => $ratio === null ? null : $definition['weight'] * $ratio,
                    'maximum_assessed_points' => $ratio === null ? 0 : $definition['weight']];
            }

            $coverage = $applicable > 0 ? $assessed / $applicable * 100 : null;
            $provisional = $assessed > 0 ? $earned / $assessed * 100 : null;
            $status = match (true) {
                $applicable <= 0 => 'not_applicable',
                $assessed <= 0 => 'not_assessed',
                $coverage + 1e-9 < $config['category_coverage_minimum'] => 'insufficient_evidence',
                default => 'scored',
            };
            $score = $status === 'scored' ? $provisional : null;

            if ($applicable > 0) {
                $applicableTotal += $category['weight'];
                $assessedTotal += $category['weight'] * $assessed / $applicable;
                $earnedTotal += $category['weight'] * $earned / $applicable;
            }

            $categories[$key] = [
                'label' => $category['label'], 'weight' => $category['weight'], 'why' => $category['why'],
                'status' => $status, 'score' => $score, 'display' => $this->display($score), 'band' => $this->band($score, $coverage ?? 0.0),
                'provisional_internal' => $provisional, 'coverage' => $coverage, 'checks' => $checks,
            ];
        }

        $coverage = $applicableTotal > 0 ? $assessedTotal / $applicableTotal * 100 : 0.0;
        $provisional = $assessedTotal > 0 ? $earnedTotal / $assessedTotal * 100 : null;
        $score = $identityConfirmed ? $provisional : null;
        $status = match (true) {
            $score === null => 'insufficient_evidence',
            $coverage + 1e-9 < $config['overall_coverage_minimum'] => 'preliminary',
            default => 'scored',
        };

        return [
            'standard_version' => $config['version'],
            'standard_status' => $config['status'],
            'overall' => [
                'status' => $status,
                'score' => $score, 'display' => $this->display($score), 'band' => $this->band($score, $coverage),
                'coverage' => $coverage, 'applicable_weight' => $applicableTotal, 'assessed_weight' => $assessedTotal,
                'earned_points' => $earnedTotal, 'provisional_internal' => $provisional,
                'identity_confirmed' => $identityConfirmed,
            ],
            'categories' => $categories,
        ];
    }

    /**
     * Integrity flags first, then points at stake divided by effort. Unassessed
     * categories are questions to answer, listed after proven gaps.
     *
     * @param  array<string, mixed>  $score
     * @param  array<int, array<string, string>>  $flags
     * @return array<int, array<string, mixed>>
     */
    public function priorities(array $score, array $flags): array
    {
        $config = $this->config ?? config('profile_score');
        $gaps = $questions = [];

        foreach ($score['categories'] as $key => $category) {
            $plan = $config['priority'][$key];

            if ($category['score'] !== null && $category['score'] < 90) {
                $stake = $category['weight'] * (100 - $category['score']) / 100;
                $gaps[] = ['type' => 'gap', 'category' => $key, 'why' => $category['why'], 'points_at_stake' => round($stake, 2), 'value' => $stake * $plan['customer_value'] / $plan['effort'], ...$plan];
            } elseif ($category['score'] === null && $category['status'] !== 'not_applicable') {
                $questions[] = ['type' => 'confirm', 'category' => $key, 'why' => $category['why'], 'points_at_stake' => null, 'value' => $category['weight'] * $plan['customer_value'] / $plan['effort'], ...$plan];
            }
        }

        foreach ([&$gaps, &$questions] as &$list) {
            usort($list, fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        }

        return [...array_map(fn (array $flag): array => ['type' => 'integrity', 'category' => $flag['key'], 'why' => $flag['detail']], $flags), ...$gaps, ...$questions];
    }

    public function display(?float $score): ?int
    {
        // The epsilon keeps exact halves from being lost to floating point.
        return $score === null ? null : (int) floor($score + 0.5 + 1e-9);
    }

    /** @return array<string, mixed> */
    public function band(?float $score, float $coverage = 100.0): array
    {
        $config = $this->config ?? config('profile_score');

        if ($score === null) {
            return $config['unknown_band'];
        }

        $incomplete = $config['incomplete_band'];

        if ($coverage + 1e-9 < 100 && $this->display($score) >= $incomplete['from']) {
            return $incomplete;
        }

        foreach ($config['bands'] as $band) {
            if ($this->display($score) >= $band['min']) {
                return $band;
            }
        }

        return $config['unknown_band'];
    }
}
