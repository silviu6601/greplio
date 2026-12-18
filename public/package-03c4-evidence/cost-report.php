<?php

use App\Models\AiCostReservation;
use App\Models\ProspectProviderCall;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$since = '2026-12-18 20:00:00';
$aiRows = AiCostReservation::query()
    ->where('operation', 'competitor_interpretation')
    ->where('created_at', '>', $since)
    ->get();
$providerRows = ProspectProviderCall::query()
    ->where('created_at', '>', $since)
    ->whereIn('operation', ['competitor_profile', 'geo_scan', 'maps'])
    ->get();

$report = [
    'generated_at' => now()->toIso8601String(),
    'scope' => 'Package 03C.4 stabilization',
    'provider_new_spend_usd' => round((float) $providerRows->sum('cost_usd'), 6),
    'provider_calls' => count($providerRows),
    'ai_interpretation' => [
        'attempts' => count($aiRows),
        'settled' => $aiRows->where('status', 'settled')->count(),
        'failed' => $aiRows->where('status', 'failed')->count(),
        'reserved' => $aiRows->where('status', 'reserved')->count(),
        'settled_estimated_usd' => round((float) $aiRows->where('status', 'settled')->sum('estimated_cost_usd'), 6),
        'settled_reserved_usd' => round((float) $aiRows->where('status', 'settled')->sum('reserved_cost_usd'), 6),
        'provider_confirmed_usd' => round((float) $aiRows->sum('provider_confirmed_cost_usd'), 6),
    ],
    'previous_03c3_discrepancy' => [
        'documented_usd' => 0.067917,
        'explanation' => 'The aggregate reported development total counted reserved/failed AI reservations and historical report AI estimates, while the detailed settled evidence summed only settled estimated costs. No provider_confirmed_cost_usd was recorded, so this is an aggregation-definition difference, not evidence of actual overbilling.',
        'budget_or_billing_defect' => false,
        'backlog' => 'Complete cost reconciliation is backlogged as P2.',
    ],
];

file_put_contents(
    __DIR__.'/cost-report.json',
    json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
);

echo 'wrote cost-report.json; AI interpretation estimated USD '.$report['ai_interpretation']['settled_estimated_usd']."\n";
