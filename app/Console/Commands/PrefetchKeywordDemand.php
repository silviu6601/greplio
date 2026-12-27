<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GrowthReportCollector;
use App\Services\GrowthReport\GrowthReportStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;

class PrefetchKeywordDemand extends Command
{
    protected $signature = 'growth-report:prefetch-demand {reports* : Prospect report ids} {--buy : Buy what is missing; without it only the batches are listed}';

    protected $description = 'Collect the keyword demand several reports need in one request per city and language.';

    public function handle(GrowthReportCollector $collector, GrowthReportStore $store, DataForSeoClient $client): int
    {
        $batches = [];
        foreach (ProspectReport::query()->findMany($this->argument('reports')) as $report) {
            $evidence = $store->json($report, 'evidence.json');
            $wanted = $collector->missingDemand($report, $evidence);
            if ($wanted === []) {
                continue;
            }
            $address = (string) $report->address;
            $key = GrowthReportCollector::city($address).'|'.GrowthReportCollector::state($address);
            $batches[$key] = array_values(array_unique([...($batches[$key] ?? []), ...$wanted]));
        }
        Context::add('provider_reference', 'demand-batch');
        foreach ($batches as $key => $keywords) {
            [$city, $region] = explode('|', $key);
            if ($this->option('buy')) {
                $response = $client->keywordSearchVolumeLive($keywords, $city, 'United States', 'en', $region ?: null);
                $this->line(sprintf('%s: %d keywords, %.4f USD', $city, count($keywords), $response['cost_usd']));
            } else {
                $this->line(sprintf('%s: %d keywords not yet held in one request', $city, count($keywords)));
            }
        }
        $this->info(count($batches).' cities.');

        return self::SUCCESS;
    }
}
