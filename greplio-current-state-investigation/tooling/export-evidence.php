<?php

// Investigation tooling (read-only). Exports sanitized evidence JSON from the
// live database into the investigation package. Does not modify any data.

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$root = realpath(__DIR__.'/..');

function putJson(string $root, string $path, mixed $data): void
{
    $file = $root.'/'.$path;
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

putJson($root, 'ai-outputs/ai-brain-features.json', DB::table('ai_brain_features')->orderBy('sort')->get()->map(function ($f) {
    return [
        'key' => $f->key,
        'name' => $f->name,
        'implementation_status' => $f->implementation_status,
        'research_status' => $f->research_status,
        'evaluation_status' => $f->evaluation_status,
        'research_enabled' => (bool) $f->research_enabled,
    ];
})->values());

putJson($root, 'ai-outputs/ai-brain-prompts.json', DB::table('ai_brain_prompts as p')
    ->join('ai_brain_features as f', 'f.id', '=', 'p.ai_brain_feature_id')
    ->select('f.key as feature', 'p.key', 'p.version', 'p.title', 'p.status', 'p.is_active', 'p.purpose')
    ->where('p.status', 'active')->where('p.is_active', 1)
    ->orderBy('f.key')->orderBy('p.key')->orderByDesc('p.version')->get());

putJson($root, 'cost-ledger/cost-summary.json', [
    'database' => DB::connection()->getDatabaseName(),
    'provider_cost_events' => [
        'count' => DB::table('provider_cost_events')->count(),
        'sum_usd' => (float) DB::table('provider_cost_events')->sum('amount_usd'),
    ],
    'ai_cost_reservations' => [
        'count' => DB::table('ai_cost_reservations')->count(),
        'status' => DB::table('ai_cost_reservations')->selectRaw('status, count(*) c')->groupBy('status')->get(),
        'reserved_usd' => (float) DB::table('ai_cost_reservations')->sum('reserved_cost_usd'),
        'estimated_usd' => (float) DB::table('ai_cost_reservations')->sum('estimated_cost_usd'),
        'confirmed_usd' => (float) DB::table('ai_cost_reservations')->sum('provider_confirmed_cost_usd'),
    ],
    'prospect_usage_days' => DB::table('prospect_usage_days')->orderBy('usage_date')->get(),
    'prospect_budget_reservations' => DB::table('prospect_budget_reservations')
        ->selectRaw('status, category, count(*) c, sum(reserved_usd) reserved, sum(actual_usd) actual')
        ->groupBy('status', 'category')->get(),
]);

putJson($root, 'reports/report-index.json', DB::table('prospect_reports')
    ->whereIn('status', ['completed', 'completed_partial'])
    ->select('id', 'uuid', 'business_name', 'category', 'audit_mode', 'status', 'readiness_score', 'readiness_score_methodology', 'place_id', 'observed_at')
    ->orderByDesc('id')->get()->map(function ($r) {
        return [
            'id' => $r->id,
            'uuid' => $r->uuid,
            'business_name' => $r->business_name,
            'category' => $r->category,
            'audit_mode' => $r->audit_mode,
            'status' => $r->status,
            'readiness_score' => $r->readiness_score,
            'methodology' => $r->readiness_score_methodology,
            'place_id' => $r->place_id,
            'observed_at' => $r->observed_at,
        ];
    })->values());

putJson($root, 'ai-outputs/intelligence-fallback-analysis.json', [
    'search_intelligence_modes' => (function () {
        $rows = DB::table('prospect_reports')->whereNotNull('search_intelligence')->get();
        $modes = [];
        $reasons = [];
        foreach ($rows as $r) {
            $si = json_decode((string) $r->search_intelligence, true);
            if (is_array($si)) {
                $modes[$si['mode'] ?? '?'] = ($modes[$si['mode'] ?? '?'] ?? 0) + 1;
                $reasons[$si['reason'] ?? '?'] = ($reasons[$si['reason'] ?? '?'] ?? 0) + 1;
            }
        }
        return ['modes' => $modes, 'reasons' => $reasons];
    })(),
    'prepared_work_modes' => (function () {
        $rows = DB::table('prospect_reports')->whereNotNull('prepared_work')->get();
        $modes = [];
        $evals = [];
        foreach ($rows as $r) {
            $pw = json_decode((string) $r->prepared_work, true);
            if (is_array($pw)) {
                $modes[$pw['mode'] ?? '?'] = ($modes[$pw['mode'] ?? '?'] ?? 0) + 1;
                $evals[$pw['evaluation']['evaluation_type'] ?? '?'] = ($evals[$pw['evaluation']['evaluation_type'] ?? '?'] ?? 0) + 1;
            }
        }
        return ['modes' => $modes, 'evaluation_types' => $evals];
    })(),
    'readiness_score_coverage' => [
        'scored' => DB::table('prospect_reports')->whereIn('status', ['completed', 'completed_partial'])->whereNotNull('readiness_score')->count(),
        'unscored_completed' => DB::table('prospect_reports')->whereIn('status', ['completed', 'completed_partial'])->whereNull('readiness_score')->count(),
        'methodologies' => DB::table('prospect_reports')->whereNotNull('readiness_score_methodology')->selectRaw('readiness_score_methodology, count(*) c')->groupBy('readiness_score_methodology')->get(),
    ],
]);

putJson($root, 'index-meta.json', [
    'generated_at' => now()->toIso8601String(),
    'database' => DB::connection()->getDatabaseName(),
    'prospect_reports' => DB::table('prospect_reports')->count(),
    'free_audit_connections' => DB::table('free_audit_connections')->count(),
    'locations' => DB::table('locations')->count(),
    'subscriptions' => DB::table('subscriptions')->count(),
]);

echo "Evidence JSON exported to {$root}\n";
