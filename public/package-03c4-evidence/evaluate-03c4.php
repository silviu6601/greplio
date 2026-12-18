<?php

use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = __DIR__;
$expectations = json_decode((string) file_get_contents($root.'/reference-expectations.json'), true);
$measurement = json_decode((string) file_get_contents($root.'/measurement-reconciliation.json'), true);
$htmlReview = json_decode((string) file_get_contents($root.'/html-review.json'), true);
$measurementByBusiness = collect($measurement['results'])->keyBy('business');
$reviewByBusiness = collect($htmlReview['results'])->keyBy('business');
$visibility = app(LocalVisibilityService::class);
$results = [];

foreach ($expectations['rules'] as $business => $rules) {
    $report = ProspectReport::query()->where('business_name', $business)->latest('id')->first();

    if (! $report instanceof ProspectReport) {
        $results[] = ['business' => $business, 'status' => 'MISSING_REPORT', 'checks' => [], 'executed' => 0, 'passed' => 0, 'failed' => 0, 'untested' => 0];

        continue;
    }

    $ci = (array) $report->competitor_intelligence;
    $checks = [];
    $executed = 0;
    $passed = 0;
    $failed = 0;
    $untested = 0;

    foreach ($rules as $rule) {
        $type = (string) ($rule['type'] ?? '');
        $outcome = evaluateRule($rule, $ci, $report, $visibility);

        if ($outcome === null) {
            $untested++;
            $checks[] = ['rule' => $rule, 'result' => 'UNTESTED', 'note' => 'Rule type is not supported by this evaluator.'];

            continue;
        }

        $executed++;
        $checks[] = ['rule' => $rule, 'result' => $outcome ? 'pass' : 'fail'];
        $outcome ? $passed++ : $failed++;
    }

    $measurementRow = $measurementByBusiness->get($business);
    $reviewRow = $reviewByBusiness->get($business);
    $structural = [
        'measurement_reconciles' => $measurementRow['measurement_reconciles'] ?? false,
        'rendered_reconciles' => $measurementRow['rendered_reconciles'] ?? false,
        'frozen_reconciles' => $measurementRow['frozen_reconciles'] ?? false,
        'no_classification_conflicts' => empty($reviewRow['classification_conflicts'] ?? null),
        'owner_classification_burden_removed' => $reviewRow['owner_classification_burden_removed'] ?? false,
    ];

    $results[] = [
        'business' => $business,
        'report_id' => $report->id,
        'status' => 'evaluated',
        'reference' => [
            'defined' => count($rules),
            'executed' => $executed,
            'passed' => $passed,
            'failed' => $failed,
            'untested' => $untested,
            'score' => $executed === 0 ? null : round(100 * $passed / $executed, 1),
            'checks' => $checks,
        ],
        'structural' => $structural,
        'structural_score' => round(100 * collect($structural)->filter()->count() / count($structural), 1),
    ];
}

$missing = collect($results)->filter(fn (array $row): bool => ($row['status'] ?? null) !== 'evaluated')->count();
$untestedBusinesses = collect($results)->filter(fn (array $row): bool => ($row['reference']['executed'] ?? 0) === 0)->pluck('business')->all();
$failedReferences = collect($results)->filter(fn (array $row): bool => ($row['reference']['failed'] ?? 0) > 0)->pluck('business')->all();

file_put_contents(
    $root.'/evaluation.json',
    json_encode([
        'generated_at' => now()->toIso8601String(),
        'evaluator' => 'codex_stabilization_evaluation',
        'layers' => [
            'structural' => 'executed',
            'reference' => 'executed',
            'independent_ai_quality' => 'not_run_in_stabilization_package_backlogged_for_growth_opportunity_engine',
        ],
        'missing_reports' => $missing,
        'untested_businesses' => $untestedBusinesses,
        'failed_reference_businesses' => $failedReferences,
        'results' => $results,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
);

echo 'wrote evaluation.json with '.count($results).' businesses; untested='.count($untestedBusinesses).'; failed='.count($failedReferences)."\n";

function evaluateRule(array $rule, array $ci, ProspectReport $report, LocalVisibilityService $visibility): ?bool
{
    $type = (string) ($rule['type'] ?? '');

    return match ($type) {
        'not_in' => ! collect((array) ($rule['bucket'] ?? []))
            ->flatMap(fn (string $bucket): array => array_column((array) ($ci[$bucket] ?? []), 'name'))
            ->contains(fn (string $name): bool => normalizeName($name) === normalizeName((string) ($rule['name'] ?? ''))),
        'single_bucket' => collect((array) ($rule['bucket'] ?? []))
            ->sum(fn (string $bucket): int => collect((array) ($ci[$bucket] ?? []))
                ->filter(fn (array $row): bool => normalizeName((string) ($row['name'] ?? '')) === normalizeName((string) ($rule['name'] ?? '')))
                ->count()) === 1,
        'ownership' => (function () use ($rule, $ci): bool {
            foreach ((array) ($ci[$rule['bucket'] ?? 'internal'] ?? []) as $row) {
                if (normalizeName((string) ($row['name'] ?? '')) === normalizeName((string) ($rule['name'] ?? ''))) {
                    if (($rule['ownership'] ?? null) !== null && ($row['ownership'] ?? null) !== $rule['ownership']) {
                        return false;
                    }

                    if (($rule['belongs_to_name'] ?? null) !== null && (string) ($row['belongs_to_name'] ?? '') !== $rule['belongs_to_name']) {
                        return false;
                    }

                    return true;
                }
            }

            return false;
        })(),
        'no_measured_unmeasured_conflict' => (function () use ($ci): bool {
            $measured = collect((array) ($ci['gaps'] ?? []))->pluck('offering_id')->unique()->all();
            $unmeasured = collect((array) ($ci['unmeasured_offerings'] ?? []))->pluck('offering_id')->all();

            return array_intersect($measured, $unmeasured) === [];
        })(),
        'measurement' => (function () use ($rule, $report, $visibility): bool {
            $rankings = $visibility->perKeywordRankings((array) $report->search_visibility);

            return collect($rankings)->sum((string) ($rule['field'] ?? '')) === (int) ($rule['value'] ?? -1);
        })(),
        default => null,
    };
}

function normalizeName(string $name): string
{
    return mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', $name) ?? ''));
}
