<?php

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\ProspectReport;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\Prospects\LocalVisibilityService;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\StandaloneReportHtml;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = __DIR__;
$previousUrls = json_decode((string) file_get_contents($root.'/../package-03c3-evidence/report-urls.json'), true) ?: [];
$byId = collect($previousUrls)->keyBy('id');
$reportIds = [632, 633, 634, 635, 636, 637, 638, 639, 640, 641, 642, 643, 644, 645, 646, 647, 648];

$access = app(ProspectReportAccessService::class);
$visibility = app(LocalVisibilityService::class);
$standalone = app(StandaloneReportHtml::class);
$promptRegistry = app(PromptRegistryService::class);
$baseUrl = rtrim((string) config('app.url'), '/');

$urls = [];
$intelligence = [];
$costs = ['reports' => [], 'provider_cost_usd' => 0.0, 'ai_cost_usd' => 0.0];

foreach ($reportIds as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $token = (string) ($byId->get($id)['token'] ?? $access->issueToken($report));
    $slug = Str::slug($report->business_name);
    $url = (string) ($byId->get($id)['url'] ?? $baseUrl.'/prospect/report/'.$token);

    $urls[] = ['id' => $report->id, 'business' => $report->business_name, 'uuid' => $report->uuid, 'url' => $url, 'token' => $token];

    $providerCost = (float) $report->actual_provider_cost_usd;
    $aiCost = (float) $report->estimated_ai_cost_usd;
    $costs['provider_cost_usd'] += $providerCost;
    $costs['ai_cost_usd'] += $aiCost;
    $costs['reports'][] = [
        'id' => $report->id,
        'business' => $report->business_name,
        'provider_cost_usd' => $providerCost,
        'ai_cost_usd' => $aiCost,
        'competitor_mode' => (string) data_get($report->competitor_intelligence, 'mode', 'unknown'),
    ];

    $intelligence[] = [
        'business' => $report->business_name,
        'report_id' => $report->id,
        'uuid' => $report->uuid,
        'competitor_intelligence' => (array) $report->competitor_intelligence,
        'offering_visibility' => $visibility->offeringRanking($report),
        'per_keyword' => $visibility->perKeywordRankings((array) $report->search_visibility),
    ];

    file_put_contents($root.'/standalone-html/'.$slug.'.html', $standalone->render($report));
}

$write = function (string $path, array $data) use ($root): void {
    file_put_contents(
        $root.'/'.$path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    );
};

$write('report-urls.json', $urls);
$write('competitor-intelligence.json', $intelligence);
$write('costs.json', $costs);

$feature = AiBrainFeature::query()->where('key', 'competitor_intelligence')->first();
$prompt = $feature?->prompts()
    ->where('key', 'competitor_interpretation')
    ->where('status', 'active')
    ->where('is_active', true)
    ->latest('version')
    ->first();

$firstReport = ProspectReport::query()->find((int) ($intelligence[0]['report_id'] ?? 0));
$effective = $prompt instanceof AiBrainPrompt && $firstReport instanceof ProspectReport
    ? [
        'prompt_id' => $prompt->getKey(),
        'prompt_key' => $prompt->key,
        'prompt_version' => $prompt->version,
        'system_template' => $prompt->system_template,
        'user_template' => $prompt->user_template,
        'variables' => $prompt->variables,
        'model_settings' => $prompt->model_settings,
        'output_schema' => $prompt->output_schema,
        'composed_preview' => $promptRegistry->composeParts($prompt, [
            'business_name' => $firstReport->business_name,
            'business_category' => (string) $firstReport->category,
            'business_address' => (string) data_get($firstReport->business_snapshot, 'address', ''),
            'business_evidence' => '[]',
            'confirmed_offerings' => '[]',
            'candidates' => '[]',
            'measurement_basis' => '[]',
            'direct_competitors' => '[]',
            'service_specific_competitors' => '[]',
            'search_result_competitors' => '[]',
            'branches' => '[]',
            'internal_competitors' => '[]',
            'co_located_competitors' => '[]',
            'service_gaps' => '[]',
            'gap_opportunities' => '[]',
            'unmeasured_offerings' => '[]',
            'keyword_comparisons' => '[]',
            'profile_comparisons' => '[]',
        ]),
    ]
    : null;

$write('effective-competitor-prompts.json', ['prompt' => $effective]);

echo 'prepared '.count($intelligence)." evidence records\n";
