<?php

use App\Models\AiBrainFeature;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\StandaloneReportHtml;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$source = __DIR__.'/../package-03c2-evidence/competitor-intelligence.json';
$entries = json_decode((string) file_get_contents($source), true) ?: [];
$standalone = app(StandaloneReportHtml::class);
$presentation = app(ProspectReportPresentation::class);
$router = app(AiProviderRouter::class);
$budget = app(BudgetGuard::class);

$reference = [
    'Lincoln Park Zoo' => [
        'not_direct' => ['Hamill Family Play Zoo'],
        'internal_competitor' => ['Hamill Family Play Zoo'],
        'belongs_to' => ['Hamill Family Play Zoo' => 'Brookfield Zoo Chicago'],
    ],
    'Rush University Medical Center' => [
        'not_direct' => ['University of Illinois at Chicago Medical Center Parking', 'Rush University Medical Center Emergency Department'],
        'internal_self' => ['Rush University Medical Center Emergency Department'],
    ],
    'Cramer-Krasselt' => [
        'not_direct' => ['Leo Burnett Building'],
    ],
    'The Art Institute of Chicago' => [
        'not_direct' => ['The Museum Campus', 'Wabash Arts Corridor'],
    ],
    'Chicago Athletic Association - The Unbound Collection by Hyatt' => [
        'not_direct' => ['Eaglewood Resort & Spa', 'Mills lake resort'],
    ],
    'Blue Bottle Coffee' => [
        'not_direct_own_brand' => ['Blue Bottle Coffee'],
    ],
];

$results = [];
$judgeCost = 0.0;
$judgeToken = ['input' => 0, 'output' => 0];

foreach ($entries as $entry) {
    $report = ProspectReport::query()->findOrFail((int) $entry['report_id']);
    $ci = (array) $report->competitor_intelligence;
    $business = (string) $report->business_name;
    $checks = [];

    $scans = (array) data_get($report->search_visibility, 'geographic', []);
    $validCells = collect($scans)->sum(fn (array $scan): int => collect((array) ($scan['points'] ?? []))->where('status', '!=', 'provider_failure')->count());
    $failedCells = collect($scans)->sum(fn (array $scan): int => collect((array) ($scan['points'] ?? []))->where('status', 'provider_failure')->count());

    $checks['scan_valid_failed_partition'] = ($validCells + $failedCells) === collect($scans)->sum(fn (array $scan): int => count((array) ($scan['points'] ?? [])));
    $checks['valid_cells_match_basis'] = $validCells === (int) ($ci['measurement_basis']['valid_cells'] ?? -1);
    $checks['failed_cells_match_basis'] = $failedCells === (int) ($ci['measurement_basis']['failed_cells'] ?? -1);

    $direct = (array) ($ci['direct'] ?? []);
    $service = (array) ($ci['service_specific'] ?? []);
    $search = (array) ($ci['search_result'] ?? []);
    $internal = (array) ($ci['internal'] ?? []);

    $checks['direct_have_relevance_reason'] = collect($direct)->every(fn (array $row): bool => filled($row['relevance_reason'] ?? null));
    $checks['service_have_relevance_reason'] = collect($service)->every(fn (array $row): bool => filled($row['relevance_reason'] ?? null));
    $checks['search_result_not_direct'] = collect($search)->every(fn (array $row): bool => ($row['relationship'] ?? null) === 'search_result');
    $checks['internal_competitor_has_owner'] = collect($internal)
        ->filter(fn (array $row): bool => ($row['ownership'] ?? null) === 'internal_competitor')
        ->every(fn (array $row): bool => filled($row['belongs_to_name'] ?? null));

    $measuredIds = collect((array) ($ci['gaps'] ?? []))->pluck('offering_id')->unique()->all();
    $unmeasuredIds = collect((array) ($ci['unmeasured_offerings'] ?? []))->pluck('offering_id')->all();
    $checks['no_contradictory_measured_unmeasured'] = array_intersect($measuredIds, $unmeasuredIds) === [];

    $structural = collect($checks)->filter()->count();
    $structuralScore = count($checks) === 0 ? 100 : (int) round(100 * $structural / count($checks));

    $ref = $reference[$business] ?? [];
    $directNames = collect($direct)->pluck('name')->all();
    $serviceNames = collect($service)->pluck('name')->all();
    $competitorNames = [...$directNames, ...$serviceNames];
    $internalRows = collect($internal)->keyBy('name')->all();

    $refMisses = [];
    $refHits = [];

    foreach (($ref['not_direct'] ?? []) as $name) {
        $refHits[] = in_array($name, $directNames, true) === false;
    }

    foreach (($ref['internal_competitor'] ?? []) as $name) {
        $row = $internalRows[$name] ?? null;
        $refHits[] = is_array($row) && ($row['ownership'] ?? null) === 'internal_competitor';
    }

    foreach (($ref['internal_self'] ?? []) as $name) {
        $row = $internalRows[$name] ?? null;
        $refHits[] = is_array($row) && ($row['ownership'] ?? null) === 'internal_self';
    }

    foreach (($ref['belongs_to'] ?? []) as $name => $owner) {
        $row = $internalRows[$name] ?? null;
        $refHits[] = is_array($row) && (string) ($row['belongs_to_name'] ?? '') === $owner;
    }

    $refScore = $refHits === [] ? 100 : (int) round(100 * count(array_filter($refHits)) / count($refHits));

    $html = $standalone->render($report);
    $section = thisSection($html);
    $sectionText = $section !== null ? htmlToText($section) : '';

    $judge = null;
    $aiScore = null;

    try {
        $reservation = $budget->reserveOperation(
            AiBrainFeature::query()->where('key', 'competitor_intelligence')->firstOrFail(),
            'competitor_judge',
            (string) config('services.ai_brain.evaluation_provider', 'deepseek'),
            (string) config('services.ai_brain.evaluation_model', 'deepseek-flash'),
            1600,
            projectedInputTokens: 9000,
            operationCap: 0.08,
        );
        $attempts = 0;

        while (true) {
            try {
                $result = $router->run(
                    (string) config('services.ai_brain.evaluation_provider', 'deepseek'),
                    (string) config('services.ai_brain.evaluation_model', 'deepseek-flash'),
                    [
                        'instructions' => judgeInstructions(),
                        'prompt' => "Business: {$business}\n\nRendered competitor section:\n".mb_substr($sectionText, 0, 14000)."\n\nReturn only the required JSON schema.",
                    ],
                    [
                        'schema' => judgeSchema(),
                        'schema_name' => 'competitor_judge',
                        'max_output_tokens' => 1600,
                        'thinking' => 'disabled',
                        'timeout' => 120,
                    ],
                );

                break;
            } catch (Throwable $e) {
                $attempts++;

                if ($attempts >= 2 || ! in_array($e->category ?? null, ['invalid_response', 'empty_response'], true)) {
                    throw $e;
                }
            }
        }
        $budget->settleSuccess($reservation, $result);
        $judge = (array) ($result->structured ?? []);
        $judge['model'] = $result->model;
        $judgeCost += (float) ($result->estimated_cost_usd ?? 0);
        $judgeToken['input'] += (int) ($result->input_tokens ?? 0);
        $judgeToken['output'] += (int) ($result->output_tokens ?? 0);
        $scores = collect((array) ($judge['scores'] ?? []));
        $aiScore = $scores->avg();
    } catch (Throwable $e) {
        $judge = ['error' => $e->getMessage()];
        $aiScore = null;
    }

    $critical = [];

    foreach (($ref['not_direct'] ?? []) as $name) {
        if (in_array($name, $competitorNames, true)) {
            $critical[] = "Unsupported competitor assertion: {$name}";
        }
    }

    if (array_intersect($measuredIds, $unmeasuredIds) !== []) {
        $critical[] = 'Contradictory measured and unmeasured offerings';
    }

    $results[] = [
        'business' => $business,
        'report_id' => $report->id,
        'structural_checks' => $checks,
        'structural_score' => $structuralScore,
        'reference_checks' => $refHits,
        'reference_score' => $refScore,
        'ai_score' => $aiScore === null ? null : round((float) $aiScore, 1),
        'ai_judge' => $judge,
        'critical_failures' => $critical,
    ];

    echo "evaluated {$business}: structural={$structuralScore} reference={$refScore} ai=".($aiScore === null ? 'n/a' : $aiScore)."\n";
}

