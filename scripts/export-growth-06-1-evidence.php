<?php

use App\Console\Commands\ProvisionWeeklyPostQa;
use App\Models\AiExecution;
use App\Models\BusinessContentGeneration;
use App\Models\BusinessContentItem;
use App\Models\Tenant;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$output = $argv[1] ?? __DIR__.'/../docs/ai-gbp-manager/evidence/growth-06-1/gallery.json';
$tenant = Tenant::query()->where('name', ProvisionWeeklyPostQa::TENANT)->firstOrFail();
$locations = $tenant->locations()->orderBy('id')->get();
$fixtures = json_decode((string) file_get_contents(database_path('qa/growth-06-1-content-businesses.json')), true, flags: JSON_THROW_ON_ERROR);
$firstRun = BusinessContentGeneration::query()->whereIn('location_id', $locations->pluck('id'))->min('created_at');

$finalItems = BusinessContentItem::query()
    ->whereIn('location_id', $locations->pluck('id'))
    ->where('content_type', 'gbp_post')
    ->where('status', 'awaiting_approval')
    ->orderBy('id')
    ->get();

$runs = BusinessContentGeneration::query()
    ->with(['location', 'contentItem'])
    ->whereIn('location_id', $locations->pluck('id'))
    ->orderBy('id')
    ->get();

$executions = AiExecution::query()
    ->where('operation', 'gbp_post_draft')
    ->where('created_at', '>=', $firstRun)
    ->orderBy('id')
    ->get();

$gallery = [
    'generated_at' => now()->toIso8601String(),
    'environment' => config('app.url'),
    'tested_revision' => trim((string) shell_exec('git rev-parse HEAD')),
    'data_origin' => 'explicitly fictional QA fixtures; real DeepSeek Flash executions; no Google publication',
    'cost_note' => 'Includes successful drafts, rejected model outputs and superseded quality corrections. Failed/superseded content is retained and is not part of the final gallery.',
    'businesses' => $fixtures,
    'final_drafts' => $finalItems->map(fn (BusinessContentItem $item): array => [
        'content_id' => $item->getKey(),
        'location_id' => $item->location_id,
        'business_name' => $item->location?->name,
        'period' => data_get($item->evidence, 'generation_period'),
        'intended_publish_date' => data_get($item->evidence, 'intended_publish_date'),
        'reason' => data_get($item->evidence, 'prepared_reason'),
        'confirmed_service' => $item->related_service,
        'headline' => data_get($item->draft, 'headline'),
        'body' => data_get($item->draft, 'body'),
        'call_to_action' => data_get($item->draft, 'call_to_action'),
        'language' => data_get($item->evidence, 'business_evidence.market.language'),
        'provider' => data_get($item->evidence, 'provider'),
        'model' => data_get($item->evidence, 'model'),
        'prompt_version' => data_get($item->evidence, 'prompt_version'),
        'execution_request_id' => data_get($item->evidence, 'provider_request_id'),
        'input_tokens' => data_get($item->evidence, 'input_tokens'),
        'output_tokens' => data_get($item->evidence, 'output_tokens'),
        'cost_usd' => data_get($item->evidence, 'cost_usd'),
        'duration_ms' => data_get($item->evidence, 'duration_ms'),
        'business_evidence' => data_get($item->evidence, 'business_evidence'),
    ])->values()->all(),
    'weekly_runs' => $runs->map(fn (BusinessContentGeneration $run): array => [
        'id' => $run->getKey(),
        'location_id' => $run->location_id,
        'period' => $run->period_key,
        'timezone' => $run->timezone,
        'status' => $run->status,
        'attempts' => $run->attempts,
        'content_item_id' => $run->business_content_item_id,
        'started_at' => $run->started_at?->toIso8601String(),
        'completed_at' => $run->completed_at?->toIso8601String(),
        'failed_at' => $run->failed_at?->toIso8601String(),
        'failure_code' => $run->failure_code,
        'topic' => data_get($run->topic_snapshot, 'topic'),
    ])->values()->all(),
    'retained_quality_corrections' => BusinessContentItem::query()
        ->whereIn('location_id', $locations->pluck('id'))
        ->where('content_type', 'gbp_post')
        ->where('status', 'superseded')
        ->orderBy('id')
        ->get()
        ->map(fn (BusinessContentItem $item): array => [
            'content_id' => $item->getKey(),
            'location_id' => $item->location_id,
            'period' => data_get($item->evidence, 'generation_period'),
            'headline' => data_get($item->draft, 'headline'),
            'call_to_action' => data_get($item->draft, 'call_to_action'),
            'cost_usd' => data_get($item->evidence, 'cost_usd'),
            'request_id' => data_get($item->evidence, 'provider_request_id'),
            'reason_superseded' => 'Corrected after deterministic concurrency, repetition, medical/professional, internal-wording or contact-channel validation finding.',
        ])->values()->all(),
    'ai_executions' => $executions->map(fn (AiExecution $execution): array => [
        'id' => $execution->getKey(),
        'operation' => $execution->operation,
        'prompt_id' => $execution->ai_brain_prompt_id,
        'provider' => $execution->provider,
        'model' => $execution->model,
        'status' => $execution->status,
        'duration_ms' => $execution->duration_ms,
        'input_tokens' => $execution->input_tokens,
        'output_tokens' => $execution->output_tokens,
        'estimated_cost_usd' => $execution->estimated_cost,
        'cost_basis' => $execution->cost_basis,
        'error_category' => $execution->error_category,
        'created_at' => $execution->created_at?->toIso8601String(),
        'configuration' => $execution->input_summary,
    ])->values()->all(),
    'cost_summary' => [
        'ai_provider_requests' => $executions->count(),
        'answered_requests' => $executions->where('status', 'success')->count(),
        'failed_provider_requests' => $executions->where('status', 'failed')->count(),
        'recorded_estimated_cost_usd' => round((float) $executions->sum('estimated_cost'), 6),
        'final_gallery_cost_usd' => round((float) $finalItems->sum(fn (BusinessContentItem $item): float => (float) data_get($item->evidence, 'cost_usd')), 6),
        'cost_basis' => 'provider usage estimates recorded by the existing AI Brain pricing layer',
    ],
];

if (! is_dir(dirname($output))) {
    mkdir(dirname($output), 0755, true);
}
file_put_contents($output, json_encode($gallery, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
echo 'Exported '.count($gallery['final_drafts']).' final drafts, '.count($gallery['ai_executions']).' executions, $'.$gallery['cost_summary']['recorded_estimated_cost_usd']." recorded cost to {$output}\n";
