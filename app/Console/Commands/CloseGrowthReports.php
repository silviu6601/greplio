<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GrowthReportBuilder;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The one owner-approved run that completes the ten benchmark reports. The emergency pause
 * stays set for every other process: it is lifted only in this one, so stopping the process
 * in any way restores it.
 */
class CloseGrowthReports extends Command
{
    /** Approved 27 December 2026. One name and one ceiling, so a rerun cannot spend it twice. */
    public const EXECUTION = 'closure-20261227';

    private const CEILING_USD = 2.00;

    protected $signature = 'growth-report:close {reports* : Prospect report ids} {--authorized-usd=0 : Repeat the approved combined ceiling, at most 2.00}';

    protected $description = 'PAID: complete the approved benchmark reports under one combined spending ceiling.';

    public function handle(GrowthReportBuilder $builder, DataForSeoClient $client): int
    {
        $ceiling = (float) $this->option('authorized-usd');
        if ($ceiling <= 0 || $ceiling > self::CEILING_USD) {
            $this->error('Name the approved ceiling with --authorized-usd, at most 2.00. Nothing was sent.');

            return self::FAILURE;
        }
        config([
            'services.dataforseo.spending_paused' => false,
            'services.dataforseo.execution' => self::EXECUTION,
            'services.dataforseo.execution_cap_usd' => $ceiling,
            'services.dataforseo.standard_wait_seconds' => 600,
        ]);
        $failed = 0;
        try {
            $before = $client->account()['money']['balance'] ?? null;
            $this->line('Balance before: '.$before);
            foreach (ProspectReport::query()->findMany($this->argument('reports')) as $report) {
                $spent = $this->spent();
                $started = microtime(true);
                $status = 'built';
                for ($attempt = 1; ; $attempt++) {
                    try {
                        $builder->build($report, resume: true);
                        break;
                    } catch (ProfileOptimizationException $e) {
                        if ($e->category === 'provider_pending' && $attempt < 6) {
                            Sleep::for(60)->seconds();

                            continue;
                        }
                        $status = $e->category.': '.$e->getMessage();
                    } catch (Throwable $e) {
                        report($e);
                        $status = class_basename($e).': '.mb_substr($e->getMessage(), 0, 300);
                    }
                    $failed++;
                    break;
                }
                Context::forget(['provider_reference', 'provider_business', 'maps_mode']);
                $this->line(sprintf('Report %d: %s | %.4f USD | %.0f s | execution total %.4f of %.2f', $report->id, $status, $this->spent() - $spent, microtime(true) - $started, $this->spent(), $ceiling));
            }
            $this->line('Balance after: '.($client->account()['money']['balance'] ?? 'unread'));
        } finally {
            config(['services.dataforseo.spending_paused' => true, 'services.dataforseo.execution' => null]);
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function spent(): float
    {
        return (float) ProviderPurchase::query()->where('reference', 'like', self::EXECUTION.':%')->sum(DB::raw('coalesce(cost_usd, estimated_usd)'));
    }
}