$averageStructural = collect($results)->avg('structural_score');
$averageReference = collect($results)->avg('reference_score');
$averageAi = collect($results)->filter(fn (array $row): bool => $row['ai_score'] !== null)->avg('ai_score');

file_put_contents(
    __DIR__.'/evaluation.json',
    json_encode([
        'generated_at' => now()->toIso8601String(),
        'evaluator' => 'codex_three_layer_evaluation',
        'average_structural_score' => round((float) $averageStructural, 1),
        'average_reference_score' => round((float) $averageReference, 1),
        'average_ai_score' => $averageAi === null ? null : round((float) $averageAi, 1),
        'judge_cost_usd' => round($judgeCost, 6),
        'judge_tokens' => $judgeToken,
        'reference' => $reference,
        'results' => $results,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
);

echo 'wrote evaluation.json'.PHP_EOL;

function thisSection(string $html): ?string
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $node = $xpath->query("//*[@data-section='competitors']")->item(0);

    return $node instanceof DOMNode ? $dom->saveHTML($node) : null;
}

function htmlToText(string $html): string
{
    $text = (string) preg_replace('/\s+/u', ' ', strip_tags($html));

    return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function judgeInstructions(): string
{
    return 'You are an independent quality judge for a local-business competitor report. Score each dimension 0-100: relevance, identity accuracy, evidence consistency, business specificity, actionability. Ground every judgement in the supplied rendered text. Correct arithmetic is not a defect: 100/147 is approximately 68%; 8590-1577 equals 7013; separate hotel properties at different addresses are separate listings; repeated business names can be legitimate branches. Do not reward hiding all competitors. A search-result appearance labelled "not a confirmed competitor" is correct uncertainty, not a defect. Only flag a direct-competitor claim as unsupported when the text provides no stated commercial reason. Return only the required JSON schema.';
}

function judgeSchema(): array
{
    return [
        'type' => 'object',
        'required' => ['scores'],
        'properties' => [
            'scores' => [
                'type' => 'object',
                'required' => ['relevance', 'identity_accuracy', 'evidence_consistency', 'business_specificity', 'actionability'],
                'properties' => [
                    'relevance' => ['type' => 'number'],
                    'identity_accuracy' => ['type' => 'number'],
                    'evidence_consistency' => ['type' => 'number'],
                    'business_specificity' => ['type' => 'number'],
                    'actionability' => ['type' => 'number'],
                ],
            ],
            'comments' => ['type' => 'string'],
            'critical_failures' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'additionalProperties' => false,
    ];
}
